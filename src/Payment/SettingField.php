<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class SettingField
{
    public string $key;
    public string $label;
    public string $description;
    public string $type;
    public bool $required;
    public bool $secret;
    public string $sanitizer;
    /** @var array<string, string> */
    public array $choices;

    /** @param array<string, string> $choices */
    public function __construct(
        string $key,
        string $label,
        string $description,
        string $type,
        bool $required,
        bool $secret,
        string $sanitizer,
        array $choices = []
    ) {
        if (
            preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key) !== 1 ||
            !in_array($type, ['text', 'password', 'select'], true) ||
            !in_array($sanitizer, ['text', 'key', 'url'], true) ||
            ($type === 'select' && $choices === [])
        ) {
            throw new \InvalidArgumentException('Invalid settings field.');
        }
        $this->key = $key;
        $this->label = $label;
        $this->description = $description;
        $this->type = $type;
        $this->required = $required;
        $this->secret = $secret;
        $this->sanitizer = $sanitizer;
        $this->choices = $choices;
    }
}
