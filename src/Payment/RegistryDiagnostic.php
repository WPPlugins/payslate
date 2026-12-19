<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class RegistryDiagnostic
{
    public string $code;
    public string $gateway_id;

    public function __construct(string $code, string $gateway_id = '')
    {
        $this->code       = (string) preg_replace('/[^a-z0-9_-]/', '', strtolower($code));
        $this->gateway_id = (string) preg_replace('/[^a-z0-9_-]/', '', strtolower($gateway_id));
    }
}
