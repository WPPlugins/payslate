<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class CurrencyCatalog
{
    /** @var array<string, int> */
    private const EXPONENTS = [
        'AUD' => 2,
        'CAD' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'JPY' => 0,
        'USD' => 2,
    ];

    public static function exponent(string $currency): int
    {
        $currency = strtoupper($currency);
        if (!isset(self::EXPONENTS[$currency])) {
            throw new \InvalidArgumentException('Unsupported currency.');
        }

        return self::EXPONENTS[$currency];
    }

    public static function supports(string $currency): bool
    {
        return isset(self::EXPONENTS[strtoupper($currency)]);
    }
}
