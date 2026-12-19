<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- Guard and precise row shape are intentional.
final class PaymentMethod
{
    public int $id;
    public int $client_id;
    public string $gateway_id;
    public ?string $provider_customer_ref;
    public string $provider_method_ref;
    public string $display_brand;
    public string $display_last4;
    public ?int $expires_month;
    public ?int $expires_year;
    public string $state;

    public function __construct(
        int $id,
        int $client_id,
        string $gateway_id,
        ?string $provider_customer_ref,
        string $provider_method_ref,
        string $display_brand = '',
        string $display_last4 = '',
        ?int $expires_month = null,
        ?int $expires_year = null,
        string $state = 'active'
    ) {
        if ($provider_method_ref === '') {
            throw new \InvalidArgumentException('Stored payment method reference is required.');
        }
        if (preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $gateway_id) !== 1) {
            throw new \InvalidArgumentException('Invalid payment method gateway.');
        }
        $this->id                    = $id;
        $this->client_id             = $client_id;
        $this->gateway_id            = $gateway_id;
        $this->provider_customer_ref = $provider_customer_ref;
        $this->provider_method_ref   = $provider_method_ref;
        $this->display_brand         = $display_brand;
        $this->display_last4         = $display_last4;
        $this->expires_month         = $expires_month;
        $this->expires_year          = $expires_year;
        $this->state                 = $state;
    }

    /**
     * @param object{id:int|string,client_id:int|string,gateway_id:string,provider_customer_ref:?string,provider_method_ref:string,display_brand:string,display_last4:string,expires_month:int|string|null,expires_year:int|string|null,state:string} $row
     */
    public static function from_row(object $row): self
    {
        return new self(
            (int) $row->id,
            (int) $row->client_id,
            (string) $row->gateway_id,
            isset($row->provider_customer_ref) ? (string) $row->provider_customer_ref : null,
            (string) $row->provider_method_ref,
            isset($row->display_brand) ? (string) $row->display_brand : '',
            isset($row->display_last4) ? (string) $row->display_last4 : '',
            isset($row->expires_month) ? (int) $row->expires_month : null,
            isset($row->expires_year) ? (int) $row->expires_year : null,
            (string) $row->state
        );
    }

    public function display_label(): string
    {
        $label = trim($this->display_brand);
        if ($this->display_last4 !== '') {
            $label = trim($label . ' ••••' . $this->display_last4);
        }
        return $label;
    }

    public function is_active(): bool
    {
        return $this->state === 'active';
    }
}
