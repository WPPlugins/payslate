<?php

declare(strict_types=1);

namespace PaySlate\Payment\Provider;

use PaySlate\Payment\CheckoutRequest;
use PaySlate\Payment\CheckoutResult;
use PaySlate\Payment\Contract\CheckoutProviderInterface;
use PaySlate\Payment\Contract\ConfigurableProviderInterface;
use PaySlate\Payment\Contract\GatewayDefinitionInterface;
use PaySlate\Payment\Contract\OffSessionChargeProviderInterface;
use PaySlate\Payment\Contract\ClientConfigProviderInterface;
use PaySlate\Payment\Contract\TokenizedProviderInterface;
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
use PaySlate\Service\SquareCheckout;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and provider mapping are intentional.
final class SquareProvider implements GatewayDefinitionInterface, CheckoutProviderInterface, TokenizedProviderInterface, WebhookProviderInterface, ConfigurableProviderInterface, VaultProviderInterface, OffSessionChargeProviderInterface, ClientConfigProviderInterface
{
    private SquareCheckout $legacy;
    private CredentialStore $credentials;
    private PaymentMethodRepository $methods;

    public function __construct(
        SquareCheckout $legacy,
        CredentialStore $credentials,
        ?PaymentMethodRepository $methods = null
    ) {
        $this->legacy = $legacy;
        $this->credentials = $credentials;
        $this->methods = $methods ?? new PaymentMethodRepository();
    }

    public function id(): string
    {
        return 'square';
    }
    public function label(): string
    {
        return 'Square';
    }
    public function capabilities(): GatewayCapabilities
    {
        // Trials are false: a trial with no initial charge needs an authorization
        // the card-on-file storage flow does not perform.
        return new GatewayCapabilities(['USD', 'CAD', 'GBP', 'AUD', 'JPY'], 100, 999999999, true, true, true, false, true, 'square-tokenized', true, true, false);
    }
    public function status(): GatewayStatus
    {
        $checkout = $this->credentials->read('square', 'application_id', false) !== ''
            && $this->credentials->read('square', 'location_id', false) !== ''
            && $this->credentials->read('square', 'access_token', true) !== '';
        $webhook = $this->credentials->read('square', 'webhook_secret', true) !== '';
        return new GatewayStatus($checkout ? ($webhook ? 'ready' : 'checkout_ready') : 'unconfigured');
    }
    /**
     * @return array<string, string>
     */
    public function client_config(): array
    {
        return [
            'application_id' => $this->credentials->read('square', 'application_id', false),
            'location_id'    => $this->credentials->read('square', 'location_id', false),
        ];
    }
    public function prepare(CheckoutRequest $request, object $invoice): CheckoutResult
    {
        return CheckoutResult::prepared('square-tokenization-required');
    }
    public function confirm(CheckoutRequest $request, object $invoice): CheckoutResult
    {
        if ($request->source_token === null || $request->source_token === '') {
            throw new \InvalidArgumentException('Missing payment source.');
        }
        $result = $this->legacy->create_payment(
            $invoice,
            $request->amount->decimal(),
            $request->source_token,
            $request->attempt_key
        );
        return strtoupper((string) $result['status']) === 'COMPLETED'
            ? CheckoutResult::completed((string) $result['payment_id'])
            : CheckoutResult::processing((string) $result['payment_id']);
    }

    public function vault(int $client_id, string $source_token, string $mandate_text): PaymentMethod
    {
        if ($source_token === '') {
            throw new \DomainException('Square card storage requires a source token.');
        }
        $existing = $this->methods->find_active_for_client($client_id, $this->id());
        if ($existing !== null && $existing->provider_customer_ref !== null && $existing->provider_customer_ref !== '') {
            $customer = $existing->provider_customer_ref;
        } else {
            $client   = (new \PaySlate\Service\ClientRepository())->find($client_id);
            $email    = is_object($client) && isset($client->email) ? (string) $client->email : '';
            $name     = is_object($client) && isset($client->name) ? (string) $client->name : '';
            $customer = $this->legacy->create_customer($client_id, $email, $name);
        }

        $card = $this->legacy->create_card(
            $customer,
            $source_token,
            hash('sha256', 'vault|' . $client_id . '|' . $source_token)
        );

        return $this->methods->store(
            $client_id,
            $this->id(),
            $customer,
            $card['card_id'],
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
            throw new \DomainException('Square payment method is missing its customer reference.');
        }
        $result = $this->legacy->charge_card_on_file(
            $method->provider_customer_ref,
            $method->provider_method_ref,
            $request->amount->minor_units(),
            $request->amount->currency(),
            $request->attempt_key,
            property_exists($invoice, 'id') ? (int) $invoice->id : 0
        );
        return strtoupper($result['status']) === 'COMPLETED'
            ? CheckoutResult::completed($result['payment_id'])
            : CheckoutResult::processing($result['payment_id']);
    }

    public function verify(WebhookEnvelope $envelope): bool
    {
        $signature = $envelope->headers['x-square-hmacsha256-signature'] ?? '';
        $secret = $this->credentials->read('square', 'webhook_secret', true);
        if ($signature === '' || $secret === '') {
            return false;
        }
        $expected = base64_encode(
            hash_hmac('sha256', $envelope->notification_url . $envelope->body, $secret, true)
        );
        return hash_equals($expected, $signature);
    }

    public function map(WebhookEnvelope $envelope): WebhookOutcome
    {
        $event = json_decode($envelope->body, true);
        if (!is_array($event)) {
            throw new \InvalidArgumentException('Invalid Square event.');
        }
        $event_id = $this->string_value($event, 'event_id');
        $type = $this->string_value($event, 'type');
        $data = $event['data'] ?? null;
        $object = is_array($data) ? ($data['object'] ?? null) : null;
        if (!is_array($object)) {
            return new WebhookOutcome('ignore', $event_id, null, null, null, null);
        }
        if ($type === 'payment.updated') {
            $payment = isset($object['payment']) && is_array($object['payment'])
                ? $object['payment']
                : $object;
            $status = $this->string_value($payment, 'status');
            if (in_array($status, ['FAILED', 'CANCELED'], true)) {
                return new WebhookOutcome(
                    'failure',
                    $event_id,
                    $this->nullable_string_value($payment, 'id'),
                    null,
                    null,
                    null
                );
            }
            if ($status !== 'COMPLETED') {
                return new WebhookOutcome('ignore', $event_id, null, null, null, null);
            }
            $amount = $payment['amount_money'] ?? null;
            if (!is_array($amount)) {
                throw new \InvalidArgumentException('Invalid Square payment amount.');
            }
            return new WebhookOutcome(
                'payment',
                $event_id,
                $this->string_value($payment, 'id'),
                null,
                Money::from_minor(
                    strtoupper($this->string_value($amount, 'currency')),
                    $this->int_value($amount, 'amount')
                ),
                null
            );
        }
        if ($type === 'refund.created' || $type === 'refund.updated') {
            $refund = isset($object['refund']) && is_array($object['refund'])
                ? $object['refund']
                : $object;
            $amount = $refund['amount_money'] ?? null;
            if (!is_array($amount)) {
                throw new \InvalidArgumentException('Invalid Square refund amount.');
            }
            return new WebhookOutcome(
                'refund',
                $event_id,
                $this->string_value($refund, 'payment_id'),
                $this->string_value($refund, 'id'),
                Money::from_minor(
                    strtoupper($this->string_value($amount, 'currency')),
                    $this->int_value($amount, 'amount')
                ),
                null
            );
        }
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
    private function int_value(array $values, string $key): int
    {
        $value = $values[$key] ?? null;
        if (!is_int($value) && !is_string($value)) {
            throw new \InvalidArgumentException('Invalid Square amount.');
        }
        return (int) $value;
    }
    public function settings_fields(): array
    {
        return [
            new SettingField('mode', 'Mode', '', 'select', true, false, 'key', ['sandbox' => 'Sandbox', 'production' => 'Production']),
            new SettingField('application_id', 'Application ID', '', 'text', true, false, 'key'),
            new SettingField('location_id', 'Location ID', '', 'text', true, false, 'key'),
            new SettingField('access_token', 'Access token', '', 'password', true, true, 'key'),
            new SettingField('webhook_secret', 'Webhook signature key', '', 'password', true, true, 'key'),
        ];
    }
}
