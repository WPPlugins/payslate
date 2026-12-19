<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Math;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class EmailNotifier
{
    /** @var ClientRepository */
    private $clients;

    /** @var InvoiceTotals */
    private $totals;

    public function __construct(?ClientRepository $clients = null, ?InvoiceTotals $totals = null)
    {
        $this->clients = $clients ?? new ClientRepository();
        $this->totals  = $totals ?? new InvoiceTotals(new InvoiceRepository());
    }

    public function send_invoice(object $invoice): bool
    {
        $client_email = $this->clients->email_for_invoice($invoice);
        if (empty($client_email) || !is_email($client_email)) {
            return false;
        }

        $company_name = get_option('payslate_company_name', get_bloginfo('name'));
        $from_name = get_option('payslate_email_from_name', $company_name);

        $subject = sprintf(
            /* translators: 1: invoice number, 2: company name */
            __('Invoice %1$s from %2$s', 'payslate'),
            $invoice->invoice_number,
            $company_name
        );

        $invoice_url = site_url(sprintf('/invoice/%s', $invoice->public_token));

        $body = $this->render_template('invoice-sent', [
            'invoice'      => $invoice,
            'company_name' => $company_name,
            'invoice_url'  => $invoice_url,
            'invoice_total' => $this->invoice_total($invoice),
        ]);

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            sprintf('From: %s <%s>', $from_name, get_option('payslate_company_email', get_bloginfo('admin_email'))),
        ];

        return wp_mail($client_email, $subject, $body, $headers);
    }

    public function send_payment_receipt(object $invoice, object $payment): bool
    {
        if (get_option('payslate_send_payment_receipts', '1') !== '1') {
            return true;
        }
        $client_email = $this->clients->email_for_invoice($invoice);
        if (empty($client_email) || !is_email($client_email)) {
            return false;
        }

        $company_name = get_option('payslate_company_name', get_bloginfo('name'));
        $from_name = get_option('payslate_email_from_name', $company_name);

        $subject = sprintf(
            /* translators: %s: invoice number */
            __('Payment received for Invoice %s', 'payslate'),
            $invoice->invoice_number
        );

        $body = $this->render_template('invoice-paid', [
            'invoice'      => $invoice,
            'payment'      => $payment,
            'company_name' => $company_name,
            'invoice_url'  => site_url(sprintf('/invoice/%s', $invoice->public_token)),
            'invoice_total' => $this->invoice_total($invoice),
        ]);

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            sprintf('From: %s <%s>', $from_name, get_option('payslate_company_email', get_bloginfo('admin_email'))),
        ];

        return wp_mail($client_email, $subject, $body, $headers);
    }

    public function send_reminder(object $invoice): bool
    {
        if (get_option('payslate_send_overdue_reminders', '1') !== '1') {
            return true;
        }
        $client_email = $this->clients->email_for_invoice($invoice);
        if (empty($client_email) || !is_email($client_email)) {
            return false;
        }

        $company_name = get_option('payslate_company_name', get_bloginfo('name'));
        $from_name = get_option('payslate_email_from_name', $company_name);

        $subject = sprintf(
            /* translators: %s: invoice number */
            __('Reminder: Invoice %s is overdue', 'payslate'),
            $invoice->invoice_number
        );

        $body = $this->render_template('invoice-reminder', [
            'invoice'      => $invoice,
            'company_name' => $company_name,
            'invoice_url'  => site_url(sprintf('/invoice/%s', $invoice->public_token)),
            'invoice_total' => $this->invoice_total($invoice),
        ]);

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            sprintf('From: %s <%s>', $from_name, get_option('payslate_company_email', get_bloginfo('admin_email'))),
        ];

        return wp_mail($client_email, $subject, $body, $headers);
    }

    private function render_template(string $template, array $data): string
    {
        $file = PAYSLATE_DIR . 'templates/emails/' . $template . '.php';
        if (!file_exists($file)) {
            return '';
        }

        extract($data, EXTR_SKIP); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
        ob_start();
        include $file;
        return ob_get_clean() ?: '';
    }

    private function invoice_total(object $invoice): string
    {
        $invoice_id = property_exists($invoice, 'id') ? (int) $invoice->id : 0;
        $totals = $this->totals->for_invoice($invoice_id);
        return Math::add($totals['subtotal'], $totals['tax']);
    }
}
