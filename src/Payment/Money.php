<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class Money
{
    private string $currency;
    private int $minor_units;
    private int $exponent;

    private function __construct(string $currency, int $minor_units, int $exponent)
    {
        $this->currency    = $currency;
        $this->minor_units = $minor_units;
        $this->exponent    = $exponent;
    }

    public static function from_minor(string $currency, int $minor_units): self
    {
        $currency = strtoupper($currency);
        return new self($currency, $minor_units, CurrencyCatalog::exponent($currency));
    }

    public static function from_decimal(string $currency, string $decimal): self
    {
        $currency = strtoupper($currency);
        $exponent = CurrencyCatalog::exponent($currency);
        $pattern  = $exponent === 0 ? '/^\d+$/' : '/^\d+(?:\.\d{1,' . $exponent . '})?$/';
        if (preg_match($pattern, $decimal) !== 1) {
            throw new \InvalidArgumentException('Invalid money amount.');
        }

        $parts    = explode('.', $decimal, 2);
        $whole    = ltrim($parts[0], '0');
        $fraction = str_pad($parts[1] ?? '', $exponent, '0');
        $factor   = self::power_of_ten($exponent);
        $whole    = $whole === '' ? '0' : $whole;
        if (strlen($whole) > 15) {
            throw new \OverflowException('Money amount is too large.');
        }
        $minor = ((int) $whole * $factor) + (int) ($fraction === '' ? '0' : $fraction);
        if ($minor < 0) {
            throw new \OverflowException('Money amount overflow.');
        }

        return new self($currency, $minor, $exponent);
    }

    public function add(self $other): self
    {
        $this->assert_compatible($other);
        if ($other->minor_units > 0 && $this->minor_units > PHP_INT_MAX - $other->minor_units) {
            throw new \OverflowException('Money amount overflow.');
        }
        return new self($this->currency, $this->minor_units + $other->minor_units, $this->exponent);
    }

    public function subtract(self $other): self
    {
        $this->assert_compatible($other);
        if ($other->minor_units > $this->minor_units) {
            throw new \DomainException('Money amount cannot become negative.');
        }
        return new self($this->currency, $this->minor_units - $other->minor_units, $this->exponent);
    }

    public function compare(self $other): int
    {
        $this->assert_compatible($other);
        return $this->minor_units <=> $other->minor_units;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function minor_units(): int
    {
        return $this->minor_units;
    }

    public function exponent(): int
    {
        return $this->exponent;
    }

    public function decimal(): string
    {
        if ($this->exponent === 0) {
            return (string) $this->minor_units;
        }
        $factor = self::power_of_ten($this->exponent);
        return intdiv($this->minor_units, $factor) . '.' .
            str_pad((string) ($this->minor_units % $factor), $this->exponent, '0', STR_PAD_LEFT);
    }

    private function assert_compatible(self $other): void
    {
        if ($this->currency !== $other->currency || $this->exponent !== $other->exponent) {
            throw new \InvalidArgumentException('Cannot combine different currencies.');
        }
    }

    private static function power_of_ten(int $exponent): int
    {
        $value = 1;
        for ($index = 0; $index < $exponent; ++$index) {
            $value *= 10;
        }
        return $value;
    }
}
