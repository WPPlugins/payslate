<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and ledger SQL are intentional.
final class TransactionRepository
{
    /** @return object{id:string,invoice_id:string,state:string,amount_minor:string,currency:string}|null */
    public function find_for_update(string $gateway, string $external_id): ?object
    {
        global $wpdb;
        /** @var object{id:string,invoice_id:string,state:string,amount_minor:string,currency:string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}payslate_transactions WHERE gateway_id=%s AND external_id=%s FOR UPDATE",
            $gateway,
            $external_id
        ));
        return is_object($row) ? $row : null;
    }

    public function insert(int $invoice_id, ?int $attempt_id, string $gateway, string $external_id, Money $amount): int
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}payslate_transactions
            (invoice_id,attempt_id,gateway_id,external_id,amount_minor,currency,exponent,state,occurred_at,created_at,updated_at)
            VALUES (%d,%d,%s,%s,%d,%s,%d,'completed',%s,%s,%s)",
            $invoice_id,
            $attempt_id ?? 0,
            $gateway,
            $external_id,
            $amount->minor_units(),
            $amount->currency(),
            $amount->exponent(),
            current_time('mysql', true),
            current_time('mysql', true),
            current_time('mysql', true)
        ));
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Unable to insert payment transaction.');
        }
        return (int) $wpdb->insert_id;
    }
}
