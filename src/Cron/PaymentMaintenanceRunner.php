<?php

declare(strict_types=1);

namespace PaySlate\Cron;

use PaySlate\Payment\EmailOutbox;
use PaySlate\Service\EmailNotifier;
use PaySlate\Service\InvoiceRepository;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and maintenance SQL are intentional.
final class PaymentMaintenanceRunner
{
    private EmailOutbox $outbox;
    private EmailNotifier $notifier;
    private InvoiceRepository $invoices;

    public function __construct(EmailOutbox $outbox, EmailNotifier $notifier, InvoiceRepository $invoices)
    {
        $this->outbox = $outbox;
        $this->notifier = $notifier;
        $this->invoices = $invoices;
    }

    public function run(): void
    {
        global $wpdb;
        $lock = $wpdb->get_var("SELECT GET_LOCK('payslate_payment_maintenance',0)");
        if (!is_scalar($lock) || (string) $lock !== '1') {
            return;
        }
        try {
            $wpdb->query(
                "UPDATE {$wpdb->prefix}payslate_checkout_attempts
                SET state='expired',active_fingerprint=NULL,lease_owner=NULL,lease_until=NULL
                WHERE state IN ('created','initializing','prepared') AND expires_at<UTC_TIMESTAMP() LIMIT 100"
            );
            $wpdb->query(
                "UPDATE {$wpdb->prefix}payslate_webhook_events
                SET encrypted_payload=NULL WHERE processed_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 7 DAY)
                AND encrypted_payload IS NOT NULL LIMIT 100"
            );
            $wpdb->query(
                "DELETE FROM {$wpdb->prefix}payslate_webhook_events
                WHERE processed_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 90 DAY) LIMIT 100"
            );
            $row = $this->outbox->claim_due();
            if ($row !== null && $row->kind === 'payment_receipt') {
                /** @var object{invoice_id:string}|null $transaction */
                $transaction = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}payslate_transactions WHERE id=%d",
                    (int) $row->aggregate_id
                ));
                $invoice = is_object($transaction) ? $this->invoices->find((int) $transaction->invoice_id) : null;
                $sent = is_object($invoice)
                    ? $this->notifier->send_payment_receipt($invoice, $transaction)
                    : false;
                $this->outbox->resolve($row, $sent, $sent ? '' : 'Mail delivery failed.');
            }
        } finally {
            // Confirm providers can still reach the webhook. A firewall rule
            // added later would otherwise break confirmations silently.
            try {
                (new \PaySlate\Payment\WebhookReachability())->check();
            } catch (\Throwable $error) {
                unset($error);
            }
            $wpdb->get_var("SELECT RELEASE_LOCK('payslate_payment_maintenance')");
        }
    }
}
