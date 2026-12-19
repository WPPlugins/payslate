<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Service\KeyVault;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class CredentialStore
{
    /** @var array<string, string> */
    private const LEGACY = [
        'stripe.publishable_key' => 'payslate_stripe_publishable_key',
        'stripe.secret_key'      => 'payslate_stripe_secret_key',
        'stripe.webhook_secret'  => 'payslate_stripe_webhook_secret',
        'square.mode'            => 'payslate_square_mode',
        'square.application_id'  => 'payslate_square_app_id',
        'square.location_id'     => 'payslate_square_location_id',
        'square.access_token'    => 'payslate_square_access_token',
        'square.webhook_secret'  => 'payslate_square_webhook_secret',
    ];

    public function option_name(string $gateway, string $field): string
    {
        $this->assert_key($gateway, $field);
        return self::LEGACY[$gateway . '.' . $field] ?? 'payslate_gw_' . $gateway . '_' . $field;
    }

    public function read(string $gateway, string $field, bool $secret): string
    {
        $option = $this->option_name($gateway, $field);
        $value = get_option($option, '');
        if (!is_scalar($value)) {
            return '';
        }

        $stored = (string) $value;
        if (!$secret || $stored === '') {
            return $stored;
        }

        // Convert credentials written by older PaySlate releases to the normal
        // WordPress option format on first successful read.
        $plaintext = KeyVault::decrypt($stored);
        if ($plaintext !== '') {
            update_option($option, $plaintext, false);
            return $plaintext;
        }

        return $stored;
    }

    public function store(string $gateway, string $field, string $value, bool $secret): bool
    {
        $option = $this->option_name($gateway, $field);
        return update_option($option, $value, false);
    }

    public function status(string $gateway, string $field): string
    {
        return $this->read($gateway, $field, true) === ''
            ? 'missing'
            : 'ready';
    }

    private function assert_key(string $gateway, string $field): void
    {
        if (
            preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $gateway) !== 1 ||
            preg_match('/^[a-z][a-z0-9_]{1,63}$/', $field) !== 1
        ) {
            throw new \InvalidArgumentException('Invalid credential key.');
        }
    }
}
