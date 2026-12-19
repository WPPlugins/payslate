<?php

declare(strict_types=1);

namespace PaySlate\Signls;

use PaySlate\Payment\PaymentKernel;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard.

defined('ABSPATH') || exit;

/**
 * Supplies PaySlate's closed schema-1 product snapshot.
 *
 * The unit of measurement is a payment gateway configuration, never an
 * invoice, client, amount or currency. PaySlate holds commerce records, and
 * the schema-1 contract forbids exporting them, so this adapter is built so
 * that no code path can reach one: it reads gateway readiness and boolean
 * settings, and nothing else.
 *
 * @phpstan-type CounterGroup array{
 *     counters: array<string, int>,
 *     last_success_at: int,
 *     last_failure_at: int
 * }
 */
final class Adapter implements \Signls\Sdk\V1\ProductAdapterInterface
{
    /** Gateways this product may report, matching the server registry exactly. */
    private const INTEGRATIONS = ['stripe', 'square', 'paypal', 'paddle', 'checkout-com', 'lemon-squeezy'];

    private const OPERATIONS = ['checkout', 'webhook', 'refund', 'renewal'];

    private const FAILURE_CLASSES = [
        'transport_dns',
        'transport_tls',
        'transport_connect',
        'transport_timeout',
        'http_4xx',
        'http_429',
        'http_5xx',
        'auth',
        'configuration',
        'validation',
        'remote_rejected',
        'unknown',
    ];

    public function product_slug(): string
    {
        return Runtime::PRODUCT;
    }

    public function product_version(): string
    {
        return defined('PAYSLATE_VERSION') ? (string) PAYSLATE_VERSION : 'unknown';
    }

    public function signal_sharing_enabled(): bool
    {
        return Runtime::consent_status() === 'enabled';
    }

    public function install_id(): string
    {
        return Runtime::install_id();
    }

    /**
     * The closed product contract.
     *
     * @return array<string, mixed>
     */
    public function contract(): array
    {
        return [
            'snapshot_schema_version'   => 1,
            'snapshot_payload_revision' => 1,
            'integrations'              => self::INTEGRATIONS,
            'features'                  => [
                'ledger_engine',
                'recurring_billing',
                'late_fees',
                'accounting_exports',
                'payment_receipts',
                'overdue_reminders',
            ],
            'operations'                => self::OPERATIONS,
            'companions'                => ['payslate-pro'],
        ];
    }

    /**
     * Build the current aggregate snapshot.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        if (!$this->signal_sharing_enabled()) {
            return [];
        }

        $gateways = $this->gateway_readiness();
        $selected = get_option('payslate_payment_gateway', 'stripe');
        $selected = is_scalar($selected) ? (string) $selected : '';
        $ready    = array_filter($gateways);

        return [
            'versions'         => ['wordpress' => get_bloginfo('version')],
            'is_multisite'     => is_multisite(),
            'configured_units' => count($ready),
            'active_units'     => isset($gateways[$selected]) && $gateways[$selected] ? 1 : 0,
            'integrations'     => $this->integration_rows($gateways, $selected),
            'features'         => $this->feature_rows(),
            'operation_health' => $this->operation_rows(),
            'companions'       => [$this->companion_row()],
        ];
    }

    /**
     * Which registered gateways can actually take a payment.
     *
     * Readiness is the gateway's own verdict. No credential is read here, so a
     * key or token can never reach a counter or a snapshot.
     *
     * @return array<string, bool>
     */
    private function gateway_readiness(): array
    {
        if (!class_exists(PaymentKernel::class) || !PaymentKernel::is_built()) {
            return [];
        }
        $result = [];
        foreach (PaymentKernel::instance()->gateways()->all() as $gateway) {
            $id = $gateway->id();
            if (!in_array($id, self::INTEGRATIONS, true)) {
                continue;
            }
            $result[$id] = $gateway->status()->checkout_ready();
        }
        return $result;
    }

    /**
     * @param array<string, bool> $gateways
     * @return array<int, array<string, mixed>>
     */
    private function integration_rows(array $gateways, string $selected): array
    {
        $counters = $this->counters();
        $rows     = [];
        foreach ($gateways as $id => $ready) {
            $totals = $this->integration_totals($counters, $id);
            $rows[] = [
                'slug'              => $id,
                'configured_units'  => $ready ? 1 : 0,
                'credential_units'  => $ready ? 1 : 0,
                'oauth_units'       => 0,
                'api_key_units'     => $ready ? 1 : 0,
                'destination_units' => $ready && $id === $selected ? 1 : 0,
                'mapping_count'     => 0,
                'attempts'          => $totals['attempts'],
                'successes'         => $totals['successes'],
                'failures'          => $totals['failures'],
            ];
        }
        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function feature_rows(): array
    {
        $pro = $this->pro_active();

        return [
            $this->feature('ledger_engine', true, 'lite_config'),
            $this->feature('recurring_billing', $pro && $this->flag('payslate_pro_recurring_enabled'), 'pro_config'),
            $this->feature('late_fees', $pro && $this->flag('payslate_pro_late_fee_enabled'), 'pro_config'),
            $this->feature('accounting_exports', $pro, 'pro_config'),
            $this->feature('payment_receipts', $this->flag('payslate_send_payment_receipts', '1'), 'lite_config'),
            $this->feature('overdue_reminders', $this->flag('payslate_send_overdue_reminders', '1'), 'lite_config'),
        ];
    }

    /** @return array<string, mixed> */
    private function feature(string $slug, bool $on, string $source): array
    {
        return ['slug' => $slug, 'configured_units' => $on ? 1 : 0, 'source' => $source];
    }

    /**
     * Bounded per-operation health, with every failure class always present.
     *
     * @return array<int, array<string, mixed>>
     */
    private function operation_rows(): array
    {
        $rows = [];
        foreach ($this->counters() as $integration => $operations) {
            foreach ($operations as $operation => $data) {
                $classes = [];
                foreach (self::FAILURE_CLASSES as $class) {
                    $classes[$class] = $data['counters']['failure_' . $class] ?? 0;
                }
                $rows[] = [
                    'integration'      => $integration,
                    'operation'        => $operation,
                    'last_success_age' => $this->age($data['last_success_at']),
                    'last_failure_age' => $this->age($data['last_failure_at']),
                    'failure_classes'  => $classes,
                ];
            }
        }
        return $rows;
    }

    /**
     * Read the SDK's aggregate counters, keyed by integration and operation.
     *
     * Only allowlisted pairs survive, so a counter written by an older build
     * or another product cannot widen this product's reported dimensions.
     *
     * @return array<string, array<string, CounterGroup>>
     */
    private function counters(): array
    {
        if (!class_exists('\Signls\Sdk\V1\CounterStore')) {
            return [];
        }
        $grouped = [];
        foreach (\Signls\Sdk\V1\CounterStore::read_product(Runtime::PRODUCT) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $integration = $this->str($row, 'integration_slug');
            $operation   = $this->str($row, 'operation_slug');
            $counter     = $this->str($row, 'counter_slug');
            if (
                !in_array($integration, self::INTEGRATIONS, true)
                || !in_array($operation, self::OPERATIONS, true)
                || $counter === ''
            ) {
                continue;
            }
            if (!isset($grouped[$integration][$operation])) {
                $grouped[$integration][$operation] = [
                    'counters'        => [],
                    'last_success_at' => 0,
                    'last_failure_at' => 0,
                ];
            }
            $grouped[$integration][$operation]['counters'][$counter] = $this->num($row, 'counter_value');
            $grouped[$integration][$operation]['last_success_at']    = max(
                $grouped[$integration][$operation]['last_success_at'],
                $this->num($row, 'last_success_at')
            );
            $grouped[$integration][$operation]['last_failure_at']    = max(
                $grouped[$integration][$operation]['last_failure_at'],
                $this->num($row, 'last_failure_at')
            );
        }
        return $grouped;
    }

    /**
     * @param array<string, array<string, CounterGroup>> $counters
     * @return array{attempts: int, successes: int, failures: int}
     */
    private function integration_totals(array $counters, string $integration): array
    {
        $totals = ['attempts' => 0, 'successes' => 0, 'failures' => 0];
        foreach ($counters[$integration] ?? [] as $data) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] += $data['counters'][$key] ?? 0;
            }
        }
        return $totals;
    }

    /** @return array<string, mixed> */
    private function companion_row(): array
    {
        $installed = defined('PAYSLATE_PRO_VERSION') || file_exists(WP_PLUGIN_DIR . '/payslate-pro/payslate-pro.php');
        $active    = $this->pro_active();
        return [
            'slug'                   => 'payslate-pro',
            'installed'              => $installed,
            'active'                 => $active,
            'version'                => defined('PAYSLATE_PRO_VERSION') ? (string) PAYSLATE_PRO_VERSION : 'unknown',
            // PaySlate Pro carries no licence runtime, so no state can be claimed.
            'license_state'          => $installed ? 'unknown' : 'not_present',
            'source'                 => 'plugin_state',
            'observation_started_at' => Runtime::observation_started_at(),
        ];
    }

    private function pro_active(): bool
    {
        return defined('PAYSLATE_PRO_VERSION');
    }

    private function flag(string $option, string $default = '0'): bool
    {
        $value = get_option($option, $default);
        return is_scalar($value) && (string) $value === '1';
    }

    private function age(int $timestamp): ?int
    {
        return $timestamp > 0 ? max(0, time() - $timestamp) : null;
    }

    /** @param array<mixed, mixed> $row */
    private function str(array $row, string $key): string
    {
        $value = $row[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    /** @param array<mixed, mixed> $row */
    private function num(array $row, string $key): int
    {
        $value = $row[$key] ?? 0;
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
