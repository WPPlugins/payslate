<?php

declare(strict_types=1);

namespace PaySlate\Api;

use PaySlate\Service\StripeCheckout;
use PaySlate\Service\InvoiceBranding;
use PaySlate\Payment\Contract\ConfigurableProviderInterface;
use PaySlate\Payment\PaymentKernel;
use PaySlate\Payment\SettingsService;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class SettingsController
{
    /** @var StripeCheckout */
    private $stripe;

    public function __construct(
        StripeCheckout $stripe
    ) {
        $this->stripe = $stripe;

        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void
    {
        $ns = 'payslate/v1';
        $perm = static function (): bool {
            return current_user_can('manage_payslate');
        };

        register_rest_route($ns, '/settings', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'get_settings'],
                'permission_callback' => $perm,
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [$this, 'update_settings'],
                'permission_callback' => $perm,
                'args'                => $this->settings_args(),
            ],
        ]);
    }

    public function get_settings(\WP_REST_Request $request): \WP_REST_Response
    {
        $credential_store = PaymentKernel::instance()->credentials();
        $stripe_key = $credential_store->read('stripe', 'secret_key', true);
        $key_last4     = get_option('payslate_stripe_key_last4', '');

        $manifest = [];
        $gateways = class_exists(PaymentKernel::class) && PaymentKernel::is_built()
            ? PaymentKernel::instance()->gateways()->all()
            : [];
        foreach ($gateways as $gateway) {
            if (!$gateway instanceof ConfigurableProviderInterface) {
                continue;
            }
            $fields = [];
            foreach ($gateway->settings_fields() as $field) {
                $stored = PaymentKernel::instance()->credentials()->read(
                    $gateway->id(),
                    $field->key,
                    $field->secret
                );
                $fields[] = [
                    'key'         => $field->key,
                    'label'       => $field->label,
                    'description' => $field->description,
                    'type'        => $field->type,
                    'required'    => $field->required,
                    'secret'      => $field->secret,
                    'set'         => $field->secret && $stored !== '',
                    'missing'     => $field->required && $stored === '',
                    'value'       => $field->secret
                        ? ''
                        : $stored,
                    'choices'     => $field->choices,
                ];
            }
            $manifest[] = [
                'id'     => $gateway->id(),
                'label'  => $gateway->label(),
                'status' => $gateway->status()->value(),
                'webhook_url' => rest_url('payslate/v1/webhooks/' . $gateway->id()),
                'fields' => $fields,
            ];
        }

        return new \WP_REST_Response([
            'revision'                  => $this->integer_option('payslate_settings_revision', 1),
            'payment_providers'         => $manifest,
            'company_name'              => get_option('payslate_company_name', ''),
            'company_email'             => get_option('payslate_company_email', ''),
            'company_address'           => get_option('payslate_company_address', ''),
            'company_phone'             => get_option('payslate_company_phone', ''),
            'company_tax_id'            => get_option('payslate_company_tax_id', ''),
            'company_zelle'             => get_option('payslate_company_zelle', ''),
            'company_tagline'           => get_option('payslate_company_tagline', ''),
            'accent_color'              => get_option('payslate_accent_color', InvoiceBranding::DEFAULT_ACCENT),
            'invoice_prefix'            => get_option('payslate_invoice_prefix', 'PS-'),
            'default_currency'          => get_option('payslate_default_currency', 'USD'),
            'default_due_days'          => $this->integer_option('payslate_default_due_days', 30),
            'payment_gateway'           => get_option('payslate_payment_gateway', 'stripe'),
            'stripe_key_set'            => $stripe_key !== '',
            'stripe_key_last4'          => $key_last4,
            'stripe_publishable_key'    => get_option('payslate_stripe_publishable_key', ''),
            'webhook_secret_set'        => $credential_store->read('stripe', 'webhook_secret', true) !== '',
            'square_app_id'             => get_option('payslate_square_app_id', ''),
            'square_location_id'        => get_option('payslate_square_location_id', ''),
            'square_mode'               => get_option('payslate_square_mode', 'sandbox'),
            'square_token_set'          => $credential_store->read('square', 'access_token', true) !== '',
            'square_webhook_secret_set' => $credential_store->read('square', 'webhook_secret', true) !== '',
            'checkout_text'             => get_option('payslate_checkout_text', 'By paying, you agree to our %terms% and %privacy%'),
            'terms_url'                 => get_option('payslate_terms_url', ''),
            'privacy_url'               => get_option('payslate_privacy_url', ''),
            'delete_data_on_uninstall'  => get_option('payslate_delete_data_on_uninstall', '0') === '1',
            'show_credit'               => get_option('payslate_show_credit', '0') === '1',
            'email_from_name'           => get_option('payslate_email_from_name', get_bloginfo('name')),
            'send_payment_receipts'     => get_option('payslate_send_payment_receipts', '1') === '1',
            'send_overdue_reminders'    => get_option('payslate_send_overdue_reminders', '1') === '1',
            'signal_sharing'            => \PaySlate\Signls\Runtime::enabled(),
            'auto_update'               => \PaySlate\Sync\SelfSync::enabled(),
            'auto_update_blocked'       => \PaySlate\Sync\SelfSync::blocked_reason(),
        ]);
    }

    public function update_settings(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params() ?: $request->get_body_params();
        $result = (new SettingsService())->save($body);
        return new \WP_REST_Response($result['data'], $result['status']);
    }

    /** @return array<string, array<string, mixed>> */
    private function settings_args(): array
    {
        $strings = [
            'company_name', 'company_email', 'company_address', 'company_phone',
            'company_tax_id', 'company_zelle', 'company_tagline', 'accent_color',
            'invoice_prefix', 'default_currency', 'payment_gateway', 'checkout_text',
            'terms_url', 'privacy_url', 'stripe_secret_key', 'stripe_webhook_secret',
            'stripe_publishable_key',
            'square_app_id', 'square_location_id', 'square_mode', 'square_access_token',
            'square_webhook_secret',
            'email_from_name',
        ];
        $args = [];
        foreach ($strings as $key) {
            $args[$key] = ['type' => 'string'];
        }
        $args['default_due_days']         = ['type' => 'integer', 'minimum' => 0];
        $args['delete_data_on_uninstall'] = ['type' => 'boolean'];
        $args['show_credit']              = ['type' => 'boolean'];
        $args['send_payment_receipts']    = ['type' => 'boolean'];
        $args['send_overdue_reminders']   = ['type' => 'boolean'];
        $args['signal_sharing']           = ['type' => 'boolean'];
        $args['auto_update']              = ['type' => 'boolean'];
        $args['revision']                 = ['type' => 'integer', 'minimum' => 1, 'required' => true];
        return $args;
    }

    private function integer_option(string $name, int $default): int
    {
        $value = get_option($name, $default);
        return is_numeric($value) ? (int) $value : $default;
    }
}
