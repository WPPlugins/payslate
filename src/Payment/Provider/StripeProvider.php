<?php

declare(strict_types=1);

namespace PaySlate\Payment\Provider;

use PaySlate\Payment\CheckoutRequest;
use PaySlate\Payment\CheckoutResult;
use PaySlate\Payment\Contract\CancelableProviderInterface;
use PaySlate\Payment\Contract\CheckoutProviderInterface;
use PaySlate\Payment\Contract\ConfigurableProviderInterface;
use PaySlate\Payment\Contract\GatewayDefinitionInterface;
use PaySlate\Payment\Contract\OffSessionChargeProviderInterface;
use PaySlate\Payment\Contract\VaultProviderInterface;
use PaySlate\Payment\Contract\WebhookProviderInterface;
use PaySlate\Payment\CredentialStore;
use PaySlate\Payment\GatewayCapabilities;
use PaySlate\Payment\GatewayStatus;
use PaySlate\Payment\Money;
use PaySlate\Payment\PaymentMethod;
use PaySlate\Payment\PaymentMethodRepository;
use PaySlate\Payment\SettingField;
use PaySlate\Payment\WebhookEnvelope;
use PaySlate\Payment\WebhookOutcome;
use PaySlate\Service\StripeCheckout;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and provider mapping are intentional.
final class StripeProvider implements GatewayDefinitionInterface, CheckoutProviderInterface, CancelableProviderInterface, WebhookProviderInterface, ConfigurableProviderInterface, VaultProviderInterface, OffSessionChargeProviderInterface
{
    private StripeCheckout $legacy;
    private CredentialStore $credentials;
    private PaymentMethodRepository $methods;

    public function __construct(
        StripeCheckout $legacy,
        CredentialStore $credentials,
        ?PaymentMethodRepository $methods = null
    ) {
        $this->legacy = $legacy;
        $this->credentials = $credentials;
        $this->methods = $methods ?? new PaymentMethodRepository();
    }

    public function id(): string
    {
        return 'stripe';
    }
    public function label(): string
    {
        return 'Stripe';
    }
    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY'], 50, 999999999, true, true, true, false, true, 'stripe-elements', true, true, true);
    }
    public function status(): GatewayStatus
    {
        $checkout = $this->credentials->read('stripe', 'publishable_key', false) !== ''
            && $this->credentials->read('stripe', 'secret_key', true) !== '';
        $webhook = $this->credentials->read('stripe', 'webhook_secret', true) !== '';
        return new GatewayStatus($checkout ? ($webhook ? 'ready' : 'checkout_ready') : 'unconfigured');
    }
    public function prepare(CheckoutRequest $request, object $invoice): CheckoutResult
    {
        $result = $this->legacy->create_payment_intent(
            $invoice,
            $request->amount->decimal(),
            $request->attempt_key
        );
        return CheckoutResult::prepared((string) $result['client_secret'], (string) $result['payment_intent']);
    }
    public function vault(int $client_id, string $source_token, string $mandate_text): PaymentMethod
    {
        $setup = $this->legacy->retrieve_setup_intent($source_token);
        if ($setup['status'] !== 'succeeded') {
            throw new \DomainException('Stripe setup was not completed.');
        }
        if ($setup['payment_method'] === '' || $setup['customer'] === '') {
            throw new \DomainException('Stripe setup did not return a reusable payment method.');
        }
        $card = $this->legacy->retrieve_payment_method($setup['payment_method']);
        return $this->methods->store(
            $client_id,
            $this->id(),
            $setup['customer'],
            $setup['payment_method'],
            $card['brand'],
            $card['last4'],
            $card['exp_month'],
            $card['exp_year'],
            $mandate_text
        );
    }

    public function charge_off_session(
        CheckoutRequest $request,
        PaymentMethod $method,
        object $invoice
    ): CheckoutResult {
        if ($method->provider_customer_ref === null || $method->provider_customer_ref === '') {
            throw new \DomainException('Stripe payment method is missing its customer reference.');
        }
        $result = $this->legacy->charge_off_session(
            $method->provider_customer_ref,
            $method->provider_method_ref,
            $request->amount->minor_units(),
            $request->amount->currency(),
            $request->attempt_key,
            property_exists($invoice, 'id') ? (int) $invoice->id : 0
        );
        return $result['status'] === 'succeeded'
            ? CheckoutResult::completed($result['payment_intent'])
            : CheckoutResult::processing($result['payment_intent']);
    }

    public function cancel(object $attempt): string
    {
        $provider_id = property_exists($attempt, 'provider_id') ? (string) $attempt->provider_id : '';
        if ($provider_id === '') {
            return 'already_terminal';
        }
        try {
            $this->legacy->cancel_payment_intent($provider_id);
            return 'confirmed';
        } catch (\RuntimeException $exception) {
            return 'retryable_failure';
        }
    }
    public function verify(WebhookEnvelope $envelope): bool
    {
        $header = $envelope->headers['stripe-signature'] ?? '';
        $secret = $this->credentials->read('stripe', 'webhook_secret', true);
        $parts = [];
        foreach (explode(',', $header) as $item) {
            $pair = explode('=', $item, 2);
            if (count($pair) === 2) {
                $parts[$pair[0]][] = $pair[1];
            }
        }
        $timestamp = $parts['t'][0] ?? '';
        if ($secret === '' || $timestamp === '' || abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $envelope->body, $secret);
        foreach ($parts['v1'] ?? [] as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }
        return false;
    }
    public function map(WebhookEnvelope $envelope): WebhookOutcome
    {
        $event = json_decode($envelope->body, true);
        if (!is_array($event)) {
            throw new \InvalidArgumentException('Invalid Stripe event.');
        }
        $data = $event['data'] ?? null;
        $object = is_array($data) ? ($data['object'] ?? null) : null;
        if (!is_array($object)) {
            throw new \InvalidArgumentException('Invalid Stripe event object.');
        }
        $type = $this->string_value($event, 'type');
        $event_id = $this->string_value($event, 'id');
        if ($type === 'payment_intent.succeeded') {
            $money = Money::from_minor(
                strtoupper($this->string_value($object, 'currency')),
                $this->int_value($object, 'amount_received', 'amount')
            );
            $metadata = $object['metadata'] ?? null;
            $attempt_key = is_array($metadata)
                ? $this->nullable_string_value($metadata, 'attempt_key')
                : null;
            return new WebhookOutcome(
                'payment',
                $event_id,
                $this->string_value($object, 'id'),
                null,
                $money,
                $attempt_key
            );
        }
        if ($type === 'payment_intent.payment_failed') {
            $metadata = $object['metadata'] ?? null;
            $attempt_key = is_array($metadata)
                ? $this->nullable_string_value($metadata, 'attempt_key')
                : null;
            return new WebhookOutcome(
                'failure',
                $event_id,
                $this->nullable_string_value($object, 'id'),
                null,
                null,
                $attempt_key
            );
        }
        if ($type === 'refund.created' || $type === 'refund.updated') {
            $money = Money::from_minor(
                strtoupper($this->string_value($object, 'currency')),
                $this->int_value($object, 'amount')
            );
            return new WebhookOutcome(
                'refund',
                $event_id,
                $this->string_value($object, 'payment_intent'),
                $this->string_value($object, 'id'),
                $money,
                null
            );
        }
        if ($type === 'charge.refunded') {
            $refunds = $object['refunds'] ?? null;
            $refund_rows = is_array($refunds) ? ($refunds['data'] ?? null) : null;
            $latest = is_array($refund_rows) ? end($refund_rows) : false;
            $refund = is_array($latest) ? $latest : $object;
            $amount_key = is_array($latest) ? 'amount' : 'amount_refunded';
            return new WebhookOutcome(
                'refund',
                $event_id,
                $this->string_value($object, 'payment_intent'),
                $this->string_value($refund, 'id'),
                Money::from_minor(
                    strtoupper($this->string_value($refund, 'currency')),
                    $this->int_value($refund, $amount_key)
                ),
                null
            );
        }
        // Everything else, including setup_intent.succeeded, is recorded as seen
        // with no ledger effect. Vaulting is confirmed synchronously by
        // retrieve_setup_intent(), so it needs no asynchronous reconciliation.
        return new WebhookOutcome('ignore', $event_id, null, null, null, null);
    }

    /** @param array<mixed> $values */
    private function string_value(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        return is_scalar($value) ? (string) $value : '';
    }

    /** @param array<mixed> $values */
    private function nullable_string_value(array $values, string $key): ?string
    {
        $value = $this->string_value($values, $key);
        return $value !== '' ? $value : null;
    }

    /** @param array<mixed> $values */
    private function int_value(array $values, string $key, ?string $fallback = null): int
    {
        $value = $values[$key] ?? ($fallback !== null ? ($values[$fallback] ?? null) : null);
        if (!is_int($value) && !is_string($value)) {
            throw new \InvalidArgumentException('Invalid Stripe amount.');
        }
        return (int) $value;
    }
    public function settings_fields(): array
    {
        return [
            new SettingField('publishable_key', 'Publishable key', '', 'text', true, false, 'key'),
            new SettingField('secret_key', 'Secret key', '', 'password', true, true, 'key'),
            new SettingField('webhook_secret', 'Webhook signing secret', '', 'password', true, true, 'key'),
        ];
    }
}
