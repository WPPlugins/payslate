<?php

declare(strict_types=1);

namespace PaySlate\Payment\Contract;

use PaySlate\Payment\CheckoutRequest;
use PaySlate\Payment\CheckoutResult;

defined('ABSPATH') || exit;
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
interface CheckoutProviderInterface
{
    public function prepare(CheckoutRequest $request, object $invoice): CheckoutResult;
}
