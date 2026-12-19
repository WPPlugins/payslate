<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and outbox SQL are intentional.
final class EmailOutbox
{
    public function enqueue(string $kind, int $aggregate_id, string $idempotency_key): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}payslate_email_outbox
            (kind,aggregate_id,idempotency_key,payload,state,created_at)
            VALUES (%s,%d,%s,%s,'pending',%s)
            ON DUPLICATE KEY UPDATE idempotency_key=idempotency_key",
            $kind,
            $aggregate_id,
            hash('sha256', $idempotency_key),
            wp_json_encode(['aggregate_id' => $aggregate_id]),
            current_time('mysql', true)
        ));
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Unable to queue email.');
        }
    }

    public function claim_due(): ?OutboxItem
    {
        global $wpdb;
        $owner = wp_generate_password(32, false);
        $now   = current_time('mysql', true);
        $lease = gmdate('Y-m-d H:i:s', time() + 60);
        $wpdb->query('START TRANSACTION');
        try {
            /** @var object{id:string,kind:string,aggregate_id:string,attempts:string,lease_owner:?string}|null $row */
            $row = $wpdb->get_row(
                "SELECT * FROM {$wpdb->prefix}payslate_email_outbox
                WHERE (state='pending' OR (state='failed' AND next_attempt_at<=UTC_TIMESTAMP())
                OR (state='sending' AND lease_until<UTC_TIMESTAMP()))
                ORDER BY id ASC LIMIT 1 FOR UPDATE"
            );
            if (!is_object($row)) {
                $wpdb->query('COMMIT');
                return null;
            }
            $wpdb->update(
                "{$wpdb->prefix}payslate_email_outbox",
                ['state' => 'sending', 'lease_owner' => $owner, 'lease_until' => $lease],
                ['id' => (int) $row->id]
            );
            $wpdb->query('COMMIT');
            return new OutboxItem(
                (int) $row->id,
                (string) $row->kind,
                (int) $row->aggregate_id,
                (int) $row->attempts,
                $owner
            );
        } catch (\Throwable $throwable) {
            $wpdb->query('ROLLBACK');
            throw $throwable;
        }
    }

    public function resolve(OutboxItem $row, bool $sent, string $error = ''): bool
    {
        global $wpdb;
        $data = $sent ? [
            'state'       => 'sent',
            'sent_at'     => current_time('mysql', true),
            'lease_owner' => null,
            'lease_until' => null,
        ] : [
            'state'           => 'failed',
            'attempts'        => (int) $row->attempts + 1,
            'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + 300),
            'last_error'      => substr((string) preg_replace('/[^\w .:-]/', '', $error), 0, 500),
            'lease_owner'     => null,
            'lease_until'     => null,
        ];
        $wpdb->update(
            "{$wpdb->prefix}payslate_email_outbox",
            $data,
            ['id' => (int) $row->id, 'lease_owner' => (string) $row->lease_owner]
        );
        return $wpdb->rows_affected === 1;
    }
}
