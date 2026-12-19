<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Gateway\GatewayInterface;
use PaySlate\Math;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class StripeCheckout implements GatewayInterface
{
    /** @var InvoiceRepository */
    private $repository;

    /** @var ClientRepository */
    private $clients;

    public function __construct(InvoiceRepository $repository, ClientRepository $clients)
    {
        $this->repository = $repository;
        $this->clients    = $clients;
    }

    public function id(): string
    {
        return 'stripe';
    }

    public function label(): string
    {
        return __('Stripe', 'payslate');
    }

    public function is_configured(): bool
    {
        return $this->get_secret_key() !== '' && $this->get_publishable_key() !== '';
    }

    public function begin_checkout(object $invoice, string $amount, \WP_REST_Request $request): array
    {
        $result     = $this->create_payment_intent($invoice, $amount);
        $invoice_id = property_exists($invoice, 'id') ? (int) $invoice->id : 0;

        $this->repository->log_activity(
            $invoice_id,
            'checkout_created',
            null,
            (string) wp_json_encode(['payment_intent' => $result['payment_intent']])
        );

        return [
            'client_secret'   => $result['client_secret'],
            'publishable_key' => $this->get_publishable_key(),
        ];
    }

    public function create_payment_intent(
        object $invoice,
        string $amount,
        ?string $idempotency_key = null
    ): array {
        if (Math::comp($amount, '0') <= 0) {
            throw new \RuntimeException(
                esc_html__('Cannot create a payment for $0 or less.', 'payslate')
            );
        }

        $secret_key = $this->get_secret_key();
        if (empty($secret_key)) {
            throw new \RuntimeException(
                esc_html__('Stripe secret key is not configured.', 'payslate')
            );
        }

        $currency = strtolower($invoice->currency ?? get_option('payslate_default_currency', 'USD'));

        $params = [
            'amount'                          => Math::to_cents($amount),
            'currency'                        => $currency,
            'automatic_payment_methods[enabled]' => 'true',
            'description'                     => sprintf(
                /* translators: %s: invoice number */
                __('Invoice %s', 'payslate'),
                $invoice->invoice_number
            ),
            'metadata[invoice_id]'            => $invoice->id,
            'metadata[public_token]'          => $invoice->public_token,
            'metadata[source]'                => 'payslate',
        ];
        if ($idempotency_key !== null && $idempotency_key !== '') {
            $params['metadata[attempt_key]'] = $idempotency_key;
        }

        $client_email = $this->get_client_email($invoice);
        if (!empty($client_email)) {
            $params['receipt_email'] = $client_email;
        }

        $params = apply_filters('payslate_payment_intent_params', $params, $invoice);

        $response = $this->stripe_request('payment_intents', $params, 'POST', $idempotency_key);

        return [
            'client_secret'   => $response['client_secret'],
            'payment_intent'  => $response['id'],
        ];
    }

    public function create_session(object $invoice, ?string $amount = null): string
    {
        $amount = $amount ?? $this->get_amount_due($invoice);

        if (Math::comp($amount, '0') <= 0) {
            throw new \RuntimeException(
                esc_html__('Cannot create a payment session for $0 or less.', 'payslate')
            );
        }

        $secret_key = $this->get_secret_key();
        if (empty($secret_key)) {
            throw new \RuntimeException(
                esc_html__('Stripe secret key is not configured.', 'payslate')
            );
        }

        $currency = $invoice->currency ?? get_option('payslate_default_currency', 'USD');

        $params = [
            'mode'                       => 'payment',
            'expires_at'                 => time() + 3600,
            'success_url'                => site_url(sprintf('/invoice/%s?status=success', $invoice->public_token)),
            'cancel_url'                 => site_url(sprintf('/invoice/%s', $invoice->public_token)),
            'line_items[0][price_data][currency]'              => strtolower($currency),
            'line_items[0][price_data][unit_amount]'           => Math::to_cents($amount),
            'line_items[0][price_data][product_data][name]'    => sprintf(
                /* translators: %s: invoice number */
                __('Invoice %s', 'payslate'),
                $invoice->invoice_number
            ),
            'line_items[0][quantity]'                          => 1,
            'metadata[invoice_id]'                             => $invoice->id,
            'metadata[public_token]'                           => $invoice->public_token,
            'metadata[source]'                                 => 'payslate',
            'payment_intent_data[metadata][invoice_id]'        => $invoice->id,
            'payment_intent_data[metadata][public_token]'      => $invoice->public_token,
            'payment_intent_data[metadata][source]'            => 'payslate',
        ];

        $client_email = $this->get_client_email($invoice);
        if (!empty($client_email)) {
            $params['customer_email'] = $client_email;
        }

        $params = apply_filters('payslate_checkout_session_params', $params, $invoice);

        $response = $this->stripe_request('checkout/sessions', $params);

        $invoice_id = property_exists($invoice, 'id') ? (int) $invoice->id : 0;
        $this->repository->log_activity(
            $invoice_id,
            'checkout_created',
            null,
            (string) wp_json_encode(['session_id' => $response['id']])
        );

        return $response['url'];
    }

    public function expire_session(string $session_id): void
    {
        $this->stripe_request("checkout/sessions/{$session_id}/expire", []);
    }

    public function cancel_payment_intent(string $payment_intent_id): void
    {
        $this->stripe_request("payment_intents/{$payment_intent_id}/cancel", []);
    }

    /**
     * Create a Stripe Customer and a SetupIntent authorizing future off-session
     * charges. Setting usage=off_session is what lets Stripe mark later renewal
     * charges as merchant-initiated so the payer need not re-authenticate.
     *
     * @return array{client_secret: string, setup_intent: string, customer: string}
     */
    public function create_setup_intent(int $client_id, string $customer_ref = ''): array
    {
        if ($this->get_secret_key() === '') {
            throw new \RuntimeException(esc_html__('Stripe secret key is not configured.', 'payslate'));
        }
        $customer = $customer_ref !== '' ? $customer_ref : $this->create_customer($client_id);
        $response = $this->stripe_request('setup_intents', [
            'customer'                           => $customer,
            'usage'                              => 'off_session',
            'automatic_payment_methods[enabled]' => 'true',
            'metadata[client_id]'                => $client_id,
            'metadata[source]'                   => 'payslate',
        ]);
        return [
            'client_secret' => (string) ($response['client_secret'] ?? ''),
            'setup_intent'  => (string) ($response['id'] ?? ''),
            'customer'      => $customer,
        ];
    }

    /** @return array{payment_method: string, customer: string, status: string} */
    public function retrieve_setup_intent(string $setup_intent_id): array
    {
        $response = $this->stripe_request('setup_intents/' . rawurlencode($setup_intent_id), [], 'GET');
        return [
            'payment_method' => (string) ($response['payment_method'] ?? ''),
            'customer'       => (string) ($response['customer'] ?? ''),
            'status'         => (string) ($response['status'] ?? ''),
        ];
    }

    /** @return array{brand: string, last4: string, exp_month: ?int, exp_year: ?int} */
    public function retrieve_payment_method(string $payment_method_id): array
    {
        $response = $this->stripe_request('payment_methods/' . rawurlencode($payment_method_id), [], 'GET');
        $card = isset($response['card']) && is_array($response['card']) ? $response['card'] : [];
        return [
            'brand'     => isset($card['brand']) && is_scalar($card['brand']) ? (string) $card['brand'] : '',
            'last4'     => isset($card['last4']) && is_scalar($card['last4']) ? (string) $card['last4'] : '',
            'exp_month' => isset($card['exp_month']) && is_numeric($card['exp_month']) ? (int) $card['exp_month'] : null,
            'exp_year'  => isset($card['exp_year']) && is_numeric($card['exp_year']) ? (int) $card['exp_year'] : null,
        ];
    }

    /**
     * Charge a stored payment method while the payer is absent.
     *
     * The attempt key is sent as the Idempotency-Key header, so a retried call
     * can never create a second charge.
     *
     * @return array{payment_intent: string, status: string}
     */
    public function charge_off_session(
        string $customer_ref,
        string $method_ref,
        int $amount_minor,
        string $currency,
        string $attempt_key,
        int $invoice_id
    ): array {
        if ($this->get_secret_key() === '') {
            throw new \RuntimeException(esc_html__('Stripe secret key is not configured.', 'payslate'));
        }
        if ($amount_minor <= 0) {
            throw new \RuntimeException(esc_html__('Cannot create a payment for $0 or less.', 'payslate'));
        }
        $result = $this->stripe_request_result('payment_intents', [
            'amount'                 => $amount_minor,
            'currency'               => strtolower($currency),
            'customer'               => $customer_ref,
            'payment_method'         => $method_ref,
            'off_session'            => 'true',
            'confirm'                => 'true',
            'metadata[invoice_id]'   => $invoice_id,
            'metadata[attempt_key]'  => $attempt_key,
            'metadata[source]'       => 'payslate',
        ], $attempt_key);

        if ($result['code'] >= 400) {
            $error   = isset($result['body']['error']) && is_array($result['body']['error'])
                ? $result['body']['error']
                : [];
            $code    = isset($error['code']) && is_scalar($error['code']) ? (string) $error['code'] : '';
            $type    = isset($error['type']) && is_scalar($error['type']) ? (string) $error['type'] : '';
            $message = isset($error['message']) && is_scalar($error['message'])
                ? (string) $error['message']
                : 'Stripe declined the payment.';
            if ($code === 'authentication_required') {
                throw new \PaySlate\Payment\OffSessionDeclined(esc_html($message), true);
            }
            if ($code !== '' || $type === 'card_error') {
                throw new \PaySlate\Payment\OffSessionDeclined(esc_html($message), false);
            }
            throw new \RuntimeException(sprintf(
                /* translators: %s: error message */
                esc_html__('Stripe API error: %s', 'payslate'),
                esc_html($message)
            ));
        }

        $intent_id     = $result['body']['id'] ?? null;
        $intent_status = $result['body']['status'] ?? null;
        return [
            'payment_intent' => is_scalar($intent_id) ? (string) $intent_id : '',
            'status'         => is_scalar($intent_status) ? (string) $intent_status : '',
        ];
    }

    private function create_customer(int $client_id): string
    {
        $response = $this->stripe_request('customers', [
            'metadata[client_id]' => $client_id,
            'metadata[source]'    => 'payslate',
        ]);
        $customer = (string) ($response['id'] ?? '');
        if ($customer === '') {
            throw new \RuntimeException(esc_html__('Stripe did not return a customer.', 'payslate'));
        }
        return $customer;
    }

    /**
     * Perform a Stripe request without throwing on a 4xx, so the caller can read
     * the decline code. Transport failures still throw.
     *
     * @param array<string, mixed> $params
     * @return array{code: int, body: array<mixed>}
     */
    private function stripe_request_result(
        string $endpoint,
        array $params,
        ?string $idempotency_key = null
    ): array {
        $args = [
            'method'  => 'POST',
            'headers' => [
                'Authorization' => 'Bearer ' . $this->get_secret_key(),
                'Content-Type'  => 'application/x-www-form-urlencoded',
            ],
            'timeout' => 30,
            'body'    => $params,
        ];
        if ($idempotency_key !== null && $idempotency_key !== '') {
            $args['headers']['Idempotency-Key'] = $idempotency_key;
        }
        $response = wp_remote_request(sprintf('https://api.stripe.com/v1/%s', $endpoint), $args);
        if (is_wp_error($response)) {
            throw new \RuntimeException(sprintf(
                /* translators: %s: error message */
                esc_html__('Stripe API error: %s', 'payslate'),
                esc_html($response->get_error_message())
            ));
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return [
            'code' => (int) wp_remote_retrieve_response_code($response),
            'body' => is_array($body) ? $body : [],
        ];
    }

    private function stripe_request(
        string $endpoint,
        array $params,
        string $method = 'POST',
        ?string $idempotency_key = null
    ): array {
        $secret_key = $this->get_secret_key();

        $args = [
            'method'  => $method,
            'headers' => [
                'Authorization' => 'Bearer ' . $secret_key,
                'Content-Type'  => 'application/x-www-form-urlencoded',
            ],
            'timeout' => 30,
        ];
        if ($idempotency_key !== null && $idempotency_key !== '') {
            $args['headers']['Idempotency-Key'] = $idempotency_key;
        }

        if ($method === 'POST' && !empty($params)) {
            $args['body'] = $params;
        }

        $url      = sprintf('https://api.stripe.com/v1/%s', $endpoint);
        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            throw new \RuntimeException(
                sprintf(
                    /* translators: %s: error message */
                    esc_html__('Stripe API error: %s', 'payslate'),
                    esc_html($response->get_error_message())
                )
            );
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $code = wp_remote_retrieve_response_code($response);

        if ($code >= 400) {
            $message = $body['error']['message'] ?? esc_html__('Unknown Stripe error', 'payslate');
            throw new \RuntimeException(
                sprintf(
                    /* translators: %s: error message */
                    esc_html__('Stripe API error: %s', 'payslate'),
                    esc_html($message)
                )
            );
        }

        return $body;
    }

    private function get_secret_key(): string
    {
        return KeyVault::read_option('payslate_stripe_secret_key');
    }

    public static function encrypt_key(string $plaintext): string
    {
        return KeyVault::encrypt($plaintext);
    }

    public function get_publishable_key(): string
    {
        return get_option('payslate_stripe_publishable_key', '');
    }

    private function get_amount_due(object $invoice): string
    {
        $subtotal = $this->repository->subtotal((int) $invoice->id);
        $tax      = $this->repository->tax_total((int) $invoice->id);
        $paid     = $this->repository->amount_paid((int) $invoice->id);
        $total    = Math::add($subtotal, $tax);

        return Math::sub($total, $paid);
    }

    private function get_client_email(object $invoice): string
    {
        return $this->clients->email_for_invoice($invoice);
    }
}
