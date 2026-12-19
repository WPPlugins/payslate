<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class RecurringChargeOutcome
{
    public bool $charged;
    public string $reason;
    public ?int $transaction_id;
    public bool $requires_action;

    public function __construct(
        bool $charged,
        string $reason,
        ?int $transaction_id = null,
        bool $requires_action = false
    ) {
        $this->charged         = $charged;
        $this->reason          = $reason;
        $this->transaction_id  = $transaction_id;
        $this->requires_action = $requires_action;
    }
}
