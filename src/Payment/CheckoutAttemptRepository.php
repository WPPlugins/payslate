<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and transactional SQL are intentional.
final class CheckoutAttemptRepository
{
    /** @return array{attempt:CheckoutAttempt,owner:bool} */
    /**
     * @param bool $adopt_prepared A tokenized gateway's prepared attempt holds nothing at the provider, so a request carrying a payment source may take it over once its lease lapses.
     * @return array{attempt: CheckoutAttempt, owner: bool}
     */
    public function claim(int $invoice_id, string $gateway_id, Money $amount, bool $adopt_prepared = false): array
    {
        global $wpdb;
        $owner       = wp_generate_password(32, false);
        $fingerprint = hash('sha256', $invoice_id . '|' . $gateway_id . '|' . $amount->currency() . '|' . $amount->minor_units());
        $now         = current_time('mysql', true);
        $lease_until = gmdate('Y-m-d H:i:s', time() + 60);
        $expires_at  = gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS);
        $wpdb->query('START TRANSACTION');
        try {
            /** @var object{id:string,gateway_id:?string}|null $invoice */
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT id,gateway_id FROM {$wpdb->prefix}payslate_invoices WHERE id=%d FOR UPDATE",
                $invoice_id
            ));
            if (!is_object($invoice)) {
                throw new \RuntimeException('Invoice not found.');
            }
            $pinned = isset($invoice->gateway_id) ? (string) $invoice->gateway_id : '';
            if ($pinned !== '' && $pinned !== $gateway_id) {
                throw new \DomainException('Invoice gateway is already assigned.');
            }
            if ($pinned === '') {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->prefix}payslate_invoices SET gateway_id=%s WHERE id=%d AND gateway_id IS NULL",
                    $gateway_id,
                    $invoice_id
                ));
            }
            /** @var object{id:string,attempt_key:string,invoice_id:string,gateway_id:string,amount_minor:string,currency:string,state:string,provider_id:?string,lease_owner:?string,lease_until:?string,version:string}|null $row */
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}payslate_checkout_attempts WHERE active_fingerprint=%s FOR UPDATE",
                $fingerprint
            ));
            if (!is_object($row)) {
                $key = wp_generate_password(32, false);
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$wpdb->prefix}payslate_checkout_attempts
                    (attempt_key,invoice_id,gateway_id,amount_minor,currency,exponent,active_fingerprint,state,lease_owner,lease_until,expires_at,created_at,updated_at)
                    VALUES (%s,%d,%s,%d,%s,%d,%s,'initializing',%s,%s,%s,%s,%s)",
                    $key,
                    $invoice_id,
                    $gateway_id,
                    $amount->minor_units(),
                    $amount->currency(),
                    $amount->exponent(),
                    $fingerprint,
                    $owner,
                    $lease_until,
                    $expires_at,
                    $now,
                    $now
                ));
                /** @var object{id:string,attempt_key:string,invoice_id:string,gateway_id:string,amount_minor:string,currency:string,state:string,provider_id:?string,lease_owner:?string,lease_until:?string,version:string}|null $row */
                $row = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}payslate_checkout_attempts WHERE attempt_key=%s",
                    $key
                ));
                $is_owner = true;
            } else {
                $is_owner = false;
                $lease_expired = empty($row->lease_until) || (string) $row->lease_until < $now;
                $adoptable = (string) $row->state === 'initializing'
                    || ($adopt_prepared && (string) $row->state === 'prepared');
                if ($adoptable && $lease_expired) {
                    $wpdb->query($wpdb->prepare(
                        "UPDATE {$wpdb->prefix}payslate_checkout_attempts SET lease_owner=%s,lease_until=%s,version=version+1,updated_at=%s WHERE id=%d AND version=%d",
                        $owner,
                        $lease_until,
                        $now,
                        (int) $row->id,
                        (int) $row->version
                    ));
                    $is_owner = $wpdb->rows_affected === 1;
                    /** @var object{id:string,attempt_key:string,invoice_id:string,gateway_id:string,amount_minor:string,currency:string,state:string,provider_id:?string,lease_owner:?string,lease_until:?string,version:string}|null $row */
                    $row = $wpdb->get_row($wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}payslate_checkout_attempts WHERE id=%d",
                        (int) $row->id
                    ));
                }
            }
            if (!is_object($row) || $wpdb->last_error !== '') {
                throw new \RuntimeException('Unable to claim checkout attempt.');
            }
            $wpdb->query('COMMIT');
            return ['attempt' => CheckoutAttempt::from_row($row), 'owner' => $is_owner];
        } catch (\Throwable $throwable) {
            $wpdb->query('ROLLBACK');
            throw $throwable;
        }
    }

    public function transition(
        CheckoutAttempt $attempt,
        string $state,
        ?string $provider_id = null,
        bool $terminal = false
    ): bool {
        global $wpdb;
        $allowed = [
            'initializing' => ['prepared', 'processing', 'failed', 'expired'],
            'prepared'     => ['processing', 'failed', 'cancelling', 'expired'],
            'processing'   => ['succeeded', 'failed', 'cancelling'],
            'cancelling'   => ['cancelled', 'cancel_failed'],
            'cancel_failed' => ['cancelling'],
        ];
        if (!in_array($state, $allowed[$attempt->state] ?? [], true)) {
            return false;
        }
        $active = $terminal ? null : hash(
            'sha256',
            $attempt->invoice_id . '|' . $attempt->gateway_id . '|' .
            $attempt->amount->currency() . '|' . $attempt->amount->minor_units()
        );
        $provider_value = $provider_id ?? '';
        if ($terminal) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}payslate_checkout_attempts
                SET state=%s,
                    provider_id=CASE WHEN %s='' THEN provider_id ELSE %s END,
                    active_fingerprint=NULL,
                    lease_owner=NULL,
                    lease_until=NULL,
                    version=version+1,
                    updated_at=%s
                WHERE id=%d AND version=%d",
                $state,
                $provider_value,
                $provider_value,
                current_time('mysql', true),
                $attempt->id,
                $attempt->version
            ));
        } else {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}payslate_checkout_attempts
                SET state=%s,
                    provider_id=CASE WHEN %s='' THEN provider_id ELSE %s END,
                    active_fingerprint=%s,
                    lease_owner=NULL,
                    lease_until=NULL,
                    version=version+1,
                    updated_at=%s
                WHERE id=%d AND version=%d",
                $state,
                $provider_value,
                $provider_value,
                $active,
                current_time('mysql', true),
                $attempt->id,
                $attempt->version
            ));
        }
        return $wpdb->rows_affected === 1;
    }

    public function find_by_key(string $key): ?CheckoutAttempt
    {
        global $wpdb;
        /** @var object{id:string,attempt_key:string,invoice_id:string,gateway_id:string,amount_minor:string,currency:string,state:string,provider_id:?string,lease_owner:?string,version:string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}payslate_checkout_attempts WHERE attempt_key=%s",
            $key
        ));
        return is_object($row) ? CheckoutAttempt::from_row($row) : null;
    }

    public function find_by_provider(string $gateway, string $provider_id): ?CheckoutAttempt
    {
        global $wpdb;
        /** @var object{id:string,attempt_key:string,invoice_id:string,gateway_id:string,amount_minor:string,currency:string,state:string,provider_id:?string,lease_owner:?string,version:string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}payslate_checkout_attempts WHERE gateway_id=%s AND provider_id=%s",
            $gateway,
            $provider_id
        ));
        return is_object($row) ? CheckoutAttempt::from_row($row) : null;
    }
}
