<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class WebhookOutcome
{
    private const TYPES = ['payment', 'refund', 'dispute', 'reversal', 'failure', 'ignore'];
    private const AMOUNT_SEMANTICS = ['incremental', 'cumulative'];
    public string $type;
    public string $event_id;
    public ?string $transaction_id;
    public ?string $adjustment_id;
    public ?Money $amount;
    public ?string $attempt_key;
    public string $amount_semantics;

    public function __construct(
        string $type,
        string $event_id,
        ?string $transaction_id,
        ?string $adjustment_id,
        ?Money $amount,
        ?string $attempt_key,
        string $amount_semantics = 'incremental'
    ) {
        if (
            !in_array($type, self::TYPES, true)
            || !in_array($amount_semantics, self::AMOUNT_SEMANTICS, true)
            || $event_id === ''
        ) {
            throw new \InvalidArgumentException('Invalid webhook outcome.');
        }
        $this->type = $type;
        $this->event_id = $event_id;
        $this->transaction_id = $transaction_id;
        $this->adjustment_id = $adjustment_id;
        $this->amount = $amount;
        $this->attempt_key = $attempt_key;
        $this->amount_semantics = $amount_semantics;
    }
}
