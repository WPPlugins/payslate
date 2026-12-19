<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class GatewayCapabilities
{
    /** @var string[] */
    private array $currencies;
    private int $minimum_minor;
    private int $maximum_minor;
    private bool $partial;
    private bool $custom;
    private bool $refunds;
    private bool $merchant_of_record;
    private bool $webhook_required;
    private string $adapter_id;
    private bool $vault;
    private bool $off_session;
    private bool $trials;

    /** @param string[] $currencies */
    public function __construct(
        array $currencies,
        int $minimum_minor,
        int $maximum_minor,
        bool $partial,
        bool $custom,
        bool $refunds,
        bool $merchant_of_record,
        bool $webhook_required,
        string $adapter_id,
        bool $vault = false,
        bool $off_session = false,
        bool $trials = false
    ) {
        if ($currencies === [] || $minimum_minor < 1 || $maximum_minor < $minimum_minor) {
            throw new \InvalidArgumentException('Invalid gateway capabilities.');
        }
        foreach ($currencies as $currency) {
            if (!CurrencyCatalog::supports($currency)) {
                throw new \InvalidArgumentException('Unsupported gateway currency.');
            }
        }
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/', $adapter_id) !== 1) {
            throw new \InvalidArgumentException('Invalid adapter ID.');
        }
        if ($off_session && !$vault) {
            throw new \InvalidArgumentException('Off-session charging requires vault support.');
        }
        $this->currencies         = array_values(array_unique(array_map('strtoupper', $currencies)));
        $this->minimum_minor      = $minimum_minor;
        $this->maximum_minor      = $maximum_minor;
        $this->partial            = $partial;
        $this->custom             = $custom;
        $this->refunds            = $refunds;
        $this->merchant_of_record = $merchant_of_record;
        $this->webhook_required   = $webhook_required;
        $this->adapter_id         = $adapter_id;
        $this->vault              = $vault;
        $this->off_session        = $off_session;
        $this->trials             = $trials;
    }

    /** @return string[] */
    public function currencies(): array
    {
        return $this->currencies;
    }
    public function minimum_minor(): int
    {
        return $this->minimum_minor;
    }
    public function maximum_minor(): int
    {
        return $this->maximum_minor;
    }
    public function supports_partial(): bool
    {
        return $this->partial;
    }
    public function supports_custom(): bool
    {
        return $this->custom;
    }
    public function supports_refunds(): bool
    {
        return $this->refunds;
    }
    public function merchant_of_record(): bool
    {
        return $this->merchant_of_record;
    }
    public function webhook_required(): bool
    {
        return $this->webhook_required;
    }
    public function adapter_id(): string
    {
        return $this->adapter_id;
    }
    public function supports_vault(): bool
    {
        return $this->vault;
    }
    public function supports_off_session(): bool
    {
        return $this->off_session;
    }
    public function supports_trials(): bool
    {
        return $this->trials;
    }

    /** @return array<string, mixed> */
    public function response(): array
    {
        return [
            'currencies'         => $this->currencies,
            'minimum_minor'      => $this->minimum_minor,
            'maximum_minor'      => $this->maximum_minor,
            'supports_partial'   => $this->partial,
            'supports_custom'    => $this->custom,
            'supports_refunds'   => $this->refunds,
            'merchant_of_record' => $this->merchant_of_record,
            'webhook_required'   => $this->webhook_required,
            'adapter_id'         => $this->adapter_id,
            'supports_vault'       => $this->vault,
            'supports_off_session' => $this->off_session,
            'supports_trials'      => $this->trials,
        ];
    }
}
