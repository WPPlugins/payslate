<?php

declare(strict_types=1);

namespace PaySlate\Payment\Contract;

use PaySlate\Payment\CheckoutRequest;
use PaySlate\Payment\CheckoutResult;
use PaySlate\Payment\PaymentMethod;

defined('ABSPATH') || exit;
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
interface OffSessionChargeProviderInterface
{
    /**
     * Charge a stored instrument while the payer is absent.
     *
     * Implementations MUST send the request idempotently keyed on
     * $request->attempt_key so a retried call cannot create a second charge.
     * Implementations MUST NOT trigger interactive authentication; when the
     * provider demands payer action, throw \PaySlate\Payment\OffSessionDeclined.
     */
    public function charge_off_session(
        CheckoutRequest $request,
        PaymentMethod $method,
        object $invoice
    ): CheckoutResult;
}
