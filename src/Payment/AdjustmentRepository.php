<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and ledger SQL are intentional.
final class AdjustmentRepository
{
    public function completed_sum(int $transaction_id, string $type): int
    {
        global $wpdb;
        if (!in_array($type, ['refund', 'dispute', 'reversal'], true)) {
            throw new \InvalidArgumentException('Invalid adjustment type.');
        }
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_minor),0) FROM {$wpdb->prefix}payslate_adjustments
            WHERE transaction_id=%d AND state='completed' AND type=%s",
            $transaction_id,
            $type
        ));
        return is_numeric($value) ? (int) $value : 0;
    }

    public function apply(
        int $transaction_id,
        string $gateway,
        string $external_id,
        string $type,
        Money $amount
    ): bool {
        global $wpdb;
        if (!in_array($type, ['refund', 'dispute', 'reversal'], true)) {
            throw new \InvalidArgumentException('Invalid adjustment type.');
        }
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}payslate_adjustments
            (transaction_id,gateway_id,external_id,type,amount_minor,state,occurred_at)
            VALUES (%d,%s,%s,%s,%d,'completed',%s)
            ON DUPLICATE KEY UPDATE external_id=external_id",
            $transaction_id,
            $gateway,
            $external_id,
            $type,
            $amount->minor_units(),
            current_time('mysql', true)
        ));
        return $wpdb->rows_affected === 1;
    }
}
