<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Payment\Contract\OffSessionChargeProviderInterface;
use PaySlate\Service\InvoiceRepository;
use PaySlate\Service\InvoiceTotals;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and explicit branching are intentional.
final class RecurringChargeService
{
    private GatewayRegistry $gateways;
    private CheckoutAttemptRepository $attempts;
    private LedgerService $ledger;
    private PaymentMethodRepository $methods;
    private InvoiceTotals $totals;

    public function __construct(
        GatewayRegistry $gateways,
        CheckoutAttemptRepository $attempts,
        LedgerService $ledger,
        PaymentMethodRepository $methods,
        InvoiceTotals $totals
    ) {
        $this->gateways = $gateways;
        $this->attempts = $attempts;
        $this->ledger   = $ledger;
        $this->methods  = $methods;
        $this->totals   = $totals;
    }

    /**
     * Build the service from the shared payment kernel.
     *
     * Lite's container is scoped to its bootstrap closure, so extensions cannot
     * reach it. This factory gives them one supported construction path that
     * always uses the kernel's frozen gateway registry.
     */
    public static function create(): self
    {
        $invoices = new InvoiceRepository();
        return new self(
            PaymentKernel::instance()->gateways(),
            new CheckoutAttemptRepository(),
            new LedgerService(
                new TransactionRepository(),
                new AdjustmentRepository(),
                new EmailOutbox()
            ),
            new PaymentMethodRepository(),
            new InvoiceTotals($invoices)
        );
    }

    /**
     * Charge a stored instrument for an invoice's outstanding balance.
     *
     * Unattended charging is permitted only on the ledger engine, which is the
     * only path with exactly-once transaction semantics.
     */
    public function charge(object $invoice, PaymentMethod $method): RecurringChargeOutcome
    {
        if (!$method->is_active()) {
            return new RecurringChargeOutcome(false, 'method_inactive');
        }

        $invoice_id = property_exists($invoice, 'id') ? (int) $invoice->id : 0;
        if ($invoice_id < 1) {
            throw new \InvalidArgumentException('Invalid invoice for recurring charge.');
        }

        $provider = $this->gateways->get($method->gateway_id);
        if (!$provider instanceof OffSessionChargeProviderInterface) {
            throw new \DomainException('Gateway cannot charge a stored payment method.');
        }
        if (!$provider->capabilities()->supports_off_session()) {
            throw new \DomainException('Gateway does not support off-session charging.');
        }

        $amount = $this->balance_due($invoice, $invoice_id);
        if ($amount->minor_units() <= 0) {
            return new RecurringChargeOutcome(false, 'nothing_due');
        }

        $claim   = $this->attempts->claim($invoice_id, $method->gateway_id, $amount);
        $attempt = $claim['attempt'];
        if ($claim['owner'] !== true) {
            return new RecurringChargeOutcome(false, 'not_owner');
        }

        try {
            $request  = new CheckoutRequest($attempt->key, $amount);
            $result   = $provider->charge_off_session($request, $method, $invoice);
            $response = $result->response();
            $type_value        = $response['type'] ?? null;
            $provider_id_value = $response['provider_id'] ?? null;
            $type        = is_scalar($type_value) ? (string) $type_value : '';
            $provider_id = is_scalar($provider_id_value) ? (string) $provider_id_value : '';

            if ($type === 'completed') {
                if ($provider_id === '') {
                    throw new \DomainException('Completed charge is missing its provider reference.');
                }
                $outcome = $this->ledger->apply_payment(
                    $invoice_id,
                    $attempt,
                    $method->gateway_id,
                    $provider_id,
                    $amount
                );
                return new RecurringChargeOutcome(true, 'charged', $outcome->transaction_id);
            }

            if ($type === 'processing') {
                $this->attempts->transition($attempt, 'processing', $provider_id !== '' ? $provider_id : null);
                return new RecurringChargeOutcome(false, 'pending_webhook');
            }

            throw new \DomainException('Unsupported off-session checkout result.');
        } catch (OffSessionDeclined $declined) {
            $this->attempts->transition($attempt, 'failed', null, true);
            if ($declined->requires_action()) {
                $this->methods->deactivate($method->id);
            }
            return new RecurringChargeOutcome(false, 'declined', null, $declined->requires_action());
        } catch (\Throwable $throwable) {
            $this->attempts->transition($attempt, 'failed', null, true);
            throw $throwable;
        }
    }

    private function balance_due(object $invoice, int $invoice_id): Money
    {
        $currency = property_exists($invoice, 'currency') ? strtoupper((string) $invoice->currency) : 'USD';
        $due      = $this->totals->for_invoice($invoice_id)['due'];
        if (CurrencyCatalog::exponent($currency) === 0) {
            $due = strstr($due, '.', true) ?: $due;
        }
        return Money::from_decimal($currency, $due);
    }
}
