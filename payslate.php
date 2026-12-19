<?php

/**
 * Plugin Name: PaySlate
 * Plugin URI:  https://payslate.app
 * Description: Beautiful, professional invoices. Accept card payments via Stripe or Square.
 * Version: 26.12.19.11
 * Requires PHP: 7.4
 * Requires at least: 6.4
 * Tested up to: 7.1
 * Author:      PaySlate
 * Author URI:  https://payslate.app
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: payslate
 * Domain Path: /languages
 */

declare(strict_types=1);

namespace PaySlate;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- The plugin bootstrap defines constants and registers hooks in one file, as WordPress plugins do.

defined('ABSPATH') || exit;

define('PAYSLATE_VERSION', '26.12.19.11');
define('PAYSLATE_PAYMENT_API_VERSION', 3);
define('PAYSLATE_FILE', __FILE__);
define('PAYSLATE_DIR', plugin_dir_path(__FILE__));
define('PAYSLATE_URL', plugin_dir_url(__FILE__));

if (version_compare(PHP_VERSION, '7.4', '<')) {
    add_action('admin_notices', static function (): void {
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(
                sprintf(
                    /* translators: %s: current PHP version */
                    __('PaySlate requires PHP 7.4+. You are running %s.', 'payslate'),
                    PHP_VERSION
                )
            )
        );
    });
    return;
}

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'PaySlate\\', strlen('PaySlate\\')) !== 0) {
        return;
    }
    $path = PAYSLATE_DIR . 'src/' . str_replace('\\', '/', substr($class, strlen('PaySlate\\'))) . '.php';
    if (file_exists($path)) {
        require $path;
    }
});

register_activation_hook(__FILE__, [Activator::class, 'activate']);
register_activation_hook(__FILE__, [Signls\Runtime::class, 'activate']);
register_deactivation_hook(__FILE__, static function (): void {
    Signls\Runtime::deactivate();
    flush_rewrite_rules();
    wp_clear_scheduled_hook('payslate_check_overdue');
    wp_clear_scheduled_hook('payslate_ledger_migrate');
    wp_clear_scheduled_hook('payslate_payment_maintenance');
    wp_clear_scheduled_hook(Sync\SelfSync::HOOK);
    Sync\ProSync::deactivate();
});

add_filter('cron_schedules', static function (array $schedules): array {
    $schedules['payslate_five_minutes'] = [
        'interval' => 300,
        'display'  => 'PaySlate: every five minutes',
    ];
    return $schedules;
});

add_action('plugins_loaded', static function (): void {
    // Answers core's auto-update question for this plugin. Registered here
    // rather than in the admin, because unattended updates run from cron.
    Sync\SelfSync::register();
    // Lite keeps the paid add-on current, because a broken add-on cannot
    // repair itself.
    Sync\ProSync::register();
    Sync\HealthProbe::register();

    $container = new Support\Container();
    $container->set(Service\InvoiceRepository::class, static function (): Service\InvoiceRepository {
        return new Service\InvoiceRepository();
    });
    $container->set(Service\NumberGenerator::class, static function (): Service\NumberGenerator {
        return new Service\NumberGenerator();
    });
    $container->set(Service\ClientRepository::class, static function (): Service\ClientRepository {
        return new Service\ClientRepository();
    });
    $container->set(Service\EmailNotifier::class, static function (Support\Container $c): Service\EmailNotifier {
        return new Service\EmailNotifier($c->get(Service\ClientRepository::class));
    });
    $container->set(Service\InvoiceTotals::class, static function (Support\Container $c): Service\InvoiceTotals {
        return new Service\InvoiceTotals($c->get(Service\InvoiceRepository::class));
    });
    $container->set(Service\PaymentRecorder::class, static function (Support\Container $c): Service\PaymentRecorder {
        return new Service\PaymentRecorder(
            $c->get(Service\InvoiceRepository::class),
            $c->get(Service\InvoiceTotals::class),
            $c->get(Service\EmailNotifier::class)
        );
    });
    $container->set(Service\StripeCheckout::class, static function (Support\Container $c): Service\StripeCheckout {
        return new Service\StripeCheckout(
            $c->get(Service\InvoiceRepository::class),
            $c->get(Service\ClientRepository::class)
        );
    });
    $container->set(Service\SquareCheckout::class, static function (Support\Container $c): Service\SquareCheckout {
        return new Service\SquareCheckout(
            $c->get(Service\InvoiceRepository::class),
            $c->get(Service\PaymentRecorder::class)
        );
    });
    $container->set(Gateway\GatewayRegistry::class, static function (Support\Container $c): Gateway\GatewayRegistry {
        $gateways = new Gateway\GatewayRegistry();
        $gateways->register($c->get(Service\StripeCheckout::class));
        $gateways->register($c->get(Service\SquareCheckout::class));
        $filtered = apply_filters('payslate_register_gateway', $gateways);
        if ($filtered instanceof Gateway\GatewayRegistry) {
            $gateways = $filtered;
        }
        add_filter('payslate_register_gateway', static function ($registry) use ($gateways) {
            return $registry instanceof Gateway\GatewayRegistry ? $registry : $gateways;
        }, PHP_INT_MAX);
        return $gateways;
    });
    $container->set(Service\TemplateRenderer::class, static function (Support\Container $c): Service\TemplateRenderer {
        return new Service\TemplateRenderer($c->get(Service\InvoiceRepository::class));
    });
    $container->set(Service\CheckoutController::class, static function (Support\Container $c): Service\CheckoutController {
        return new Service\CheckoutController(
            $c->get(Service\InvoiceRepository::class),
            $c->get(Gateway\GatewayRegistry::class)
        );
    });
    $container->set(Cron\OverdueRunner::class, static function (Support\Container $c): Cron\OverdueRunner {
        return new Cron\OverdueRunner(
            $c->get(Service\InvoiceRepository::class),
            $c->get(Service\EmailNotifier::class)
        );
    });
    $container->set(Database\LedgerMigration::class, static function (): Database\LedgerMigration {
        return new Database\LedgerMigration();
    });
    $container->set(Cron\LedgerMigrationRunner::class, static function (Support\Container $c): Cron\LedgerMigrationRunner {
        return new Cron\LedgerMigrationRunner($c->get(Database\LedgerMigration::class));
    });
    $container->set(Payment\EmailOutbox::class, static function (): Payment\EmailOutbox {
        return new Payment\EmailOutbox();
    });
    $container->set(Cron\PaymentMaintenanceRunner::class, static function (Support\Container $c): Cron\PaymentMaintenanceRunner {
        return new Cron\PaymentMaintenanceRunner(
            $c->get(Payment\EmailOutbox::class),
            $c->get(Service\EmailNotifier::class),
            $c->get(Service\InvoiceRepository::class)
        );
    });
    $container->set(Api\InvoiceController::class, static function (Support\Container $c): Api\InvoiceController {
        return new Api\InvoiceController(
            $c->get(Service\InvoiceRepository::class),
            $c->get(Service\NumberGenerator::class),
            $c->get(Service\StripeCheckout::class),
            $c->get(Service\EmailNotifier::class),
            $c->get(Service\ClientRepository::class)
        );
    });
    $container->set(Api\ClientController::class, static function (Support\Container $c): Api\ClientController {
        return new Api\ClientController($c->get(Service\ClientRepository::class));
    });
    $container->set(Api\SettingsController::class, static function (Support\Container $c): Api\SettingsController {
        return new Api\SettingsController($c->get(Service\StripeCheckout::class));
    });
    $container->set(Admin\AdminMenu::class, static function (): Admin\AdminMenu {
        return new Admin\AdminMenu();
    });

    // Auto-upgrade schema when DB version is behind.
    $current_db_option = get_option('payslate_db_version', '0');
    $current_db        = is_scalar($current_db_option) ? (string) $current_db_option : '0';
    if (version_compare($current_db, Database\Schema::DB_VERSION, '<')) {
        Database\Migrations::run($current_db, Database\Schema::DB_VERSION);
    }

    // A site too large to finish the ledger backfill in one request continues
    // here until it is done.
    add_action(Database\LedgerMigration::BACKFILL_HOOK, static function (): void {
        (new Database\LedgerMigration())->ensure_complete();
    });

    $container->get(Service\TemplateRenderer::class)->register();
    $container->get(Service\CheckoutController::class)->register();

    add_action('init', static function (): void {
        if (get_transient('payslate_flush_rewrite')) {
            delete_transient('payslate_flush_rewrite');
            flush_rewrite_rules();
        }
    }, 99);

    add_action('payslate_check_overdue', [$container->get(Cron\OverdueRunner::class), 'run']);
    add_action('payslate_ledger_migrate', [$container->get(Cron\LedgerMigrationRunner::class), 'run']);
    add_action('payslate_payment_maintenance', [$container->get(Cron\PaymentMaintenanceRunner::class), 'run']);

    if (!wp_next_scheduled('payslate_check_overdue')) {
        wp_schedule_event(time(), 'daily', 'payslate_check_overdue');
    }
    if (
        $container->get(Database\LedgerMigration::class)->status()['state'] !== 'complete'
        && !wp_next_scheduled('payslate_ledger_migrate')
    ) {
        wp_schedule_event(time(), 'payslate_five_minutes', 'payslate_ledger_migrate');
    }
    if (!wp_next_scheduled('payslate_payment_maintenance')) {
        wp_schedule_event(time(), 'hourly', 'payslate_payment_maintenance');
    }

    if (defined('WP_CLI') && WP_CLI) {
        /** @var callable $add_command WP-CLI is loaded only in CLI runtime. */
        $add_command = ['WP_CLI', 'add_command'];
        call_user_func(
            $add_command,
            'payslate ledger',
            new Cli\LedgerCommand($container->get(Database\LedgerMigration::class))
        );
    }

    $container->get(Api\InvoiceController::class);
    $container->get(Api\ClientController::class);
    $container->get(Api\SettingsController::class);

    $ledger_webhooks = new Payment\LedgerWebhookController(
        new Payment\WebhookInbox(),
        new Payment\CheckoutAttemptRepository(),
        new Payment\LedgerService(
            new Payment\TransactionRepository(),
            new Payment\AdjustmentRepository(),
            new Payment\EmailOutbox()
        )
    );
    $ledger_webhooks->register();

    if (is_admin()) {
        $container->get(Admin\AdminMenu::class);
        Admin\RowLinks::register();
    }
});

// Registered while this file loads, never from a plugins_loaded callback. The
// shared Signls loader boots once, and the first product to register from
// inside plugins_loaded latches that boot; a product registering later is
// silently dropped. Registering here keeps the boot deferred to PHP_INT_MAX so
// every Signls product on the site is booted together.
Signls\Runtime::init();

add_action('plugins_loaded', static function (): void {
    $kernel = Payment\PaymentKernel::build();
    $health = new Payment\SiteHealth();
    add_filter('site_status_tests', [$health, 'tests']);
    if (is_admin() && $kernel->gateways()->diagnostics() !== []) {
        add_action('admin_notices', static function (): void {
            if (current_user_can('manage_payslate')) {
                echo '<div class="notice notice-error"><p>' .
                    esc_html__('PaySlate rejected an invalid payment provider registration.', 'payslate') .
                    '</p></div>';
            }
        });
    }
}, 999);
