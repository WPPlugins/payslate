<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Payment\Contract\ConfigurableProviderInterface;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and validation maps are intentional.
final class SettingsService
{
    private OptionBatch $options;

    public function __construct(?OptionBatch $options = null)
    {
        $this->options = $options ?? new OptionBatch();
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status:int,data:array<string,mixed>}
     */
    public function save(array $body): array
    {
        $current_revision = $this->integer_option('payslate_settings_revision', 1);
        $revision = isset($body['revision']) && is_numeric($body['revision']) ? (int) $body['revision'] : 0;
        if (isset($body['revision']) && $revision !== $current_revision) {
            return $this->failure(409, 'settings_conflict', [
                'message'  => __('Settings changed in another session. Review the latest values and try again.', 'payslate'),
                'revision' => $current_revision,
            ]);
        }

        $writes = [];
        $error = $this->provider_writes($body['provider_settings'] ?? [], $writes);
        if ($error !== null) {
            return $error;
        }

        $error = $this->legacy_secret_writes($body, $writes);
        if ($error !== null) {
            return $error;
        }

        $error = $this->public_writes($body, $writes);
        if ($error !== null) {
            return $error;
        }

        $selected = isset($body['payment_gateway']) && is_scalar($body['payment_gateway'])
            ? sanitize_key((string) $body['payment_gateway'])
            : $this->string_option('payslate_payment_gateway', 'stripe');
        if (!$this->gateway_exists($selected)) {
            return $this->failure(400, 'unknown_payment_provider');
        }
        if (isset($body['payment_gateway'])) {
            $writes['payslate_payment_gateway'] = $selected;
        }

        $next_revision = $current_revision + 1;
        $writes['payslate_settings_revision'] = (string) $next_revision;
        if (!$this->options->apply($writes)) {
            return $this->failure(503, 'settings_write_failed');
        }

        // Signal sharing is not an ordinary option write. Turning it on enrolls
        // a device with Signls and turning it off tears that enrollment down,
        // so it is applied through the runtime after the batch has committed.
        if (array_key_exists('auto_update', $body)) {
            $on = (bool) $body['auto_update'];
            update_option(\PaySlate\Sync\SelfSync::OPTION, $on ? '1' : '0', true);
            \PaySlate\Sync\SelfSync::sync_core_preference($on);
            \PaySlate\Sync\SelfSync::schedule($on);
        }

        if (array_key_exists('signal_sharing', $body)) {
            \PaySlate\Signls\Runtime::save_consent((bool) $body['signal_sharing']);
        }

        $provider = class_exists(PaymentKernel::class) && PaymentKernel::is_built()
            ? PaymentKernel::instance()->gateways()->get($selected)
            : null;
        $provider_ready = $provider !== null && $provider->status()->checkout_ready();

        return [
            'status' => 200,
            'data'   => [
                'updated'        => true,
                'revision'       => $next_revision,
                'provider_ready' => $provider_ready,
                'warning'        => $provider_ready
                    ? ''
                    : __('The selected payment provider still needs configuration.', 'payslate'),
            ],
        ];
    }

    /**
     * @param mixed $provider_settings
     * @param array<string, scalar> $writes
     * @return array{status:int,data:array<string,mixed>}|null
     */
    private function provider_writes($provider_settings, array &$writes): ?array
    {
        if (!is_array($provider_settings)) {
            return $this->failure(400, 'invalid_provider_settings');
        }
        foreach ($provider_settings as $gateway_id => $values) {
            if (!is_string($gateway_id) || !is_array($values)) {
                return $this->failure(400, 'invalid_provider_settings');
            }
            $gateway = PaymentKernel::instance()->gateways()->get($gateway_id);
            if (!$gateway instanceof ConfigurableProviderInterface) {
                return $this->failure(400, 'unknown_payment_provider');
            }
            $fields = [];
            foreach ($gateway->settings_fields() as $field) {
                $fields[$field->key] = $field;
            }
            foreach ($values as $key => $value) {
                if (!is_string($key) || !isset($fields[$key]) || !is_scalar($value)) {
                    return $this->failure(400, 'invalid_provider_field');
                }
                $field = $fields[$key];
                $clean = sanitize_text_field((string) $value);
                if ($field->type === 'select' && !array_key_exists($clean, $field->choices)) {
                    return $this->failure(400, 'invalid_provider_field');
                }
                if ($field->secret && $clean === '') {
                    continue;
                }
                $option = PaymentKernel::instance()->credentials()->option_name($gateway_id, $key);
                $writes[$option] = $clean;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, scalar> $writes
     * @return array{status:int,data:array<string,mixed>}|null
     */
    private function legacy_secret_writes(array $body, array &$writes): ?array
    {
        $secret_options = [
            'stripe_secret_key'     => 'payslate_stripe_secret_key',
            'stripe_webhook_secret' => 'payslate_stripe_webhook_secret',
            'square_access_token'   => 'payslate_square_access_token',
            'square_webhook_secret' => 'payslate_square_webhook_secret',
        ];
        foreach ($secret_options as $field => $option) {
            if (!isset($body[$field]) || $body[$field] === '') {
                continue;
            }
            if (!is_scalar($body[$field])) {
                return $this->failure(400, 'invalid_provider_field');
            }
            $plaintext = sanitize_text_field((string) $body[$field]);
            $writes[$option] = $plaintext;
            if ($field === 'stripe_secret_key') {
                $writes['payslate_stripe_key_last4'] = substr($plaintext, -4);
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, scalar> $writes
     * @return array{status:int,data:array<string,mixed>}|null
     */
    private function public_writes(array $body, array &$writes): ?array
    {
        $text_options = [
            'company_name' => 'payslate_company_name', 'company_email' => 'payslate_company_email',
            'company_address' => 'payslate_company_address', 'company_phone' => 'payslate_company_phone',
            'company_tax_id' => 'payslate_company_tax_id', 'company_zelle' => 'payslate_company_zelle',
            'company_tagline' => 'payslate_company_tagline', 'invoice_prefix' => 'payslate_invoice_prefix',
            'default_currency' => 'payslate_default_currency', 'checkout_text' => 'payslate_checkout_text',
            'square_app_id' => 'payslate_square_app_id', 'square_location_id' => 'payslate_square_location_id',
            'stripe_publishable_key' => 'payslate_stripe_publishable_key',
            'email_from_name' => 'payslate_email_from_name',
        ];
        foreach ($text_options as $field => $option) {
            if (!isset($body[$field])) {
                continue;
            }
            if (!is_scalar($body[$field])) {
                return $this->failure(400, 'invalid_settings_field');
            }
            $writes[$option] = sanitize_text_field((string) $body[$field]);
        }

        $url_errors = [];
        foreach (['terms_url', 'privacy_url'] as $field) {
            if (!isset($body[$field])) {
                continue;
            }
            if (!is_scalar($body[$field])) {
                return $this->failure(400, 'invalid_settings_urls');
            }
            $raw = trim((string) wp_unslash($body[$field]));
            $url = $raw === '' ? '' : esc_url_raw($raw, ['http', 'https', 'mailto']);
            $scheme = $url !== '' ? wp_parse_url($url, PHP_URL_SCHEME) : '';
            if ($raw !== '' && ($url === '' || !is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https', 'mailto'], true))) {
                $url_errors[$field] = __('Invalid URL.', 'payslate');
                continue;
            }
            $writes['payslate_' . $field] = $url;
        }
        if ($url_errors !== []) {
            return $this->failure(400, 'invalid_settings_urls', [
                'message' => __('Please correct the highlighted URLs.', 'payslate'),
                'data'    => ['status' => 400, 'params' => $url_errors],
            ]);
        }

        if (isset($body['default_due_days'])) {
            if (!is_numeric($body['default_due_days']) || (int) $body['default_due_days'] < 0) {
                return $this->failure(400, 'invalid_default_due_days');
            }
            $writes['payslate_default_due_days'] = (string) (int) $body['default_due_days'];
        }
        foreach (
            [
                'delete_data_on_uninstall',
                'show_credit',
                'send_payment_receipts',
                'send_overdue_reminders',
            ] as $field
        ) {
            if (array_key_exists($field, $body)) {
                $writes['payslate_' . $field] = $body[$field] ? '1' : '0';
            }
        }
        if (isset($body['accent_color'])) {
            $accent = is_scalar($body['accent_color'])
                ? sanitize_hex_color((string) wp_unslash($body['accent_color']))
                : null;
            if (!is_string($accent) || $accent === '') {
                return $this->failure(400, 'invalid_accent_color', [
                    'message' => __('Accent color must be a valid hex color.', 'payslate'),
                ]);
            }
            $writes['payslate_accent_color'] = $accent;
        }
        if (isset($body['square_mode'])) {
            $mode = is_scalar($body['square_mode']) ? sanitize_key((string) $body['square_mode']) : '';
            if (!in_array($mode, ['sandbox', 'production'], true)) {
                return $this->failure(400, 'invalid_square_mode');
            }
            $writes['payslate_square_mode'] = $mode;
        }
        return null;
    }

    private function gateway_exists(string $gateway_id): bool
    {
        if (class_exists(PaymentKernel::class) && PaymentKernel::is_built()) {
            return PaymentKernel::instance()->gateways()->get($gateway_id) !== null;
        }
        return in_array($gateway_id, ['stripe', 'square'], true);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{status:int,data:array<string,mixed>}
     */
    private function failure(int $status, string $code, array $extra = []): array
    {
        return ['status' => $status, 'data' => ['code' => $code] + $extra];
    }

    private function integer_option(string $name, int $default): int
    {
        $value = get_option($name, $default);
        return is_numeric($value) ? (int) $value : $default;
    }

    private function string_option(string $name, string $default): string
    {
        $value = get_option($name, $default);
        return is_scalar($value) ? (string) $value : $default;
    }
}
