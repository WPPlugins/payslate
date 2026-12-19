<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Service\KeyVault;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and claim SQL are intentional.
final class WebhookInbox
{
    public function receive_and_claim(
        string $gateway_id,
        string $event_id,
        string $event_type,
        string $payload
    ): ?WebhookClaim {
        global $wpdb;
        if ($payload === '' || strlen($payload) > 1048576) {
            throw new \InvalidArgumentException('Invalid webhook payload size.');
        }
        $encrypted = KeyVault::encrypt($payload);
        if ($encrypted === '') {
            throw new \RuntimeException('Webhook payload encryption unavailable.');
        }
        $now   = current_time('mysql', true);
        $owner = wp_generate_password(32, false);
        $lease = gmdate('Y-m-d H:i:s', time() + 60);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}payslate_webhook_events
            (gateway_id,external_event_id,event_type,encrypted_payload,payload_hash,state,received_at)
            VALUES (%s,%s,%s,%s,%s,'received',%s)
            ON DUPLICATE KEY UPDATE external_event_id=external_event_id",
            $gateway_id,
            $event_id,
            $event_type,
            $encrypted,
            hash('sha256', $payload),
            $now
        ));
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}payslate_webhook_events
            SET state='claimed',lease_owner=%s,lease_until=%s,attempts=attempts+1
            WHERE gateway_id=%s AND external_event_id=%s
            AND (
                state='received'
                OR (state='failed' AND (next_retry_at IS NULL OR next_retry_at<=%s))
                OR (state='claimed' AND lease_until<%s)
            )",
            $owner,
            $lease,
            $gateway_id,
            $event_id,
            $now,
            $now
        ));
        if ($wpdb->rows_affected !== 1) {
            return null;
        }
        /** @var object{id:string,encrypted_payload:string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id,encrypted_payload FROM {$wpdb->prefix}payslate_webhook_events WHERE gateway_id=%s AND external_event_id=%s",
            $gateway_id,
            $event_id
        ));
        if (!is_object($row)) {
            throw new \RuntimeException('Unable to load webhook claim.');
        }
        $decrypted = KeyVault::decrypt((string) $row->encrypted_payload);
        if ($decrypted === '') {
            throw new \RuntimeException('Unable to decrypt webhook claim.');
        }
        return new WebhookClaim((int) $row->id, $owner, $decrypted);
    }

    public function complete(WebhookClaim $claim, string $state = 'processed'): bool
    {
        return $this->resolve($claim, $state, null, null);
    }

    public function fail(WebhookClaim $claim, string $error, bool $retryable = true): bool
    {
        $retry = $retryable ? gmdate('Y-m-d H:i:s', time() + 60) : null;
        $error = substr((string) preg_replace('/[^\w .:-]/', '', $error), 0, 500);
        return $this->resolve($claim, 'failed', $error, $retry);
    }

    private function resolve(
        WebhookClaim $claim,
        string $state,
        ?string $error,
        ?string $retry_at
    ): bool {
        global $wpdb;
        if (!in_array($state, ['processed', 'ignored', 'failed'], true)) {
            throw new \InvalidArgumentException('Invalid webhook resolution state.');
        }
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}payslate_webhook_events
            SET state=%s,last_error=%s,next_retry_at=%s,processed_at=%s,lease_owner=NULL,lease_until=NULL
            WHERE id=%d AND state='claimed' AND lease_owner=%s",
            $state,
            $error,
            $retry_at,
            current_time('mysql', true),
            $claim->id,
            $claim->owner
        ));
        return $wpdb->rows_affected === 1;
    }
}
