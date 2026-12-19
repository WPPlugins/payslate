<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class GatewayStatus
{
    private const VALUES = ['unconfigured', 'checkout_ready', 'ready', 'invalid', 'unavailable'];
    private string $value;

    public function __construct(string $value)
    {
        if (!in_array($value, self::VALUES, true)) {
            throw new \InvalidArgumentException('Invalid gateway status.');
        }
        $this->value = $value;
    }

    public function value(): string
    {
        return $this->value;
    }

    public function checkout_ready(): bool
    {
        return in_array($this->value, ['checkout_ready', 'ready'], true);
    }

    public function webhook_ready(): bool
    {
        return $this->value === 'ready';
    }
}
