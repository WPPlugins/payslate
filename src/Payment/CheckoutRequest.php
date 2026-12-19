<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class CheckoutRequest
{
    public string $attempt_key;
    public Money $amount;
    public ?string $source_token;

    public function __construct(string $attempt_key, Money $amount, ?string $source_token = null)
    {
        if (preg_match('/^[A-Za-z0-9]{32}$/', $attempt_key) !== 1) {
            throw new \InvalidArgumentException('Invalid attempt key.');
        }
        $this->attempt_key  = $attempt_key;
        $this->amount       = $amount;
        $this->source_token = $source_token;
    }
}
