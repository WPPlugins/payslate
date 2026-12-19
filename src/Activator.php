<?php

declare(strict_types=1);

namespace PaySlate;

use PaySlate\Database\Schema;
use PaySlate\Service\InvoiceBranding;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class Activator
{
    public static function activate(): void
    {
        Schema::create_tables();
        // A fresh install has nothing to carry over, so this settles the
        // migration immediately and the ledger is authoritative from the
        // first invoice.
        \PaySlate\Payment\PaymentAuthority::start_on_ledger();
        (new \PaySlate\Database\LedgerMigration())->ensure_complete();
        self::set_default_options();
        self::register_capabilities();
        set_transient('payslate_flush_rewrite', '1', 60);
    }

    private static function set_default_options(): void
    {
        $defaults = [
            'payslate_next_number'       => 1,
            'payslate_default_currency'  => 'USD',
            'payslate_default_due_days'  => 30,
            'payslate_invoice_prefix'    => 'PS-',
            'payslate_company_name'      => get_bloginfo('name'),
            'payslate_company_email'     => get_bloginfo('admin_email'),
            'payslate_company_address'   => '',
            'payslate_company_tax_id'    => '',
            'payslate_company_zelle'     => '',
            'payslate_company_tagline'   => '',
            'payslate_accent_color'      => InvoiceBranding::DEFAULT_ACCENT,
            'payslate_show_credit'       => '0',
            'payslate_company_logo'      => '',
            'payslate_default_notes'     => '',
            'payslate_email_from_name'   => get_bloginfo('name'),
            'payslate_send_payment_receipts' => '1',
            'payslate_send_overdue_reminders' => '1',
        ];

        foreach ($defaults as $key => $value) {
            if (get_option($key) === false) {
                add_option($key, $value, '', 'no');
            }
        }
    }

    private static function register_capabilities(): void
    {
        $role = get_role('administrator');
        if ($role !== null) {
            $role->add_cap('manage_payslate');
        }
    }
}
