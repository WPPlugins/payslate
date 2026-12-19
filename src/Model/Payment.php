<?php

declare(strict_types=1);

namespace PaySlate\Model;

use PaySlate\Math;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class Payment
{
    public int $id;
    public int $invoice_id;
    public string $amount;
    public string $refunded_amount;
    public string $currency;
    public string $method;
    public ?string $stripe_event_id;
    public ?string $stripe_session_id;
    public ?string $stripe_payment_intent_id;
    public ?string $square_payment_id;
    public ?string $square_event_id;
    public string $status;
    public ?string $note;
    public ?string $paid_at;
    public string $created_at;

    private function __construct()
    {
    }

    public static function from_row(object $row): self
    {
        $payment                           = new self();
        $payment->id                       = (int) ($row->id ?? 0);
        $payment->invoice_id               = (int) ($row->invoice_id ?? 0);
        $payment->amount                   = $row->amount ?? '0.00';
        $payment->refunded_amount          = $row->refunded_amount ?? '0.00';
        $payment->currency                 = $row->currency ?? 'USD';
        $payment->method                   = $row->method ?? '';
        $payment->stripe_event_id          = $row->stripe_event_id ?? null;
        $payment->stripe_session_id        = $row->stripe_session_id ?? null;
        $payment->stripe_payment_intent_id = $row->stripe_payment_intent_id ?? null;
        $payment->square_payment_id        = $row->square_payment_id ?? null;
        $payment->square_event_id          = $row->square_event_id ?? null;
        $payment->status                   = $row->status ?? '';
        $payment->note                     = $row->note ?? null;
        $payment->paid_at                  = $row->paid_at ?? null;
        $payment->created_at               = $row->created_at ?? '';

        return $payment;
    }

    public function net_amount(): string
    {
        return Math::sub($this->amount, $this->refunded_amount);
    }

    public function is_fully_refunded(): bool
    {
        return Math::comp($this->refunded_amount, $this->amount) >= 0;
    }
}
