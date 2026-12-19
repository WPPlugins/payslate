<?php

declare(strict_types=1);

namespace PaySlate\Database;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class Schema
{
    // 5.1.0 carries every remaining legacy payment into the ledger, which is
    // now the only store PaySlate reads from.
    public const DB_VERSION = '5.1.0';

    public static function create_tables(bool $update_version = true): void
    {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        $prefix          = $wpdb->prefix;

        $sql = "CREATE TABLE {$prefix}payslate_invoices (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY  (id),
            invoice_number VARCHAR(50) NOT NULL,
            client_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            currency CHAR(3) NOT NULL DEFAULT 'USD',
            deposit_amount DECIMAL(12,2) DEFAULT NULL,
            deposit_type VARCHAR(10) DEFAULT NULL,
            gateway_id VARCHAR(64) DEFAULT NULL,
            agreement_id BIGINT UNSIGNED DEFAULT NULL,
            billing_period_start DATE DEFAULT NULL,
            billing_period_end DATE DEFAULT NULL,
            renewal_sequence INT UNSIGNED DEFAULT NULL,
            due_date DATE DEFAULT NULL,
            issued_date DATE DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            public_token CHAR(32) NOT NULL,
            sent_at DATETIME DEFAULT NULL,
            viewed_at DATETIME DEFAULT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY idx_number (invoice_number),
            UNIQUE KEY idx_token (public_token),
            KEY idx_client (client_id),
            KEY idx_status_due (status, due_date),
            KEY idx_created_by (created_by),
            UNIQUE KEY idx_agreement_period (agreement_id, billing_period_start)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_line_items (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY  (id),
            invoice_id BIGINT UNSIGNED NOT NULL,
            description VARCHAR(500) NOT NULL,
            quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
            unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            discount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_invoice (invoice_id)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_payments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY  (id),
            invoice_id BIGINT UNSIGNED NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            refunded_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            currency CHAR(3) NOT NULL DEFAULT 'USD',
            method VARCHAR(20) NOT NULL DEFAULT 'stripe',
            stripe_event_id VARCHAR(255) DEFAULT NULL,
            stripe_session_id VARCHAR(255) DEFAULT NULL,
            stripe_payment_intent_id VARCHAR(255) DEFAULT NULL,
            square_payment_id VARCHAR(255) DEFAULT NULL,
            square_event_id VARCHAR(255) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            note VARCHAR(500) DEFAULT NULL,
            paid_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_invoice (invoice_id),
            UNIQUE KEY idx_stripe_event (stripe_event_id),
            UNIQUE KEY idx_square_payment (square_payment_id),
            UNIQUE KEY idx_square_event (square_event_id)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_activity_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY  (id),
            invoice_id BIGINT UNSIGNED NOT NULL,
            action VARCHAR(50) NOT NULL,
            actor BIGINT UNSIGNED DEFAULT NULL,
            details TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_invoice (invoice_id)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_checkout_attempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY (id),
            attempt_key CHAR(32) NOT NULL,
            invoice_id BIGINT UNSIGNED NOT NULL,
            gateway_id VARCHAR(64) NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL,
            currency CHAR(3) NOT NULL,
            exponent TINYINT UNSIGNED NOT NULL,
            active_fingerprint CHAR(64) DEFAULT NULL,
            provider_id VARCHAR(191) DEFAULT NULL,
            state VARCHAR(20) NOT NULL DEFAULT 'created',
            lease_owner CHAR(32) DEFAULT NULL,
            lease_until DATETIME DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            version BIGINT UNSIGNED NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY idx_attempt_key (attempt_key),
            UNIQUE KEY idx_active_fingerprint (active_fingerprint),
            KEY idx_invoice_state (invoice_id, state),
            KEY idx_lease (state, lease_until)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_transactions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY (id),
            invoice_id BIGINT UNSIGNED NOT NULL,
            attempt_id BIGINT UNSIGNED DEFAULT NULL,
            gateway_id VARCHAR(64) DEFAULT NULL,
            external_id VARCHAR(191) DEFAULT NULL,
            legacy_payment_id BIGINT UNSIGNED DEFAULT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL,
            currency CHAR(3) NOT NULL,
            exponent TINYINT UNSIGNED NOT NULL,
            state VARCHAR(20) NOT NULL DEFAULT 'completed',
            occurred_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY idx_gateway_external (gateway_id, external_id),
            UNIQUE KEY idx_legacy_payment (legacy_payment_id),
            KEY idx_invoice_state (invoice_id, state),
            KEY idx_attempt (attempt_id)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_adjustments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY (id),
            transaction_id BIGINT UNSIGNED NOT NULL,
            gateway_id VARCHAR(64) NOT NULL,
            external_id VARCHAR(191) NOT NULL,
            type VARCHAR(20) NOT NULL,
            amount_minor BIGINT UNSIGNED NOT NULL,
            state VARCHAR(20) NOT NULL,
            occurred_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY idx_gateway_external (gateway_id, external_id),
            KEY idx_transaction (transaction_id)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_webhook_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY (id),
            gateway_id VARCHAR(64) NOT NULL,
            external_event_id VARCHAR(191) NOT NULL,
            event_type VARCHAR(100) NOT NULL,
            encrypted_payload LONGTEXT DEFAULT NULL,
            payload_hash CHAR(64) NOT NULL,
            state VARCHAR(20) NOT NULL DEFAULT 'received',
            lease_owner CHAR(32) DEFAULT NULL,
            lease_until DATETIME DEFAULT NULL,
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            next_retry_at DATETIME DEFAULT NULL,
            last_error VARCHAR(500) DEFAULT NULL,
            received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            processed_at DATETIME DEFAULT NULL,
            UNIQUE KEY idx_gateway_event (gateway_id, external_event_id),
            KEY idx_retry (state, next_retry_at),
            KEY idx_lease (state, lease_until)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_email_outbox (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY (id),
            kind VARCHAR(50) NOT NULL,
            aggregate_id BIGINT UNSIGNED NOT NULL,
            idempotency_key CHAR(64) NOT NULL,
            payload TEXT NOT NULL,
            state VARCHAR(20) NOT NULL DEFAULT 'pending',
            lease_owner CHAR(32) DEFAULT NULL,
            lease_until DATETIME DEFAULT NULL,
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt_at DATETIME DEFAULT NULL,
            last_error VARCHAR(500) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sent_at DATETIME DEFAULT NULL,
            UNIQUE KEY idx_idempotency (idempotency_key),
            KEY idx_due (state, next_attempt_at)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_migration_state (
            migration_key VARCHAR(100) NOT NULL,
            PRIMARY KEY (migration_key),
            cursor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            state VARCHAR(20) NOT NULL DEFAULT 'pending',
            diagnostics LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_payment_methods (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY (id),
            client_id BIGINT UNSIGNED NOT NULL,
            gateway_id VARCHAR(64) NOT NULL,
            provider_customer_ref VARCHAR(191) DEFAULT NULL,
            provider_method_ref VARCHAR(191) NOT NULL,
            display_brand VARCHAR(40) NOT NULL DEFAULT '',
            display_last4 CHAR(4) NOT NULL DEFAULT '',
            expires_month TINYINT UNSIGNED DEFAULT NULL,
            expires_year SMALLINT UNSIGNED DEFAULT NULL,
            mandate_hash CHAR(64) NOT NULL,
            consented_at DATETIME NOT NULL,
            state VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY idx_gateway_method (gateway_id, provider_method_ref),
            KEY idx_client_state (client_id, state)
        ) {$charset_collate};

        CREATE TABLE {$prefix}payslate_clients (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            PRIMARY KEY  (id),
            legacy_post_id BIGINT UNSIGNED DEFAULT NULL,
            name VARCHAR(200) NOT NULL,
            company VARCHAR(200) NOT NULL DEFAULT '',
            email VARCHAR(200) NOT NULL DEFAULT '',
            phone VARCHAR(50) NOT NULL DEFAULT '',
            phones TEXT DEFAULT NULL,
            names TEXT DEFAULT NULL,
            address_1 VARCHAR(200) NOT NULL DEFAULT '',
            address_2 VARCHAR(200) NOT NULL DEFAULT '',
            city VARCHAR(100) NOT NULL DEFAULT '',
            state VARCHAR(100) NOT NULL DEFAULT '',
            postal_code VARCHAR(20) NOT NULL DEFAULT '',
            country CHAR(2) NOT NULL DEFAULT '',
            tax_id VARCHAR(100) NOT NULL DEFAULT '',
            wp_user_id BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY idx_legacy_post (legacy_post_id),
            KEY idx_email (email),
            KEY idx_name (name)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        if ($update_version) {
            update_option('payslate_db_version', self::DB_VERSION);
        }
    }

    public static function drop_tables(): void
    {
        global $wpdb;

        $prefix = $wpdb->prefix;
        $tables = [
            "{$prefix}payslate_payment_methods",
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
            $wpdb->query("DROP TABLE IF EXISTS {$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        delete_option('payslate_db_version');
    }
}
