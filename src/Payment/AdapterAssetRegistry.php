<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class AdapterAssetRegistry
{
    /** @var array<string, AdapterAsset> */
    private array $assets = [];
    private bool $frozen = false;

    public function register(AdapterAsset $asset): void
    {
        if ($this->frozen || isset($this->assets[$asset->gateway_id])) {
            throw new \DomainException('adapter_registration_rejected');
        }
        $this->assets[$asset->gateway_id] = $asset;
    }

    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function get(string $gateway_id): ?AdapterAsset
    {
        return $this->assets[$gateway_id] ?? null;
    }
}
