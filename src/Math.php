<?php

declare(strict_types=1);

namespace PaySlate;

use PaySlate\Domain\Money;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

require_once __DIR__ . '/Domain/Money.php';

/**
 * Decimal math helpers using integer arithmetic without bcmath.
 */
final class Math
{
    public static function add(string $a, string $b): string
    {
        return Money::fromDecimal($a)->add(Money::fromDecimal($b))->toDecimal();
    }

    public static function sub(string $a, string $b): string
    {
        return Money::fromDecimal($a)->sub(Money::fromDecimal($b))->toDecimal();
    }

    public static function mul(string $a, string $b): string
    {
        [$a_negative, $a_digits, $a_scale] = self::parseDecimal($a);
        [$b_negative, $b_digits, $b_scale] = self::parseDecimal($b);
        $denominator                       = self::powerOfTen($a_scale + $b_scale);
        $cents                             = self::roundHalfUp($a_digits * $b_digits * 100, $denominator);

        if ($a_negative !== $b_negative) {
            $cents = -$cents;
        }

        return Money::fromCents($cents)->toDecimal();
    }

    public static function div(string $a, string $b, int $scale = 2): string
    {
        [$a_negative, $a_digits, $a_scale] = self::parseDecimal($a);
        [$b_negative, $b_digits, $b_scale] = self::parseDecimal($b);

        if ($b_digits === 0) {
            return self::formatScaled(0, $scale);
        }

        $numerator   = $a_digits * self::powerOfTen($b_scale + $scale);
        $denominator = $b_digits * self::powerOfTen($a_scale);
        $result      = self::roundHalfUp($numerator, $denominator);

        if ($a_negative !== $b_negative) {
            $result = -$result;
        }

        return self::formatScaled($result, $scale);
    }

    /**
     * Compare two decimal strings.
     *
     * @return int -1, 0, or 1
     */
    public static function comp(string $a, string $b): int
    {
        return Money::fromDecimal($a)->comp(Money::fromDecimal($b));
    }

    /**
     * Convert cents to decimal string.
     */
    public static function from_cents(int $cents): string
    {
        return Money::fromCents($cents)->toDecimal();
    }

    /**
     * Convert decimal string to cents.
     */
    public static function to_cents(string $amount): int
    {
        return Money::fromDecimal($amount)->cents();
    }

    /**
     * @return array{bool, int, int}
     */
    private static function parseDecimal(string $value): array
    {
        $value = trim($value);
        if (!preg_match('/^([+-]?)(\d+)(?:\.(\d*))?$/', $value, $matches)) {
            throw new \InvalidArgumentException('Invalid decimal amount.');
        }

        $fraction = $matches[3] ?? '';
        $digits   = ltrim($matches[2] . $fraction, '0');

        return [$matches[1] === '-', (int) ($digits === '' ? '0' : $digits), strlen($fraction)];
    }

    private static function powerOfTen(int $power): int
    {
        $value = 1;
        for ($index = 0; $index < $power; $index++) {
            $value *= 10;
        }
        return $value;
    }

    private static function roundHalfUp(int $numerator, int $denominator): int
    {
        return intdiv($numerator * 2 + $denominator, $denominator * 2);
    }

    private static function formatScaled(int $value, int $scale): string
    {
        if ($scale < 0) {
            throw new \InvalidArgumentException('Scale must be non-negative.');
        }

        if ($scale === 0) {
            return (string) $value;
        }

        $divisor  = self::powerOfTen($scale);
        $absolute = abs($value);
        $decimal  = intdiv($absolute, $divisor) . '.'
            . str_pad((string) ($absolute % $divisor), $scale, '0', STR_PAD_LEFT);

        return $value < 0 ? '-' . $decimal : $decimal;
    }
}
