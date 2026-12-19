<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- Guard and precise row shape are intentional.
final class CheckoutAttempt
{
    public int $id;
    public string $key;
    public int $invoice_id;
    public string $gateway_id;
    public Money $amount;
    public string $state;
    public ?string $provider_id;
    public ?string $lease_owner;
    public int $version;

    /**
     * @param object{id:int|string,attempt_key:string,invoice_id:int|string,gateway_id:string,amount_minor:int|string,currency:string,state:string,provider_id:?string,lease_owner:?string,version:int|string} $row
     */
    public static function from_row(object $row): self
    {
        $attempt                = new self();
        $attempt->id            = (int) $row->id;
        $attempt->key           = (string) $row->attempt_key;
        $attempt->invoice_id    = (int) $row->invoice_id;
        $attempt->gateway_id    = (string) $row->gateway_id;
        $attempt->amount        = Money::from_minor((string) $row->currency, (int) $row->amount_minor);
        $attempt->state         = (string) $row->state;
        $attempt->provider_id   = isset($row->provider_id) ? (string) $row->provider_id : null;
        $attempt->lease_owner   = isset($row->lease_owner) ? (string) $row->lease_owner : null;
        $attempt->version       = (int) $row->version;
        return $attempt;
    }
}
