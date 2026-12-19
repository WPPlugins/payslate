<?php

declare(strict_types=1);

namespace PaySlate\Domain;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class Money
{
    private int $cents;
    private string $currency;

    private function __construct(int $cents, string $currency)
    {
        $this->cents    = $cents;
        $this->currency = $currency;
    }

    public static function fromDecimal(string $amount, string $currency = 'USD'): self
    {
        [$negative, $digits, $scale] = self::parseDecimal($amount);
        $divisor                     = self::powerOfTen($scale);
        $absolute                    = self::roundHalfUp($digits * 100, $divisor);

        return new self($negative ? -$absolute : $absolute, $currency);
    }

    public static function fromCents(int $cents, string $currency = 'USD'): self
    {
        return new self($cents, $currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);
        return new self($this->cents + $other->cents, $this->currency);
    }

    public function sub(self $other): self
    {
        $this->assertSameCurrency($other);
        return new self($this->cents - $other->cents, $this->currency);
    }

    public function comp(self $other): int
    {
        $this->assertSameCurrency($other);
        return $this->cents <=> $other->cents;
    }

    public function multiplyByDecimal(string $factor, int $scale = 2): self
    {
        if ($scale < 0) {
            throw new \InvalidArgumentException('Scale must be non-negative.');
        }

        [$negative, $digits, $factor_scale] = self::parseDecimal($factor);
        $output_multiplier                  = self::powerOfTen($scale);
        $factor_divisor                     = self::powerOfTen($factor_scale);
        $absolute_units                     = self::roundHalfUp(
            abs($this->cents) * $digits * $output_multiplier,
            100 * $factor_divisor
        );
        $is_negative                        = ($this->cents < 0) !== $negative;
        $signed_units                       = $is_negative ? -$absolute_units : $absolute_units;

        if ($scale > 2) {
            $cents = self::roundSignedHalfUp($signed_units, self::powerOfTen($scale - 2));
        } elseif ($scale < 2) {
            $cents = $signed_units * self::powerOfTen(2 - $scale);
        } else {
            $cents = $signed_units;
        }

        return new self($cents, $this->currency);
    }

    public function toDecimal(): string
    {
        $absolute = abs($this->cents);
        $value    = intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);

        return $this->cents < 0 ? '-' . $value : $value;
    }

    public function cents(): int
    {
        return $this->cents;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new \InvalidArgumentException('Cannot operate on different currencies.');
        }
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

    private static function roundSignedHalfUp(int $numerator, int $denominator): int
    {
        $rounded = self::roundHalfUp(abs($numerator), $denominator);
        return $numerator < 0 ? -$rounded : $rounded;
    }
}
