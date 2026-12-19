<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Payment\Contract\ConfigurableProviderInterface;
use PaySlate\Payment\Contract\GatewayDefinitionInterface;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class GatewayRegistry
{
    private const RESERVED_IDS = ['legacy', 'ledger', 'manual', 'none'];
    /** @var array<string, GatewayDefinitionInterface> */
    private array $gateways = [];
    /** @var RegistryDiagnostic[] */
    private array $diagnostics = [];
    private bool $frozen = false;

    public function register(GatewayDefinitionInterface $gateway): void
    {
        $id = $gateway->id();
        if ($this->frozen) {
            $this->reject('late_registration', $id);
        }
        if (preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $id) !== 1 || in_array($id, self::RESERVED_IDS, true)) {
            $this->reject('invalid_gateway_id', $id);
        }
        if (isset($this->gateways[$id])) {
            $this->reject('duplicate_gateway', $id);
        }
        $gateway->capabilities();
        $gateway->status();
        if ($gateway instanceof ConfigurableProviderInterface) {
            $keys = [];
            foreach ($gateway->settings_fields() as $field) {
                // @phpstan-ignore instanceof.alwaysTrue (runtime validation protects third-party providers)
                if (!$field instanceof SettingField || isset($keys[$field->key])) {
                    $this->reject('invalid_settings_manifest', $id);
                }
                $keys[$field->key] = true;
            }
        }
        $this->gateways[$id] = $gateway;
    }

    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function frozen(): bool
    {
        return $this->frozen;
    }

    public function get(string $id): ?GatewayDefinitionInterface
    {
        return $this->gateways[$id] ?? null;
    }

    /** @return array<string, GatewayDefinitionInterface> */
    public function all(): array
    {
        return $this->gateways;
    }

    /** @return RegistryDiagnostic[] */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    private function reject(string $code, string $id): void
    {
        $this->diagnostics[] = new RegistryDiagnostic($code, $id);
        // Internal allowlisted diagnostic code; never rendered directly.
        throw new \DomainException($code); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }
}
