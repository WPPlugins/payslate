<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Payment\Contract\CancelableProviderInterface;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and ownership SQL are intentional.
final class InvoicePaymentService
{
    public function has_financial_state(int $invoice_id): bool
    {
        global $wpdb;
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT (
                (SELECT COUNT(*) FROM {$wpdb->prefix}payslate_checkout_attempts WHERE invoice_id=%d) +
                (SELECT COUNT(*) FROM {$wpdb->prefix}payslate_transactions WHERE invoice_id=%d) +
                (SELECT COUNT(*) FROM {$wpdb->prefix}payslate_email_outbox WHERE aggregate_id=%d)
            )",
            $invoice_id,
            $invoice_id,
            $invoice_id
        ));
        return is_numeric($count) && (int) $count > 0;
    }

    public function pin_gateway(int $invoice_id, string $gateway_id): bool
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}payslate_invoices
            SET gateway_id=%s,updated_at=%s
            WHERE id=%d AND (gateway_id IS NULL OR gateway_id='' OR gateway_id=%s)",
            $gateway_id,
            current_time('mysql', true),
            $invoice_id,
            $gateway_id
        ));
        if ($wpdb->rows_affected === 1) {
            return true;
        }
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT gateway_id FROM {$wpdb->prefix}payslate_invoices WHERE id=%d",
            $invoice_id
        ));
        return is_string($existing) && $existing === $gateway_id;
    }

    /** @return array{cancelled:int,failed:int} */
    public function cancel_attempts(int $invoice_id): array
    {
        global $wpdb;
        /** @var object{id:string,attempt_key:string,invoice_id:string,gateway_id:string,amount_minor:string,currency:string,state:string,provider_id:?string,lease_owner:?string,version:string}[] $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}payslate_checkout_attempts
            WHERE invoice_id=%d AND state IN ('prepared','processing','cancel_failed') FOR UPDATE",
            $invoice_id
        ));
        $attempts = new CheckoutAttemptRepository();
        $cancelled = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $attempt = CheckoutAttempt::from_row($row);
            $provider = PaymentKernel::instance()->gateways()->get($attempt->gateway_id);
            if (!$provider instanceof CancelableProviderInterface) {
                ++$failed;
                continue;
            }
            if (!$attempts->transition($attempt, 'cancelling')) {
                ++$failed;
                continue;
            }
            $fresh = $attempts->find_by_key($attempt->key);
            if ($fresh === null) {
                ++$failed;
                continue;
            }
            $result = $provider->cancel($fresh);
            $terminal = in_array($result, ['confirmed', 'already_terminal'], true);
            $attempts->transition($fresh, $terminal ? 'cancelled' : 'cancel_failed', null, $terminal);
            $terminal ? ++$cancelled : ++$failed;
        }
        return ['cancelled' => $cancelled, 'failed' => $failed];
    }
}
