<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

// phpcs:disable Generic.Files.LineLength.TooLong, PSR1.Files.SideEffects.FoundWithSymbols -- Fixed uninstall SQL stays explicit; the wrapper function only scopes locals, behavior identical.

/**
 * Remove the Signls installation identity, device credential and counters.
 *
 * This runs whether or not the operator asked for their invoices to be
 * deleted. Invoices are the customer's data and are worth preserving across a
 * reinstall; a pseudonymous identity and an enrolled device credential are
 * not, and leaving them behind after the plugin is gone would keep an
 * installation observable that no longer consented to anything.
 *
 * The SDK's tables are shared with other Signls products, so only PaySlate's
 * own rows and its own state option are removed.
 */
function payslate_remove_signals_state(): void
{
    $product = 'payslate';
    $hash    = substr(hash('sha256', $product), 0, 12);

    wp_clear_scheduled_hook('signls_sdk_v1_' . $hash . '_routine');
    wp_clear_scheduled_hook('signls_sdk_v1_' . $hash . '_refresh');
    delete_option('signls_sdk_v1_' . $hash);

    $sdk = __DIR__ . '/includes/signls/sdk.php';
    if (!is_file($sdk)) {
        return;
    }
    try {
        require_once $sdk;
        if (class_exists('\Signls\Sdk\V1\CounterStore')) {
            \Signls\Sdk\V1\CounterStore::delete_product($product);
        }
    } catch (\Throwable $error) {
        // Uninstall must complete even if the vendored runtime cannot load.
        unset($error);
    }
}

/**
 * Remove PaySlate data and capabilities on uninstall.
 */
function payslate_run_uninstall(): void
{
    global $wpdb;

    wp_clear_scheduled_hook('payslate_check_overdue');
    wp_clear_scheduled_hook('payslate_ledger_migrate');
    wp_clear_scheduled_hook('payslate_payment_maintenance');

    payslate_remove_signals_state();

    if (get_option('payslate_delete_data_on_uninstall') === '1') {
        $prefix = $wpdb->prefix;
        $tables = [
            "{$prefix}payslate_clients",
            "{$prefix}payslate_migration_state",
            "{$prefix}payslate_email_outbox",
            "{$prefix}payslate_webhook_events",
            "{$prefix}payslate_adjustments",
            "{$prefix}payslate_transactions",
            "{$prefix}payslate_checkout_attempts",
            "{$prefix}payslate_activity_log",
            "{$prefix}payslate_payments",
            "{$prefix}payslate_line_items",
            "{$prefix}payslate_invoices",
        ];

        foreach ($tables as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress prefix.
        }

        $client_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s",
                'payslate_client'
            )
        );
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->posts} WHERE post_type = %s",
                'payslate_client'
            )
        );

        if (!empty($client_ids)) {
            $ids_placeholder = implode(',', array_map('absint', $client_ids));
            $wpdb->query(
                "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '_ps\_%' AND post_id IN ({$ids_placeholder})" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs are normalized with absint above.
            );
        }

        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'payslate\_%'");

        $upload_dir       = wp_upload_dir();
        $payslate_uploads = $upload_dir['basedir'] . '/payslate';
        if (is_dir($payslate_uploads)) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
            global $wp_filesystem;
            $wp_filesystem->delete($payslate_uploads, true);
        }
    }

    $roles = wp_roles();
    foreach ($roles->role_objects as $role) {
        $role->remove_cap('manage_payslate');
    }
}

payslate_run_uninstall();
