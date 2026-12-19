<?php

declare(strict_types=1);

namespace PaySlate\Payment\Contract;

defined('ABSPATH') || exit;
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
/**
 * A gateway whose browser library needs public configuration before it can collect a payment source.
 */
interface ClientConfigProviderInterface
{
    /**
     * @return array<string, string> Public values only; never a secret.
     */
    public function client_config(): array;
}
