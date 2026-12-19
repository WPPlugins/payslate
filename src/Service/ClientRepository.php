<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Model\Client;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and fixed repository SQL are intentional.

final class ClientRepository
{
    public function find(int $id): ?Client
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}payslate_clients WHERE id = %d",
            $id
        ));

        return is_object($row) ? Client::from_row($row) : null;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        global $wpdb;

        $now = current_time('mysql', true);
        $wpdb->insert($wpdb->prefix . 'payslate_clients', $this->write_data($data) + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): bool
    {
        global $wpdb;

        $result = $wpdb->update(
            $wpdb->prefix . 'payslate_clients',
            $this->write_data($data) + ['updated_at' => current_time('mysql', true)],
            ['id' => $id]
        );

        return $result !== false;
    }

    public function delete(int $id): bool
    {
        global $wpdb;

        $active_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}payslate_invoices WHERE client_id = %d AND status NOT IN ('cancelled', 'paid')",
            $id
        ));
        if ($active_count > 0) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception is converted to a REST response by the controller.
            throw new \DomainException(
                sprintf('Client has %d active invoice(s) and cannot be deleted.', $active_count),
                $active_count
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $wpdb->delete($wpdb->prefix . 'payslate_clients', ['id' => $id], ['%d']) !== false;
    }

    /** @return Client[] */
    public function list(string $search, int $page, int $per_page): array
    {
        global $wpdb;

        $offset = ($page - 1) * $per_page;
        if ($search === '') {
            $sql  = "SELECT * FROM {$wpdb->prefix}payslate_clients ORDER BY name ASC LIMIT %d OFFSET %d";
            $args = [$per_page, $offset];
        } else {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $sql  = "SELECT * FROM {$wpdb->prefix}payslate_clients WHERE name LIKE %s OR company LIKE %s OR email LIKE %s ORDER BY name ASC LIMIT %d OFFSET %d";
            $args = [$like, $like, $like, $per_page, $offset];
        }

        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed branch-selected SQL is prepared here.
        return array_map(static function (object $row): Client {
            return Client::from_row($row);
        }, $rows);
    }

    public function count(string $search = ''): int
    {
        global $wpdb;

        if ($search === '') {
            return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}payslate_clients"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted WordPress prefix.
        }

        $like = '%' . $wpdb->esc_like($search) . '%';
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}payslate_clients WHERE name LIKE %s OR company LIKE %s OR email LIKE %s",
            $like,
            $like,
            $like
        ));
    }

    public function email_for_invoice(object $invoice): string
    {
        if (!property_exists($invoice, 'client_id')) {
            return '';
        }

        $client = $this->find((int) $invoice->client_id);
        return $client !== null ? $client->email : '';
    }

    public function display_name(int $id): string
    {
        $client = $this->find($id);
        return $client !== null ? $client->display_name() : '';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function write_data(array $data): array
    {
        $allowed = [
            'name', 'company', 'email', 'phone', 'phones', 'names', 'address_1',
            'address_2', 'city', 'state', 'postal_code', 'country', 'tax_id', 'wp_user_id',
        ];
        return array_intersect_key($data, array_flip($allowed));
    }
}
