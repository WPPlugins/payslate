<?php

declare(strict_types=1);

namespace PaySlate\Database;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and migration SQL are intentional.
final class LedgerMigration
{
    private const KEY = 'legacy_payments_v1';
    private const BATCH_SIZE = 100;

    /** @return array{state:string,cursor:int,diagnostics:array<string,mixed>} */
    public function status(): array
    {
        global $wpdb;
        /** @var object{cursor_id:string,state:string,diagnostics:string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT cursor_id, state, diagnostics FROM {$wpdb->prefix}payslate_migration_state WHERE migration_key = %s",
            self::KEY
        ));
        if (!is_object($row)) {
            return ['state' => 'pending', 'cursor' => 0, 'diagnostics' => []];
        }
        $diagnostics = json_decode((string) $row->diagnostics, true);
        return [
            'state'       => (string) $row->state,
            'cursor'      => (int) $row->cursor_id,
            'diagnostics' => is_array($diagnostics) ? $diagnostics : [],
        ];
    }

    /**
     * Backfill hook, so a site that still has legacy rows finishes without
     * anyone running a command.
     */
    public const BACKFILL_HOOK = 'payslate_ledger_backfill';

    /**
     * Move every remaining legacy payment into the ledger.
     *
     * The ledger is the only place payments are read from, so this has to
     * finish before those reads are trusted. Batches are capped so a large
     * site cannot time out a request: whatever is left continues on cron.
     *
     * @return bool True when nothing is left to migrate.
     */
    public function ensure_complete(int $max_batches = 50): bool
    {
        for ($batch = 0; $batch < $max_batches; $batch++) {
            if ($this->status()['state'] === 'complete') {
                break;
            }
            // A zero return means another process holds the lock, or there is
            // nothing left. Either way this request should stop looping.
            if ($this->run_batch() === 0) {
                break;
            }
        }

        $complete = $this->status()['state'] === 'complete';
        if ($complete && !\PaySlate\Payment\PaymentAuthority::ledger_is_authoritative()) {
            // Copying every row is not enough on its own. The two stores have
            // to agree on the money before the ledger is believed.
            if ($this->verify()['ok']) {
                \PaySlate\Payment\PaymentAuthority::promote_ledger();
            }
        }
        if (!$complete && !wp_next_scheduled(self::BACKFILL_HOOK)) {
            wp_schedule_single_event(time() + 60, self::BACKFILL_HOOK);
        }
        return $complete;
    }

    public function run_batch(): int
    {
        global $wpdb;
        $lock_value = $wpdb->get_var("SELECT GET_LOCK('payslate_ledger_migration', 0)");
        if (!is_scalar($lock_value) || (string) $lock_value !== '1') {
            return 0;
        }
        try {
            $status = $this->status();
            if ($status['state'] === 'complete') {
                return 0;
            }
            /** @var array<int, object{id:string,invoice_id:string,amount:string,refunded_amount:string,currency:string,method:string,stripe_payment_intent_id:?string,square_payment_id:?string,status:string,paid_at:?string,created_at:string}> $rows */
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}payslate_payments WHERE id > %d ORDER BY id ASC LIMIT %d",
                $status['cursor'],
                self::BATCH_SIZE
            ));
            $processed   = 0;
            $cursor      = $status['cursor'];
            $diagnostics = $status['diagnostics'];
            foreach ($rows as $row) {
                $cursor = (int) $row->id;
                $this->backfill_row($row, $diagnostics);
                ++$processed;
            }
            $remaining_value = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}payslate_payments WHERE id > %d",
                $cursor
            ));
            $has_more = is_numeric($remaining_value) && (int) $remaining_value > 0;
            $state = $has_more ? 'running' : 'complete';
            $wpdb->replace(
                "{$wpdb->prefix}payslate_migration_state",
                [
                    'migration_key' => self::KEY,
                    'cursor_id'     => $cursor,
                    'state'         => $state,
                    'diagnostics'   => wp_json_encode($diagnostics),
                    'updated_at'    => current_time('mysql', true),
                ],
                ['%s', '%d', '%s', '%s', '%s']
            );
            if ($wpdb->last_error !== '') {
                throw new \RuntimeException('Unable to checkpoint ledger migration.');
            }
            return $processed;
        } finally {
            $wpdb->get_var("SELECT RELEASE_LOCK('payslate_ledger_migration')");
        }
    }

    /** @return array{ok:bool,legacy:string,ledger:string,orphans:int,state:string} */
    public function verify(): array
    {
        global $wpdb;
        $status = $this->status();
        $legacy_value = $wpdb->get_var(
            "SELECT COALESCE(SUM(CASE WHEN status IN ('completed','refunded') THEN amount-refunded_amount ELSE 0 END),0) FROM {$wpdb->prefix}payslate_payments"
        );
        $legacy = is_scalar($legacy_value) ? (string) $legacy_value : '0.00';
        $ledger_value = $wpdb->get_var(
            "SELECT COALESCE(SUM(CASE WHEN state IN ('completed','partially_refunded','refunded','disputed') THEN amount_minor ELSE 0 END),0) FROM {$wpdb->prefix}payslate_transactions"
        );
        $ledger_minor = is_numeric($ledger_value) ? (int) $ledger_value : 0;
        $adjustment_value = $wpdb->get_var(
            "SELECT COALESCE(SUM(CASE WHEN state = 'completed' THEN amount_minor ELSE 0 END),0) FROM {$wpdb->prefix}payslate_adjustments WHERE type IN ('refund','reversal')"
        );
        $adjustments = is_numeric($adjustment_value) ? (int) $adjustment_value : 0;
        $ledger = number_format(($ledger_minor - $adjustments) / 100, 2, '.', '');
        $orphan_value = $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}payslate_transactions t LEFT JOIN {$wpdb->prefix}payslate_invoices i ON i.id=t.invoice_id WHERE i.id IS NULL"
        );
        $orphans = is_numeric($orphan_value) ? (int) $orphan_value : 0;
        return [
            'ok'      => $status['state'] === 'complete' && $orphans === 0 && $legacy === $ledger,
            'legacy'  => $legacy,
            'ledger'  => $ledger,
            'orphans' => $orphans,
            'state'   => $status['state'],
        ];
    }

    /**
     * @param object{id:string,invoice_id:string,amount:string,refunded_amount:string,currency:string,method:string,stripe_payment_intent_id:?string,square_payment_id:?string,status:string,paid_at:?string,created_at:string} $row
     * @param array<string, mixed> $diagnostics
     */
    private function backfill_row(object $row, array &$diagnostics): void
    {
        global $wpdb;
        $gateway = in_array((string) $row->method, ['stripe', 'square'], true) ? (string) $row->method : null;
        $external = $gateway === 'stripe' ? (string) ($row->stripe_payment_intent_id ?? '') :
            ($gateway === 'square' ? (string) ($row->square_payment_id ?? '') : '');
        if ($external !== '' && $gateway !== null) {
            if ($gateway === 'stripe') {
                $count_value = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}payslate_payments WHERE method=%s AND stripe_payment_intent_id=%s",
                    $gateway,
                    $external
                ));
            } else {
                $count_value = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}payslate_payments WHERE method=%s AND square_payment_id=%s",
                    $gateway,
                    $external
                ));
            }
            $count = is_numeric($count_value) ? (int) $count_value : 0;
            if ($count > 1) {
                $external = '';
                $current_ambiguous = $diagnostics['ambiguous_legacy_transactions'] ?? 0;
                $diagnostics['ambiguous_legacy_transactions'] =
                    (is_numeric($current_ambiguous) ? (int) $current_ambiguous : 0) + 1;
            }
        }
        $amount = $this->decimal_to_minor((string) $row->amount);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}payslate_transactions
            (invoice_id, gateway_id, external_id, legacy_payment_id, amount_minor, currency, exponent, state, occurred_at, created_at, updated_at)
            VALUES (%d, NULLIF(%s,''), NULLIF(%s,''), %d, %d, %s, 2, %s, %s, %s, %s)
            ON DUPLICATE KEY UPDATE legacy_payment_id=legacy_payment_id",
            (int) $row->invoice_id,
            $gateway ?? '',
            $external,
            (int) $row->id,
            $amount,
            strtoupper((string) $row->currency),
            (string) $row->status,
            (string) ($row->paid_at ?? $row->created_at),
            (string) $row->created_at,
            current_time('mysql', true)
        ));
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Unable to backfill ledger transaction.');
        }
        $refunded = $this->decimal_to_minor((string) $row->refunded_amount);
        if ($refunded > 0) {
            $transaction_value = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}payslate_transactions WHERE legacy_payment_id=%d",
                (int) $row->id
            ));
            $transaction_id = is_numeric($transaction_value) ? (int) $transaction_value : 0;
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->prefix}payslate_adjustments
                (transaction_id,gateway_id,external_id,type,amount_minor,state,occurred_at)
                VALUES (%d,%s,%s,'refund',%d,'completed',%s)
                ON DUPLICATE KEY UPDATE external_id=external_id",
                $transaction_id,
                $gateway ?? 'legacy',
                'legacy-refund-' . (int) $row->id,
                $refunded,
                (string) ($row->paid_at ?? $row->created_at)
            ));
        }
    }

    private function decimal_to_minor(string $value): int
    {
        if (preg_match('/^(\d+)\.(\d{2})$/', $value, $matches) !== 1) {
            throw new \RuntimeException('Invalid legacy amount.');
        }
        return ((int) $matches[1] * 100) + (int) $matches[2];
    }
}
