<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class SettingsRegistry
{
    /** @var array<string, array<string, SettingField>> */
    private array $fields = [];

    /** @param array<int, mixed> $fields */
    public function register(string $gateway, array $fields): void
    {
        if (isset($this->fields[$gateway])) {
            throw new \DomainException('Duplicate settings gateway.');
        }
        foreach ($fields as $field) {
            if (!$field instanceof SettingField || isset($this->fields[$gateway][$field->key])) {
                throw new \DomainException('Invalid settings field.');
            }
            $this->fields[$gateway][$field->key] = $field;
        }
    }

    /** @return array<string, array<string, SettingField>> */
    public function all(): array
    {
        return $this->fields;
    }
}
