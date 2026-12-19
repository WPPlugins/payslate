<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Gateway\GatewayInterface;
use PaySlate\Math;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class SquareCheckout implements GatewayInterface
{
    private const API_VERSION = '2024-12-18';

    /** @var InvoiceRepository */
    private $repository;

    /** @var PaymentRecorder */
    private $recorder;

    public function __construct(InvoiceRepository $repository, PaymentRecorder $recorder)
    {
        $this->repository = $repository;
        $this->recorder   = $recorder;
    }

    public function id(): string
    {
        return 'square';
    }

    public function label(): string
    {
        return __('Square', 'payslate');
    }

    public function is_configured(): bool
    {
        return $this->get_access_token() !== ''
            && $this->get_application_id() !== ''
            && $this->get_location_id() !== '';
    }

    public function begin_checkout(object $invoice, string $amount, \WP_REST_Request $request): array
    {
        $source_id_param = $request->get_param('source_id');

        if (empty($source_id_param)) {
            return [
                'gateway'        => 'square',
                'application_id' => $this->get_application_id(),
                'location_id'    => $this->get_location_id(),
            ];
        }

        if (!is_scalar($source_id_param)) {
            throw new \RuntimeException(esc_html__('Invalid Square payment source.', 'payslate'));
        }

        $source_id         = (string) $source_id_param;
        $invoice_id        = property_exists($invoice, 'id') ? (int) $invoice->id : 0;
        $invoice_currency  = property_exists($invoice, 'currency') ? $invoice->currency : null;
        $default_currency  = get_option('payslate_default_currency', 'USD');
        $currency          = is_string($invoice_currency)
            ? $invoice_currency
            : (is_scalar($default_currency) ? (string) $default_currency : 'USD');
        $result            = $this->create_payment($invoice, $amount, $source_id);
        $square_payment_id = $result['payment_id'];
        $square_status     = strtoupper($result['status']);

        if ($square_status !== 'COMPLETED') {
            $this->repository->log_activity(
                $invoice_id,
                'square_payment_pending',
                null,
                (string) wp_json_encode([
                    'square_payment_id' => $square_payment_id,
                    'square_status'     => $square_status,
                ])
            );

            return [
                'status'     => 'processing',
                'payment_id' => $square_payment_id,
            ];
        }

        $this->recorder->record($invoice_id, [
            'amount'            => $amount,
            'currency'          => strtoupper($currency),
            'method'            => 'square',
            'square_payment_id' => $square_payment_id,
            'unique_key'        => 'square_payment_id',
        ]);

        $invoice_now = $this->repository->find($invoice_id);
        $status      = $invoice_now !== null && property_exists($invoice_now, 'status')
            ? (string) $invoice_now->status
            : 'paid';
        return [
            'status'     => $status,
            'payment_id' => $square_payment_id,
        ];
    }

    /**
     * Create a payment on Square.
     *
     * @param object $invoice  Invoice row object.
     * @param string $amount   Decimal amount string (e.g. "150.00").
     * @param string $source_id Card nonce/token from Web Payments SDK.
     * @return array{payment_id: string, status: string}
     */
    public function create_payment(
        object $invoice,
        string $amount,
        string $source_id,
        ?string $idempotency_key = null
    ): array {
        if (Math::comp($amount, '0') <= 0) {
            throw new \RuntimeException(
                esc_html__('Cannot create a payment for $0 or less.', 'payslate')
            );
        }

        $access_token = $this->get_access_token();
        if (empty($access_token)) {
            throw new \RuntimeException(
                esc_html__('Square access token is not configured.', 'payslate')
            );
        }

        $location_id = get_option('payslate_square_location_id', '');
        if (empty($location_id)) {
            throw new \RuntimeException(
                esc_html__('Square location ID is not configured.', 'payslate')
            );
        }

        $currency     = strtoupper($invoice->currency ?? get_option('payslate_default_currency', 'USD'));
        $amount_cents = Math::to_cents($amount);

        if ($idempotency_key === null || $idempotency_key === '') {
            $idempotency_key = substr(
                hash('sha256', $invoice->id . ':' . $amount_cents . ':' . $source_id),
                0,
                45
            );
        }

        $params = [
            'idempotency_key' => $idempotency_key,
            'source_id'       => $source_id,
            'amount_money'    => [
                'amount'   => $amount_cents,
                'currency' => $currency,
            ],
            'location_id'  => $location_id,
            'reference_id' => (string) $invoice->id,
            'note'         => sprintf(
                /* translators: %s: invoice number */
                __('Invoice %s', 'payslate'),
                $invoice->invoice_number
            ),
        ];

        $params = apply_filters('payslate_square_payment_params', $params, $invoice);

        $response = $this->square_request('payments', $params);

        $payment = $response['payment'] ?? [];

        return [
            'payment_id' => $payment['id'] ?? '',
            'status'     => $payment['status'] ?? 'UNKNOWN',
        ];
    }

    /**
     * Create a Square customer for a PaySlate client.
     */
    public function create_customer(int $client_id, string $email = '', string $name = ''): string
    {
        $params = [
            'idempotency_key' => substr(hash('sha256', 'payslate-customer:' . $client_id), 0, 45),
            'reference_id'    => (string) $client_id,
        ];
        if ($email !== '') {
            $params['email_address'] = $email;
        }
        if ($name !== '') {
            $params['given_name'] = $name;
        }
        // Square requires at least one identifying field. A client with neither
        // a name nor an email is legitimate in PaySlate, so fall back to a
        // stable reference rather than failing the whole vault.
        if ($email === '' && $name === '') {
            $params['company_name'] = 'PaySlate client #' . $client_id;
        }
        $response = $this->square_request('customers', $params);
        $customer = isset($response['customer']) && is_array($response['customer']) ? $response['customer'] : [];
        $id       = isset($customer['id']) && is_scalar($customer['id']) ? (string) $customer['id'] : '';
        if ($id === '') {
            throw new \RuntimeException(esc_html__('Square did not return a customer.', 'payslate'));
        }
        return $id;
    }

    /**
     * Store a card on file for later merchant-initiated charges.
     *
     * @return array{card_id: string, brand: string, last4: string, exp_month: ?int, exp_year: ?int}
     */
    public function create_card(string $customer_ref, string $source_token, string $idempotency_key): array
    {
        if ($customer_ref === '' || $source_token === '') {
            throw new \RuntimeException(esc_html__('Square card storage requires a customer and a source.', 'payslate'));
        }
        $response = $this->square_request('cards', [
            'idempotency_key' => substr($idempotency_key, 0, 45),
            'source_id'       => $source_token,
            'card'            => ['customer_id' => $customer_ref],
        ]);
        $card = isset($response['card']) && is_array($response['card']) ? $response['card'] : [];
        $id   = isset($card['id']) && is_scalar($card['id']) ? (string) $card['id'] : '';
        if ($id === '') {
            throw new \RuntimeException(esc_html__('Square did not return a stored card.', 'payslate'));
        }
        return [
            'card_id'   => $id,
            'brand'     => isset($card['card_brand']) && is_scalar($card['card_brand']) ? (string) $card['card_brand'] : '',
            'last4'     => isset($card['last_4']) && is_scalar($card['last_4']) ? (string) $card['last_4'] : '',
            'exp_month' => isset($card['exp_month']) && is_numeric($card['exp_month']) ? (int) $card['exp_month'] : null,
            'exp_year'  => isset($card['exp_year']) && is_numeric($card['exp_year']) ? (int) $card['exp_year'] : null,
        ];
    }

    /**
     * Charge a stored card while the payer is absent.
     *
     * Square requires the owning customer_id alongside a stored card_id, so a
     * missing customer reference is a hard error rather than an optional field.
     *
     * @return array{payment_id: string, status: string}
     */
    public function charge_card_on_file(
        string $customer_ref,
        string $card_ref,
        int $amount_minor,
        string $currency,
        string $attempt_key,
        int $invoice_id
    ): array {
        if ($customer_ref === '' || $card_ref === '') {
            throw new \RuntimeException(esc_html__('Square card-on-file payments require a customer and a stored card.', 'payslate'));
        }
        if ($amount_minor <= 0) {
            throw new \RuntimeException(esc_html__('Cannot create a payment for $0 or less.', 'payslate'));
        }
        $location_id = get_option('payslate_square_location_id', '');
        if (empty($location_id)) {
            throw new \RuntimeException(esc_html__('Square location ID is not configured.', 'payslate'));
        }
        $result = $this->square_request_result('payments', [
            'idempotency_key' => substr($attempt_key, 0, 45),
            'source_id'       => $card_ref,
            'customer_id'     => $customer_ref,
            'amount_money'    => [
                'amount'   => $amount_minor,
                'currency' => strtoupper($currency),
            ],
            'location_id'  => $location_id,
            'reference_id' => (string) $invoice_id,
        ]);

        if ($result['code'] >= 400) {
            $errors = isset($result['body']['errors']) && is_array($result['body']['errors'])
                ? $result['body']['errors']
                : [];
            $first  = isset($errors[0]) && is_array($errors[0]) ? $errors[0] : [];
            $code   = isset($first['code']) && is_scalar($first['code']) ? (string) $first['code'] : '';
            $detail = isset($first['detail']) && is_scalar($first['detail'])
                ? (string) $first['detail']
                : 'Square declined the payment.';
            $declines = ['CARD_DECLINED', 'GENERIC_DECLINE', 'INSUFFICIENT_FUNDS', 'CVV_FAILURE', 'CARD_EXPIRED'];
            if (in_array($code, $declines, true)) {
                throw new \PaySlate\Payment\OffSessionDeclined(esc_html($detail), false);
            }
            throw new \RuntimeException(sprintf(
                /* translators: %s: error message */
                esc_html__('Square API error: %s', 'payslate'),
                esc_html($detail)
            ));
        }

        $payment = isset($result['body']['payment']) && is_array($result['body']['payment'])
            ? $result['body']['payment']
            : [];
        return [
            'payment_id' => isset($payment['id']) && is_scalar($payment['id']) ? (string) $payment['id'] : '',
            'status'     => isset($payment['status']) && is_scalar($payment['status']) ? (string) $payment['status'] : 'UNKNOWN',
        ];
    }

    /**
     * Perform a Square request without throwing on a 4xx, so the caller can read
     * the decline code. Transport failures still throw.
     *
     * @param array<string, mixed> $params
     * @return array{code: int, body: array<mixed>}
     */
    private function square_request_result(string $endpoint, array $params): array
    {
        $response = wp_remote_post($this->get_api_base_url() . '/' . $endpoint, [
            'headers' => [
                'Authorization'  => 'Bearer ' . $this->get_access_token(),
                'Content-Type'   => 'application/json',
                'Square-Version' => self::API_VERSION,
            ],
            'body'    => wp_json_encode($params),
            'timeout' => 30,
        ]);
        if (is_wp_error($response)) {
            throw new \RuntimeException(sprintf(
                /* translators: %s: error message */
                esc_html__('Square API error: %s', 'payslate'),
                esc_html($response->get_error_message())
            ));
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return [
            'code' => (int) wp_remote_retrieve_response_code($response),
            'body' => is_array($body) ? $body : [],
        ];
    }

    /**
     * Make a request to the Square API.
     */
    private function square_request(string $endpoint, array $params): array
    {
        $access_token = $this->get_access_token();
        $base_url     = $this->get_api_base_url();

        $response = wp_remote_post($base_url . '/' . $endpoint, [
            'headers' => [
                'Authorization'  => 'Bearer ' . $access_token,
                'Content-Type'   => 'application/json',
                'Square-Version' => self::API_VERSION,
            ],
            'body'    => wp_json_encode($params),
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            throw new \RuntimeException(
                sprintf(
                    /* translators: %s: error message */
                    esc_html__('Square API error: %s', 'payslate'),
                    esc_html($response->get_error_message())
                )
            );
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $code = wp_remote_retrieve_response_code($response);

        if ($code >= 400) {
            $errors  = $body['errors'] ?? [];
            $message = !empty($errors) ? $errors[0]['detail'] : esc_html__('Unknown Square error', 'payslate');
            throw new \RuntimeException(
                sprintf(
                    /* translators: %s: error message */
                    esc_html__('Square API error: %s', 'payslate'),
                    esc_html($message)
                )
            );
        }

        return $body;
    }

    /**
     * Decrypt and return the Square access token.
     */
    private function get_access_token(): string
    {
        return KeyVault::read_option('payslate_square_access_token');
    }

    /**
     * Get the application ID (public, not encrypted).
     */
    public function get_application_id(): string
    {
        return get_option('payslate_square_app_id', '');
    }

    /**
     * Get the location ID (public, not encrypted).
     */
    public function get_location_id(): string
    {
        return get_option('payslate_square_location_id', '');
    }

    /**
     * Get the Square API base URL based on explicit mode setting.
     */
    private function get_api_base_url(): string
    {
        $mode = get_option('payslate_square_mode', 'sandbox');

        return $mode === 'production'
            ? 'https://connect.squareup.com/v2'
            : 'https://connect.squareupsandbox.com/v2';
    }

    /**
     * Get the Web Payments SDK URL based on explicit mode setting.
     */
    public function get_sdk_url(): string
    {
        $mode = get_option('payslate_square_mode', 'sandbox');

        return $mode === 'production'
            ? 'https://web.squarecdn.com/v1/square.js'
            : 'https://sandbox.web.squarecdn.com/v1/square.js';
    }
}
