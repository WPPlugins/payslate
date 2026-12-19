<?php

declare(strict_types=1);

namespace PaySlate\Database;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and fixed migration SQL are intentional.

final class Migrations
{
    /**
     * @return array<string, array{method: string, idempotent: bool}>
     */
    public static function steps(): array
    {
        return [
            '2.0.0' => [
                'method'     => 'migrate_clients',
                'idempotent' => true,
            ],
            '4.0.0' => [
                'method'     => 'mark_ledger_schema',
                'idempotent' => true,
            ],
            '5.0.0' => [
                'method'     => 'mark_recurring_schema',
                'idempotent' => true,
            ],
        ];
    }

    /**
     * @return array<string, array{method: string, idempotent: bool}>
     */
    public static function pending_steps(string $from, string $to): array
    {
        return array_filter(
            self::steps(),
            static function (array $step, string $version) use ($from, $to): bool {
                return version_compare($version, $from, '>') && version_compare($version, $to, '<=');
            },
            ARRAY_FILTER_USE_BOTH
        );
    }

    public static function run(string $from, string $to): int
    {
        Schema::create_tables(false);
        $migrated = 0;

        foreach (self::pending_steps($from, $to) as $version => $step) {
            $method = $step['method'];
            $migrated += self::$method();
            update_option('payslate_db_version', $version);
        }

        update_option('payslate_db_version', $to);

        // Payments are read from the ledger only, so any legacy rows have to
        // be carried over before this release starts serving them.
        (new LedgerMigration())->ensure_complete();

        return $migrated;
    }

    private static function migrate_clients(): int
    {
        global $wpdb;

        $post_ids = get_posts([
            'post_type'      => 'payslate_client',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ]);
        $migrated = 0;
        $table    = self::table('clients');

        foreach ($post_ids as $post_id_value) {
            $post_id = (int) $post_id_value;
            $post     = get_post($post_id);
            if ($post === null) {
                continue;
            }

            $names  = get_post_meta($post_id, '_ps_names', true);
            $phones = get_post_meta($post_id, '_ps_phones', true);
            $wp_user_id = get_post_meta($post_id, '_ps_wp_user_id', true);
            $prepared = $wpdb->prepare(
                'INSERT IGNORE INTO %i (legacy_post_id, name, company, email, phone, phones, names, address_1, address_2, city, state, postal_code, country, tax_id, wp_user_id, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s)',
                $table,
                $post_id,
                (string) $post->post_title,
                self::meta($post_id, '_ps_company'),
                self::meta($post_id, '_ps_email'),
                self::meta($post_id, '_ps_phone'),
                is_array($phones) ? (string) wp_json_encode(array_values($phones)) : null,
                is_array($names) ? (string) wp_json_encode(array_values($names)) : null,
                self::meta($post_id, '_ps_address_1'),
                self::meta($post_id, '_ps_address_2'),
                self::meta($post_id, '_ps_city'),
                self::meta($post_id, '_ps_state'),
                self::meta($post_id, '_ps_postal_code'),
                self::meta($post_id, '_ps_country'),
                self::meta($post_id, '_ps_tax_id'),
                is_scalar($wp_user_id) ? (int) $wp_user_id : 0,
                (string) $post->post_date_gmt,
                (string) $post->post_modified_gmt
            );
            $wpdb->query($prepared); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Complete literal migration SQL is prepared immediately above.
            $migrated += (int) $wpdb->rows_affected;
        }

        $invoices = self::table('invoices');
        $wpdb->query($wpdb->prepare(
            'UPDATE %i AS invoices INNER JOIN %i AS clients ON clients.legacy_post_id = invoices.client_id SET invoices.client_id = clients.id',
            $invoices,
            $table
        ));

        return $migrated;
    }

    private static function mark_ledger_schema(): int
    {
        return 0;
    }

    /**
     * Schema::create_tables() at the top of run() already adds the recurring
     * table and the additive invoice columns, so this step performs no row work
     * and is safe to repeat.
     */
    private static function mark_recurring_schema(): int
    {
        return 0;
    }

    private static function meta(int $post_id, string $key): string
    {
        $value = get_post_meta($post_id, $key, true);
        return is_scalar($value) ? (string) $value : '';
    }

    private static function table(string $name): string
    {
        global $wpdb;

        $tables = [
            'clients'  => 'payslate_clients',
            'invoices' => 'payslate_invoices',
        ];
        if (!isset($tables[$name])) {
            throw new \InvalidArgumentException('Unknown PaySlate migration table.');
        }

        return $wpdb->prefix . $tables[$name]; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress prefix plus a fixed allowlisted table suffix.
    }
}
