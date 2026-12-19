<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Gateway\GatewayRegistry;
use PaySlate\Math;
use PaySlate\Payment\CheckoutAttemptRepository;
use PaySlate\Payment\EligibilityService;
use PaySlate\Payment\LedgerCheckoutController;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class CheckoutController
{
    public const MONEY_PATTERN = '^\d{1,10}(\.\d{1,2})?$';

    /** @var InvoiceRepository */
    private $repository;

    // The gateway registry is reached through the ledger checkout now, so
    // this controller only needs the invoices.
    public function __construct(InvoiceRepository $repository, GatewayRegistry $gateways)
    {
        unset($gateways);
        $this->repository = $repository;
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void
    {
        register_rest_route('payslate/v1', '/checkout', [
            'methods'             => 'POST',
            'callback'            => [$this, 'create_checkout'],
            'permission_callback' => '__return_true',
            'args'                => [
                'token'  => [
                    'type'              => 'string',
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'amount' => [
                    'type'              => 'string',
                    'pattern'           => self::MONEY_PATTERN,
                    'required'          => false,
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => static function ($value): bool {
                        return $value === null
                            || $value === ''
                            || (is_string($value) && preg_match('/' . self::MONEY_PATTERN . '/', $value) === 1);
                    },
                ],
                'source_id' => [
                    'type'              => 'string',
                    'required'          => false,
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        register_rest_route('payslate/v1', '/invoice-status', [
            'methods'             => 'GET',
            'callback'            => [$this, 'get_status'],
            'permission_callback' => '__return_true',
            'args'                => [
                'token' => [
                    'type'              => 'string',
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);
    }

    public function create_checkout(\WP_REST_Request $request): \WP_REST_Response
    {
        // Checkout is written through the ledger, which records the attempt
        // before the customer reaches the gateway.
        return (new LedgerCheckoutController(
            $this->repository,
            new CheckoutAttemptRepository(),
            new EligibilityService()
        ))->checkout($request);
    }

    public function get_status(\WP_REST_Request $request): \WP_REST_Response
    {
        $token = $request->get_param('token');

        $invoice = $this->repository->find_by_token($token);
        if ($invoice === null) {
            return new \WP_REST_Response(['message' => __('Invoice not found.', 'payslate')], 404);
        }

        return new \WP_REST_Response(['status' => $invoice->status]);
    }
}
