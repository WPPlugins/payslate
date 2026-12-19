<?php

declare(strict_types=1);

namespace PaySlate\Signls;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and disclosure copy.

defined('ABSPATH') || exit;

/**
 * Coordinates PaySlate's consent state with the shared Signls SDK.
 *
 * Sharing is on unless an administrator turns it off, matching the other
 * Signls products. The choice is disclosed in the settings screen, the privacy
 * policy tool and readme.txt before anything is sent, and an explicit "off" is
 * never overwritten by this default.
 */
final class Runtime
{
    public const PRODUCT = 'payslate';

    public const SDK_VERSION = '1.1.18';

    public const CONSENT_OPTION = 'payslate_signal_sharing';

    public const INSTALL_ID_OPTION = 'payslate_signals_install_id';

    public const SOURCE_OPTION = 'payslate_signals_consent_source';

    public const CHANGED_OPTION = 'payslate_signals_consent_changed_at';

    public const STARTED_OPTION = 'payslate_signals_observation_started_at';

    private const NOTICE_VERSION = 1;

    private const OPERATIONS = ['checkout', 'webhook', 'refund', 'renewal'];

    private const INTEGRATIONS = ['stripe', 'square', 'paypal', 'paddle', 'checkout-com', 'lemon-squeezy'];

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

    public static function init(): void
    {
        $loader = PAYSLATE_DIR . 'includes/signls/loader.php';
        if (!is_file($loader)) {
            return;
        }
        require_once $loader;

        $registered = \Signls_Sdk_Bridge_1_1_7::register([
            'product_slug'      => self::PRODUCT,
            'main_file'         => PAYSLATE_FILE,
            'sdk_path'          => PAYSLATE_DIR . 'includes/signls',
            'sdk_version'       => self::SDK_VERSION,
            'adapter_file'      => PAYSLATE_DIR . 'src/Signls/Adapter.php',
            'adapter_class'     => Adapter::class,
            'consent_reader'    => [self::class, 'consent_status'],
            'install_id_reader' => [self::class, 'install_id'],
        ]);
        if ($registered !== true) {
            return;
        }

        add_action('admin_init', [self::class, 'add_policy_content']);

        // The loader boots at plugins_loaded PHP_INT_MAX, so nothing that
        // touches the SDK runtime can run before that point. Registering the
        // follow-up now means it is queued behind the loader's own callback at
        // the same priority; if plugins_loaded has already fired, the loader
        // booted synchronously and the follow-up can run immediately.
        if (did_action('plugins_loaded') > 0) {
            self::afterBoot();
            return;
        }
        add_action('plugins_loaded', [self::class, 'afterBoot'], PHP_INT_MAX);
    }

    /**
     * Settle consent once the shared SDK runtime exists.
     */
    public static function afterBoot(): void
    {
        self::recordDefaultConsent();
        self::sync_sdk_consent();
    }

    public static function consent_status(): string
    {
        return self::storedConsent() === '0' ? 'disabled' : 'enabled';
    }

    public static function enabled(): bool
    {
        return self::consent_status() === 'enabled';
    }

    /**
     * Record an administrator's choice and move the SDK to match it.
     *
     * The product option is the single source of truth. If the SDK refuses to
     * enable, the option is put back, because a stored "on" that never enrolled
     * would tell an administrator that sharing is running when it is not.
     */
    public static function save_consent(bool $enabled, string $source = 'admin_settings'): bool
    {
        $previous = self::enabled();
        self::write_consent($enabled, $source);

        if (!class_exists('\Signls_Sdk_Bridge_1_1_7', false)) {
            if ($enabled) {
                self::write_consent($previous, 'sdk_unavailable');
                return false;
            }
            self::clear_schedules();
            return true;
        }

        try {
            $result = $enabled
                ? \Signls_Sdk_Bridge_1_1_7::enable(self::PRODUCT, $source, self::NOTICE_VERSION)
                : \Signls_Sdk_Bridge_1_1_7::disable(self::PRODUCT, $source, self::NOTICE_VERSION);
        } catch (\Throwable $error) {
            unset($error);
            $result = false;
        }

        if ($enabled && $result !== true) {
            self::write_consent($previous, 'sdk_enable_failed');
            return false;
        }
        return true;
    }

    /**
     * Tell the SDK that something worth re-observing changed.
     */
    public static function relevant_change(): void
    {
        if (!self::enabled() || !class_exists('\Signls_Sdk_Bridge_1_1_7', false)) {
            return;
        }
        try {
            \Signls_Sdk_Bridge_1_1_7::relevant_change(self::PRODUCT);
        } catch (\Throwable $error) {
            unset($error);
        }
    }

    /**
     * Record plugin activation or reactivation while retaining consent.
     */
    public static function activate(): void
    {
        self::relevant_change();
    }

    /**
     * Deliver the final product snapshot and suspend only PaySlate's schedules.
     */
    public static function deactivate(): void
    {
        if (class_exists('\Signls_Sdk_Bridge_1_1_7', false)) {
            \Signls_Sdk_Bridge_1_1_7::deactivate(self::PRODUCT);
            return;
        }
        self::clear_schedules();
    }

    /**
     * Record one aggregate operation outcome.
     *
     * Only fixed slugs cross this boundary. No amount, invoice, client,
     * gateway response or error text is accepted, and a caller that passes an
     * unknown slug is dropped rather than widening the reported dimensions.
     * Observation must never break a payment, so every failure is swallowed.
     */
    public static function record_outcome(
        string $integration,
        string $operation,
        bool $success,
        string $failure_class = 'unknown'
    ): void {
        if (
            !self::enabled()
            || !in_array($integration, self::INTEGRATIONS, true)
            || !in_array($operation, self::OPERATIONS, true)
            || !class_exists('\Signls\Sdk\V1\CounterStore')
        ) {
            return;
        }
        if (!in_array($failure_class, self::FAILURE_CLASSES, true)) {
            $failure_class = 'unknown';
        }

        try {
            $recorded = \Signls\Sdk\V1\CounterStore::record_outcome(
                self::PRODUCT,
                $integration,
                $operation,
                $success,
                $success ? 'unknown' : $failure_class
            );
        } catch (\Throwable $error) {
            unset($error);
            return;
        }
        if ($recorded === true) {
            self::relevant_change();
        }
    }

    /**
     * A stable, pseudonymous installation identifier.
     *
     * It is random. It is never derived from the site URL, an address, an
     * email or a credential, so it cannot be reversed into an identity.
     */
    public static function install_id(): string
    {
        $stored = get_option(self::INSTALL_ID_OPTION, '');
        $stored = is_string($stored) ? strtolower($stored) : '';
        if (preg_match('/^[a-f0-9]{32}$/D', $stored) === 1) {
            return $stored;
        }

        $value = bin2hex(random_bytes(16));
        update_option(self::INSTALL_ID_OPTION, $value, false);
        $saved = get_option(self::INSTALL_ID_OPTION, '');
        if (!is_string($saved) || $saved !== $value) {
            throw new \RuntimeException('Unable to persist the PaySlate installation identity.');
        }
        return $value;
    }

    public static function observation_started_at(): int
    {
        $value = get_option(self::STARTED_OPTION, 0);
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    public static function clear_schedules(): void
    {
        $hash = substr(hash('sha256', self::PRODUCT), 0, 12);
        wp_clear_scheduled_hook('signls_sdk_v1_' . $hash . '_routine');
        wp_clear_scheduled_hook('signls_sdk_v1_' . $hash . '_refresh');
    }

    public static function add_policy_content(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $content  = '<p>' . esc_html__('PaySlate shares a bounded product snapshot with Signls to guide product improvement, support and reliability work. This is on by default and an administrator can turn it off at any time by clearing “Help us improve PaySlate” in PaySlate settings, after which nothing further is sent.', 'payslate') . '</p>';
        $content .= '<p>' . esc_html__('While it is on, the snapshot contains PaySlate, WordPress and PHP versions; multisite status; which payment gateways are configured and which one is selected; whether the ledger engine, recurring billing, late fees, accounting exports, payment receipts and overdue reminders are switched on; whether PaySlate Pro is installed; and aggregate counts of successful and failed checkout, webhook, refund and renewal attempts grouped by fixed failure classes. It uses random, pseudonymous installation and device identifiers.', 'payslate') . '</p>';
        $content .= '<p>' . esc_html__('It never contains invoices, line items, amounts, currencies, client names, addresses, emails, payment methods, card or bank details, payment provider credentials, webhook secrets, provider responses, raw errors, site URLs, IP addresses, user agents, your plugin or theme inventory, or any other site content.', 'payslate') . '</p>';
        $content .= '<p><a href="https://github.com/signls-dev/signls/blob/main/reference/wordpress-signls-sdk-v1.md">' . esc_html__('Complete field and retention contract', 'payslate') . '</a></p>';
        wp_add_privacy_policy_content('PaySlate', wp_kses_post($content));
    }

    /**
     * Make the SDK's own consent state follow the product option.
     *
     * They can diverge when a write is interrupted, or when the plugin is
     * restored from a backup taken on the other side of a change.
     */
    private static function sync_sdk_consent(): void
    {
        if (!class_exists('\Signls_Sdk_Bridge_1_1_7', false)) {
            return;
        }
        $state = \Signls_Sdk_Bridge_1_1_7::state(self::PRODUCT);
        $sdk   = isset($state['consent_status']) && is_string($state['consent_status'])
            ? $state['consent_status']
            : 'unset';
        $wanted = self::consent_status();
        if ($sdk === $wanted) {
            return;
        }

        try {
            if ($wanted === 'enabled') {
                \Signls_Sdk_Bridge_1_1_7::enable(self::PRODUCT, 'product_state_sync', self::NOTICE_VERSION);
                return;
            }
            // An SDK left in "unset" has nothing enrolled, so there is nothing
            // to tear down and no reason to write a disabled record.
            if ($sdk !== 'unset') {
                \Signls_Sdk_Bridge_1_1_7::disable(self::PRODUCT, 'product_state_sync', self::NOTICE_VERSION);
            }
        } catch (\Throwable $error) {
            unset($error);
        }
    }

    /**
     * The stored choice, or an empty string when the site has never had one.
     */
    private static function storedConsent(): string
    {
        $value = get_option(self::CONSENT_OPTION, '');
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Make the default explicit the first time PaySlate runs.
     *
     * Leaving consent implied by a missing option would mean no record of when
     * sharing started or why, which is exactly what a privacy request needs to
     * be answerable. An existing choice, including an explicit "off", is left
     * alone.
     */
    private static function recordDefaultConsent(): void
    {
        if (self::storedConsent() !== '') {
            return;
        }
        self::write_consent(true, 'default_enabled');
    }

    private static function write_consent(bool $enabled, string $source): void
    {
        update_option(self::CONSENT_OPTION, $enabled ? '1' : '0');
        update_option(self::SOURCE_OPTION, sanitize_key($source), false);
        update_option(self::CHANGED_OPTION, (string) time(), false);
        if ($enabled && self::observation_started_at() === 0) {
            update_option(self::STARTED_OPTION, (string) time(), false);
        }
    }

    private function __construct()
    {
    }
}
