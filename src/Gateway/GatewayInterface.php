<?php

declare(strict_types=1);

namespace PaySlate\Gateway;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
interface GatewayInterface
{
    public function id(): string;
    public function label(): string;
    public function is_configured(): bool;

    /** @return array<string, mixed> */
    public function begin_checkout(object $invoice, string $amount, \WP_REST_Request $request): array;
}
