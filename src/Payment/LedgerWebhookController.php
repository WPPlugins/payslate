<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Payment\Contract\WebhookProviderInterface;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class LedgerWebhookController
{
    private WebhookInbox $inbox;
    private CheckoutAttemptRepository $attempts;
    private LedgerService $ledger;

    public function __construct(
        WebhookInbox $inbox,
        CheckoutAttemptRepository $attempts,
        LedgerService $ledger
    ) {
        $this->inbox    = $inbox;
        $this->attempts = $attempts;
        $this->ledger   = $ledger;
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
    }

    /**
     * The path a gateway was told to post to, before there was one route per
     * gateway. Sites configured on an earlier release still have these in
     * their Stripe and Square dashboards.
     *
     * @var array<string, string>
     */
    private const LEGACY_PATHS = [
        '/webhook'        => 'stripe',
        '/square-webhook' => 'square',
    ];

    public function routes(): void
    {
        register_rest_route('payslate/v1', '/webhooks/(?P<gateway>[a-z][a-z0-9_-]{1,63})', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handle'],
            'permission_callback' => '__return_true',
        ]);

        // These stay for good. A webhook URL lives in someone else's dashboard,
        // and there is no way to reach a site owner and ask them to change it,
        // so removing these would silently stop recording their payments.
        foreach (self::LEGACY_PATHS as $path => $gateway) {
            register_rest_route('payslate/v1', $path, [
                'methods'             => 'POST',
                'callback'            => function (\WP_REST_Request $request) use ($gateway): \WP_REST_Response {
                    $request->set_param('gateway', $gateway);
                    return $this->handle($request);
                },
                'permission_callback' => '__return_true',
            ]);
        }
    }

    /**
     * Every exit below is a real outcome for this gateway, so the count is
     * taken once here rather than at each return, where one would be missed.
     */
    public function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        $response = $this->process($request);

        $gateway_id = $request->get_param('gateway');
        if (is_string($gateway_id)) {
            $data = $response->get_data();
            $code = is_array($data) && isset($data['code']) && is_scalar($data['code'])
                ? (string) $data['code']
                : '';
            \PaySlate\Signls\Runtime::record_outcome(
                $gateway_id,
                'webhook',
                $response->get_status() === 200,
                self::failure_class($response->get_status(), $code)
            );
        }

        return $response;
    }

    /**
     * How the refusal is classified, in the shared vocabulary.
     *
     * A retry is counted as a server-side failure rather than a rejection:
     * the provider will come back, and treating it as a hard failure would
     * make a healthy site look broken.
     */
    private static function failure_class(int $status, string $code): string
    {
        if ($status === 200) {
            return 'unknown';
        }
        switch ($code) {
            case 'invalid_signature':
                return 'auth';
            case 'invalid_webhook':
                return 'validation';
            case 'provider_unavailable':
                return 'configuration';
        }
        return $status >= 500 ? 'http_5xx' : 'http_4xx';
    }

    private function process(\WP_REST_Request $request): \WP_REST_Response
    {
        $gateway_id = $request->get_param('gateway');
        $body = $request->get_body();
        if (!is_string($gateway_id) || strlen($body) > 1048576 || $body === '') {
            return new \WP_REST_Response(['code' => 'invalid_webhook'], 400);
        }
        $gateway = PaymentKernel::instance()->gateways()->get($gateway_id);
        if (!$gateway instanceof WebhookProviderInterface) {
            return new \WP_REST_Response(['code' => 'provider_unavailable'], 503);
        }
        $headers = [];
        foreach ($request->get_headers() as $key => $values) {
            if (is_array($values) && isset($values[0]) && is_string($values[0])) {
                $normalized = str_replace('_', '-', strtolower((string) $key));
                $headers[$normalized] = $values[0];
            }
        }
        try {
            $envelope = new WebhookEnvelope(
                $body,
                $headers,
                rest_url('payslate/v1/webhooks/' . $gateway_id)
            );
            if (!$gateway->verify($envelope)) {
                return new \WP_REST_Response(['code' => 'invalid_signature'], 400);
            }
            $outcome = $gateway->map($envelope);
            $claim = $this->inbox->receive_and_claim(
                $gateway_id,
                $outcome->event_id,
                $outcome->type,
                $body
            );
            if ($claim === null) {
                return new \WP_REST_Response(['received' => true], 200);
            }
            if ($outcome->type === 'ignore') {
                $this->inbox->complete($claim, 'ignored');
                return new \WP_REST_Response(['received' => true], 200);
            }
            if ($outcome->type === 'failure') {
                $attempt = $outcome->attempt_key !== null
                    ? $this->attempts->find_by_key($outcome->attempt_key)
                    : (
                        $outcome->transaction_id !== null
                            ? $this->attempts->find_by_provider($gateway_id, $outcome->transaction_id)
                            : null
                );
                if ($attempt !== null && !in_array($attempt->state, ['failed', 'cancelled', 'succeeded'], true)) {
                    if (!$this->attempts->transition($attempt, 'failed', $outcome->transaction_id, true)) {
                        $this->inbox->fail($claim, 'attempt_transition_conflict', true);
                        return new \WP_REST_Response(['code' => 'webhook_retry'], 503);
                    }
                }
                $this->inbox->complete($claim, 'processed');
                return new \WP_REST_Response(['received' => true], 200);
            }
            if (
                $outcome->type === 'payment'
                && $outcome->transaction_id !== null
                && $outcome->amount !== null
            ) {
                $attempt = $outcome->attempt_key !== null
                    ? $this->attempts->find_by_key($outcome->attempt_key)
                    : $this->attempts->find_by_provider($gateway_id, $outcome->transaction_id);
                if ($attempt === null) {
                    $this->inbox->fail($claim, 'payment_attempt_missing', true);
                    return new \WP_REST_Response(['code' => 'payment_pending'], 503);
                }
                $this->ledger->apply_payment(
                    $attempt->invoice_id,
                    $attempt,
                    $gateway_id,
                    $outcome->transaction_id,
                    $outcome->amount,
                    $claim
                );
                return new \WP_REST_Response(['received' => true], 200);
            }
            if (
                in_array($outcome->type, ['refund', 'dispute', 'reversal'], true)
                && $outcome->transaction_id !== null
                && $outcome->adjustment_id !== null
                && $outcome->amount !== null
            ) {
                $this->ledger->apply_adjustment(
                    $gateway_id,
                    $outcome->transaction_id,
                    $outcome->adjustment_id,
                    $outcome->type,
                    $outcome->amount,
                    $claim,
                    $outcome->amount_semantics
                );
                return new \WP_REST_Response(['received' => true], 200);
            }
            $this->inbox->fail($claim, 'outcome_not_supported', true);
            return new \WP_REST_Response(['code' => 'outcome_pending'], 503);
        } catch (\InvalidArgumentException $exception) {
            return new \WP_REST_Response(['code' => 'invalid_webhook'], 400);
        } catch (\Throwable $throwable) {
            return new \WP_REST_Response(['code' => 'webhook_retry'], 503);
        }
    }
}
