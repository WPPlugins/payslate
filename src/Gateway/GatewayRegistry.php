<?php

declare(strict_types=1);

namespace PaySlate\Gateway;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class GatewayRegistry
{
    /** @var array<string, GatewayInterface> */
    private array $gateways = [];

    public function register(GatewayInterface $gateway): void
    {
        $this->gateways[$gateway->id()] = $gateway;
    }

    public function get(string $id): ?GatewayInterface
    {
        return $this->gateways[$id] ?? null;
    }

    /** @return array<string, GatewayInterface> */
    public function all(): array
    {
        return $this->gateways;
    }
}
