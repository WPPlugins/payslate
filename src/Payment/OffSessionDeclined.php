<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class OffSessionDeclined extends \RuntimeException
{
    private bool $requires_action;

    public function __construct(string $message, bool $requires_action = false)
    {
        parent::__construct($message);
        $this->requires_action = $requires_action;
    }

    public function requires_action(): bool
    {
        return $this->requires_action;
    }
}
