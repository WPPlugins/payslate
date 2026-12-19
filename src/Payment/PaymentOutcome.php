<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class PaymentOutcome
{
    public bool $applied;
    public string $invoice_status;
    public int $transaction_id;

    public function __construct(bool $applied, string $invoice_status, int $transaction_id)
    {
        $this->applied = $applied;
        $this->invoice_status = $invoice_status;
        $this->transaction_id = $transaction_id;
    }
}
