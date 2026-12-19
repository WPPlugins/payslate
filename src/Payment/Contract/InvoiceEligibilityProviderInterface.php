<?php

declare(strict_types=1);

namespace PaySlate\Payment\Contract;

use PaySlate\Payment\Money;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
interface InvoiceEligibilityProviderInterface
{
    public function assert_invoice_eligible(object $invoice, Money $amount): void;
}
