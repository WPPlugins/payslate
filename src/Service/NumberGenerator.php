<?php

declare(strict_types=1);

namespace PaySlate\Service;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class NumberGenerator
{
    public function next(): string
    {
        global $wpdb;

        $today = current_time('Ymd');
        $option_name = 'payslate_daily_seq_' . $today;

        $exists = get_option($option_name, false);
        if ($exists === false) {
            add_option($option_name, '0', '', 'no');
        }

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID(option_value + 1) WHERE option_name = %s",
                $option_name
            )
        );

        $seq = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');

        wp_cache_delete($option_name, 'options');

        // Map sequential counter to a non-sequential 4-digit number (1000–9999).
        // 647 and 9000 are coprime, so all 9000 daily slots are collision-free.
        $shuffled = (($seq * 647) % 9000) + 1000;

        $prefix = (string) get_option('payslate_invoice_prefix', 'PS-');

        return $prefix . $today . '-' . (string) $shuffled;
    }
}
