<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Math;
use PaySlate\Payment\Contract\CheckoutProviderInterface;
use PaySlate\Payment\Contract\ClientConfigProviderInterface;
use PaySlate\Payment\Contract\TokenizedProviderInterface;
use PaySlate\Service\InvoiceRepository;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class LedgerCheckoutController
{
    private InvoiceRepository $invoices;
    private CheckoutAttemptRepository $attempts;
    private EligibilityService $eligibility;

    public function __construct(
        InvoiceRepository $invoices,
        CheckoutAttemptRepository $attempts,
        EligibilityService $eligibility
    ) {
        $this->invoices    = $invoices;
        $this->attempts    = $attempts;
        $this->eligibility = $eligibility;
    }

    public function checkout(\WP_REST_Request $request): \WP_REST_Response
    {
        $attempt = null;
        $token = $request->get_param('token');
        if (!is_string($token) || strlen($token) > 128) {
            return $this->error('invalid_request', 400);
        }
        $invoice = $this->invoices->find_by_token($token);
        if ($invoice === null) {
            return $this->error('not_found', 404);
        }
        $invoice_id = property_exists($invoice, 'id') ? (int) $invoice->id : 0;
        if ($invoice_id <= 0) {
            return $this->error('not_found', 404);
        }
        $currency = property_exists($invoice, 'currency') ? (string) $invoice->currency : 'USD';
        $due = Math::sub(
            Math::add($this->invoices->subtotal($invoice_id), $this->invoices->tax_total($invoice_id)),
            $this->invoices->amount_paid($invoice_id)
        );
        $amount_param = $request->get_param('amount');
        $amount_decimal = is_string($amount_param) && $amount_param !== '' ? $amount_param : $due;
        try {
            $amount = Money::from_decimal($currency, $amount_decimal);
        } catch (\InvalidArgumentException $exception) {
            return $this->error('invalid_amount', 400);
        }
        if ($amount->minor_units() <= 0 || Math::comp($amount_decimal, $due) > 0) {
            return $this->error('invalid_amount', 400);
        }
        $is_partial = Math::comp($amount_decimal, $due) < 0;
        $amount_kind_param = $request->get_param('amount_kind');
        if ($amount_kind_param === null || $amount_kind_param === '') {
            $amount_kind = $is_partial ? 'custom' : 'full';
        } elseif (is_string($amount_kind_param) && in_array($amount_kind_param, ['full', 'preset', 'custom'], true)) {
            $amount_kind = $amount_kind_param;
        } else {
            return $this->error('invalid_amount_kind', 400);
        }
        if (($amount_kind === 'full') !== !$is_partial) {
            return $this->error('invalid_amount_kind', 400);
        }
        $gateway_option = get_option('payslate_payment_gateway', 'stripe');
        $gateway_id = property_exists($invoice, 'gateway_id') && is_string($invoice->gateway_id)
            ? $invoice->gateway_id
            : (is_scalar($gateway_option) ? (string) $gateway_option : 'stripe');
        $kernel = PaymentKernel::instance();
        try {
            $this->eligibility->assert_eligible(
                $invoice,
                $kernel->gateways(),
                $gateway_id,
                $amount,
                $is_partial,
                $amount_kind === 'custom'
            );
            $source = $request->get_param('source_id');
            $source_token = is_string($source) && $source !== '' && strlen($source) <= 512 ? $source : null;
            $gateway = $kernel->gateways()->get($gateway_id);
            $tokenized = $gateway instanceof TokenizedProviderInterface;
            if ($tokenized && $source_token === null && $gateway instanceof ClientConfigProviderInterface) {
                $config = $gateway->client_config();
                if (in_array('', $config, true)) {
                    \PaySlate\Signls\Runtime::record_outcome($gateway_id, 'checkout', false, 'configuration');
                    return $this->error('payments_unavailable', 503);
                }
                return new \WP_REST_Response(array_merge(['type' => 'tokenize'], $config), 200);
            }
            $claim = $this->attempts->claim($invoice_id, $gateway_id, $amount, $tokenized && $source_token !== null);
            $attempt = $claim['attempt'];
            if (!$claim['owner']) {
                return new \WP_REST_Response([
                    'attempt_key' => $attempt->key,
                    'status'      => $attempt->state,
                ], 202);
            }
            $checkout_request = new CheckoutRequest($attempt->key, $amount, $source_token);
            if (!$gateway instanceof CheckoutProviderInterface) {
                \PaySlate\Signls\Runtime::record_outcome($gateway_id, 'checkout', false, 'configuration');
                return $this->error('payments_unavailable', 503);
            }
            $result = $gateway instanceof TokenizedProviderInterface && $source_token !== null
                ? $gateway->confirm($checkout_request, $invoice)
                : $gateway->prepare($checkout_request, $invoice);
            $response = $result->response();
            $result_type = isset($response['type']) && is_string($response['type'])
                ? $response['type']
                : 'failed';
            $state = $result_type === 'completed' ? 'processing' : $result_type;
            $provider_id = isset($response['provider_id']) && is_string($response['provider_id'])
                ? $response['provider_id']
                : null;
            $terminal = false;
            $this->attempts->transition($attempt, $state, $provider_id, $terminal);
            $response['attempt_key'] = $attempt->key;
            // The gateway accepted the attempt. Whether the customer goes on to
            // pay is a webhook outcome, not a checkout one.
            \PaySlate\Signls\Runtime::record_outcome(
                $gateway_id,
                'checkout',
                $result_type !== 'failed',
                'remote_rejected'
            );
            return new \WP_REST_Response($response, 200);
        } catch (\DomainException $exception) {
            \PaySlate\Signls\Runtime::record_outcome($gateway_id, 'checkout', false, 'validation');
            return $this->error($exception->getMessage(), 409);
        } catch (\RuntimeException $exception) {
            if ($attempt instanceof CheckoutAttempt) {
                $this->attempts->transition($attempt, 'failed', null, true);
            }
            \PaySlate\Signls\Runtime::record_outcome($gateway_id, 'checkout', false, 'transport_connect');
            return $this->error('payments_unavailable', 503);
        }
    }

    private function error(string $code, int $status): \WP_REST_Response
    {
        return new \WP_REST_Response(['code' => $code], $status);
    }
}
