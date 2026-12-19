<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and explicit SQL are intentional.
final class PaymentMethodRepository
{
    public function store(
        int $client_id,
        string $gateway_id,
        ?string $customer_ref,
        string $method_ref,
        string $brand,
        string $last4,
        ?int $exp_month,
        ?int $exp_year,
        string $mandate_text
    ): PaymentMethod {
        global $wpdb;

        if ($mandate_text === '') {
            throw new \InvalidArgumentException('A stored payment method requires recorded consent.');
        }

        $now = current_time('mysql', true);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}payslate_payment_methods
            (client_id,gateway_id,provider_customer_ref,provider_method_ref,display_brand,display_last4,expires_month,expires_year,mandate_hash,consented_at,state,created_at,updated_at)
            VALUES (%d,%s,%s,%s,%s,%s,%d,%d,%s,%s,'active',%s,%s)
            ON DUPLICATE KEY UPDATE
                client_id=VALUES(client_id),
                provider_customer_ref=VALUES(provider_customer_ref),
                display_brand=VALUES(display_brand),
                display_last4=VALUES(display_last4),
                expires_month=VALUES(expires_month),
                expires_year=VALUES(expires_year),
                mandate_hash=VALUES(mandate_hash),
                consented_at=VALUES(consented_at),
                state='active',
                updated_at=VALUES(updated_at)",
            $client_id,
            $gateway_id,
            $customer_ref,
            $method_ref,
            $brand,
            $last4,
            $exp_month,
            $exp_year,
            hash('sha256', $mandate_text),
            $now,
            $now,
            $now
        ));

        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Unable to store the payment method.');
        }

        $method = $this->find_by_reference($gateway_id, $method_ref);
        if ($method === null) {
            throw new \RuntimeException('Stored payment method could not be read back.');
        }
        return $method;
    }

    public function find(int $id): ?PaymentMethod
    {
        global $wpdb;
        /** @var object{id:int|string,client_id:int|string,gateway_id:string,provider_customer_ref:?string,provider_method_ref:string,display_brand:string,display_last4:string,expires_month:int|string|null,expires_year:int|string|null,state:string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}payslate_payment_methods WHERE id=%d",
            $id
        ));
        return is_object($row) ? PaymentMethod::from_row($row) : null;
    }

    public function find_by_reference(string $gateway_id, string $method_ref): ?PaymentMethod
    {
        global $wpdb;
        /** @var object{id:int|string,client_id:int|string,gateway_id:string,provider_customer_ref:?string,provider_method_ref:string,display_brand:string,display_last4:string,expires_month:int|string|null,expires_year:int|string|null,state:string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}payslate_payment_methods WHERE gateway_id=%s AND provider_method_ref=%s",
            $gateway_id,
            $method_ref
        ));
        return is_object($row) ? PaymentMethod::from_row($row) : null;
    }

    public function find_active_for_client(int $client_id, string $gateway_id): ?PaymentMethod
    {
        global $wpdb;
        /** @var object{id:int|string,client_id:int|string,gateway_id:string,provider_customer_ref:?string,provider_method_ref:string,display_brand:string,display_last4:string,expires_month:int|string|null,expires_year:int|string|null,state:string}|null $row */
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}payslate_payment_methods WHERE client_id=%d AND gateway_id=%s AND state='active' ORDER BY id DESC LIMIT 1",
            $client_id,
            $gateway_id
        ));
        return is_object($row) ? PaymentMethod::from_row($row) : null;
    }

    public function deactivate(int $id): bool
    {
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}payslate_payment_methods",
            ['state' => 'revoked', 'updated_at' => current_time('mysql', true)],
            ['id' => $id, 'state' => 'active']
        );
        return $wpdb->rows_affected === 1;
    }
}
