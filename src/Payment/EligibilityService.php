<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Payment\Contract\CheckoutProviderInterface;
use PaySlate\Payment\Contract\InvoiceEligibilityProviderInterface;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class EligibilityService
{
    public function assert_eligible(
        object $invoice,
        GatewayRegistry $gateways,
        string $gateway_id,
        Money $amount,
        bool $is_partial = false,
        bool $is_custom = false
    ): void {
        $status = property_exists($invoice, 'status') ? (string) $invoice->status : '';
        if (!in_array($status, ['sent', 'viewed', 'partial'], true)) {
            throw new \DomainException('invoice_state');
        }
        $pinned = property_exists($invoice, 'gateway_id') && $invoice->gateway_id !== null
            ? (string) $invoice->gateway_id
            : '';
        if ($pinned !== '' && $pinned !== $gateway_id) {
            throw new \DomainException('gateway_pinned');
        }
        $gateway = $gateways->get($gateway_id);
        if (!$gateway instanceof CheckoutProviderInterface || !$gateway->status()->checkout_ready()) {
            throw new \DomainException('gateway_unavailable');
        }
        $capabilities = $gateway->capabilities();
        if (
            !in_array($amount->currency(), $capabilities->currencies(), true)
            || $amount->minor_units() < $capabilities->minimum_minor()
            || $amount->minor_units() > $capabilities->maximum_minor()
        ) {
            throw new \DomainException('amount_unsupported');
        }
        if ($is_partial && !$capabilities->supports_partial()) {
            throw new \DomainException('partial_amount_unsupported');
        }
        if ($is_custom && !$capabilities->supports_custom()) {
            throw new \DomainException('custom_amount_unsupported');
        }
        if ($gateway instanceof InvoiceEligibilityProviderInterface) {
            $gateway->assert_invoice_eligible($invoice, $amount);
        }
    }
}
