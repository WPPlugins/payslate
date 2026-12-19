<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Payment\Money as PaymentMoney;
use PaySlate\Payment\PaymentAuthority;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

require_once __DIR__ . '/InvoiceTotals.php';

final class InvoiceRepository implements InvoiceQueries
{
    public function find(int $id): ?object
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}payslate_invoices WHERE id = %d",
                $id
            )
        );

        return $row ?: null;
    }

    public function find_by_token(string $token): ?object
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}payslate_invoices WHERE public_token = %s",
                $token
            )
        );

        return $row ?: null;
    }

    public function create(array $data): int
    {
        global $wpdb;

        $data['public_token'] = wp_generate_password(32, false);
        $data['created_at']   = current_time('mysql', true);
        $data['updated_at']   = current_time('mysql', true);

        $wpdb->insert("{$wpdb->prefix}payslate_invoices", $data);

        return (int) $wpdb->insert_id;
    }

    public function update(int $id, array $data): void
    {
        global $wpdb;

        $data['updated_at'] = current_time('mysql', true);

        $wpdb->update(
            "{$wpdb->prefix}payslate_invoices",
            $data,
            ['id' => $id],
        );
    }

    public function delete(int $id): void
    {
        global $wpdb;

        $prefix = $wpdb->prefix;

        $wpdb->delete("{$prefix}payslate_activity_log", ['invoice_id' => $id]);
        $wpdb->delete("{$prefix}payslate_payments", ['invoice_id' => $id]);
        $wpdb->delete("{$prefix}payslate_line_items", ['invoice_id' => $id]);
        $wpdb->delete("{$prefix}payslate_invoices", ['id' => $id]);
    }

    public function list_invoices(array $filters, int $page = 1, int $per_page = 20): array
    {
        global $wpdb;

        $table  = $wpdb->prefix . 'payslate_invoices';
        $params = [];
        $filter_parts = [];

        if (!empty($filters['status'])) {
            $filter_parts[] = 'status';
            $params[] = $filters['status'];
        }

        if (!empty($filters['client_id'])) {
            $filter_parts[] = 'client';
            $params[] = (int) $filters['client_id'];
        }

        $offset = ($page - 1) * $per_page;

        if (!empty($filters['search'])) {
            $filter_parts[] = 'search';
            $params[] = '%' . $wpdb->esc_like($filters['search']) . '%';
        }

        $filter_key = empty($filter_parts) ? 'all' : implode('_', $filter_parts);
        $orderby_map = [
            'created_at'     => 'created_at',
            'due_date'       => 'due_date',
            'invoice_number' => 'invoice_number',
            'status'         => 'status',
        ];
        $requested_orderby = is_string($filters['orderby'] ?? null) ? $filters['orderby'] : '';
        $orderby = $orderby_map[$requested_orderby] ?? 'created_at';
        $order = strtoupper(is_string($filters['order'] ?? null) ? $filters['order'] : 'DESC') === 'ASC' ? 'ASC' : 'DESC';
        $queries = [
            'all' => [
                'ASC' => 'SELECT * FROM %i WHERE 1=1 ORDER BY %i ASC LIMIT %d OFFSET %d',
                'DESC' => 'SELECT * FROM %i WHERE 1=1 ORDER BY %i DESC LIMIT %d OFFSET %d',
            ],
            'status' => [
                'ASC' => 'SELECT * FROM %i WHERE 1=1 AND status = %s ORDER BY %i ASC LIMIT %d OFFSET %d',
                'DESC' => 'SELECT * FROM %i WHERE 1=1 AND status = %s ORDER BY %i DESC LIMIT %d OFFSET %d',
            ],
            'client' => [
                'ASC' => 'SELECT * FROM %i WHERE 1=1 AND client_id = %d ORDER BY %i ASC LIMIT %d OFFSET %d',
                'DESC' => 'SELECT * FROM %i WHERE 1=1 AND client_id = %d ORDER BY %i DESC LIMIT %d OFFSET %d',
            ],
            'search' => [
                'ASC' => 'SELECT * FROM %i WHERE 1=1 AND invoice_number LIKE %s ORDER BY %i ASC LIMIT %d OFFSET %d',
                'DESC' => 'SELECT * FROM %i WHERE 1=1 AND invoice_number LIKE %s ORDER BY %i DESC LIMIT %d OFFSET %d',
            ],
            'status_client' => [
                'ASC' => 'SELECT * FROM %i WHERE 1=1 AND status = %s AND client_id = %d ORDER BY %i ASC LIMIT %d OFFSET %d',
                'DESC' => 'SELECT * FROM %i WHERE 1=1 AND status = %s AND client_id = %d ORDER BY %i DESC LIMIT %d OFFSET %d',
            ],
            'status_search' => [
                'ASC' => 'SELECT * FROM %i WHERE 1=1 AND status = %s AND invoice_number LIKE %s ORDER BY %i ASC LIMIT %d OFFSET %d',
                'DESC' => 'SELECT * FROM %i WHERE 1=1 AND status = %s AND invoice_number LIKE %s ORDER BY %i DESC LIMIT %d OFFSET %d',
            ],
            'client_search' => [
                'ASC' => 'SELECT * FROM %i WHERE 1=1 AND client_id = %d AND invoice_number LIKE %s ORDER BY %i ASC LIMIT %d OFFSET %d',
                'DESC' => 'SELECT * FROM %i WHERE 1=1 AND client_id = %d AND invoice_number LIKE %s ORDER BY %i DESC LIMIT %d OFFSET %d',
            ],
            'status_client_search' => [
                'ASC' => 'SELECT * FROM %i WHERE 1=1 AND status = %s AND client_id = %d AND invoice_number LIKE %s ORDER BY %i ASC LIMIT %d OFFSET %d',
                'DESC' => 'SELECT * FROM %i WHERE 1=1 AND status = %s AND client_id = %d AND invoice_number LIKE %s ORDER BY %i DESC LIMIT %d OFFSET %d',
            ],
        ];
        $query_args = array_merge([$table], $params, [$orderby, $per_page, $offset]);
        $query_set = $queries[$filter_key] ?? $queries['all'];
        return $wpdb->get_results($wpdb->prepare($query_set[$order], ...$query_args)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Filter/order keys select a complete literal query from fixed maps above.
    }

    public function count(array $filters): int
    {
        global $wpdb;

        $table  = $wpdb->prefix . 'payslate_invoices';
        $params = [];
        $filter_parts = [];

        if (!empty($filters['status'])) {
            $filter_parts[] = 'status';
            $params[] = $filters['status'];
        }

        if (!empty($filters['client_id'])) {
            $filter_parts[] = 'client';
            $params[] = (int) $filters['client_id'];
        }

        if (!empty($filters['search'])) {
            $filter_parts[] = 'search';
            $params[] = '%' . $wpdb->esc_like($filters['search']) . '%';
        }

        $filter_key = empty($filter_parts) ? 'all' : implode('_', $filter_parts);
        $queries = [
            'all' => 'SELECT COUNT(*) FROM %i WHERE 1=1',
            'status' => 'SELECT COUNT(*) FROM %i WHERE 1=1 AND status = %s',
            'client' => 'SELECT COUNT(*) FROM %i WHERE 1=1 AND client_id = %d',
            'search' => 'SELECT COUNT(*) FROM %i WHERE 1=1 AND invoice_number LIKE %s',
            'status_client' => 'SELECT COUNT(*) FROM %i WHERE 1=1 AND status = %s AND client_id = %d',
            'status_search' => 'SELECT COUNT(*) FROM %i WHERE 1=1 AND status = %s AND invoice_number LIKE %s',
            'client_search' => 'SELECT COUNT(*) FROM %i WHERE 1=1 AND client_id = %d AND invoice_number LIKE %s',
            'status_client_search' => 'SELECT COUNT(*) FROM %i WHERE 1=1 AND status = %s AND client_id = %d AND invoice_number LIKE %s',
        ];
        $query = $queries[$filter_key] ?? $queries['all'];
        return (int) $wpdb->get_var($wpdb->prepare($query, $table, ...$params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Filter key selects a complete literal query from the fixed map above.
    }

    public function save_line_items(int $invoice_id, array $items): void
    {
        global $wpdb;

        $table = "{$wpdb->prefix}payslate_line_items";

        $wpdb->delete($table, ['invoice_id' => $invoice_id]);

        foreach ($items as $sort => $item) {
            $wpdb->insert($table, [
                'invoice_id'  => $invoice_id,
                'description' => sanitize_text_field($item['description'] ?? ''),
                'quantity'    => (string) ($item['quantity'] ?? '1.00'),
                'unit_price'  => (string) ($item['unit_price'] ?? '0.00'),
                'discount'    => (string) ($item['discount'] ?? '0.00'),
                'tax_rate'    => (string) ($item['tax_rate'] ?? '0.00'),
                'sort_order'  => $sort,
                'created_at'  => current_time('mysql', true),
            ]);
        }
    }

    public function get_line_items(int $invoice_id): array
    {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}payslate_line_items WHERE invoice_id = %d ORDER BY sort_order ASC",
                $invoice_id
            )
        );
    }

    public function add_payment(int $invoice_id, array $data): int
    {
        global $wpdb;

        $data['invoice_id'] = $invoice_id;
        $data['created_at'] = current_time('mysql', true);

        $wpdb->insert("{$wpdb->prefix}payslate_payments", $data);

        return (int) $wpdb->insert_id;
    }

    public function get_payments(int $invoice_id): array
    {
        global $wpdb;

        if (!PaymentAuthority::ledger_is_authoritative()) {
            return $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}payslate_payments WHERE invoice_id = %d ORDER BY created_at DESC",
                    $invoice_id
                )
            );
        }

        /** @var array<int, object{id:string,amount_minor:string,refunded_minor:string,currency:string,gateway_id:?string,state:string,occurred_at:?string}> $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.*,
            COALESCE(SUM(CASE WHEN a.state='completed' AND a.type IN ('refund','reversal')
                THEN a.amount_minor ELSE 0 END),0) AS refunded_minor
            FROM {$wpdb->prefix}payslate_transactions t
            LEFT JOIN {$wpdb->prefix}payslate_adjustments a ON a.transaction_id=t.id
            WHERE t.invoice_id=%d
            GROUP BY t.id
            ORDER BY t.created_at DESC",
            $invoice_id
        ));
        return array_map(static function (object $row): object {
            $currency = (string) $row->currency;
            return (object) [
                'id'              => (int) $row->id,
                'amount'          => PaymentMoney::from_minor($currency, (int) $row->amount_minor)->decimal(),
                'refunded_amount' => PaymentMoney::from_minor($currency, (int) $row->refunded_minor)->decimal(),
                'currency'        => $currency,
                'method'          => (string) ($row->gateway_id ?? 'manual'),
                'status'          => (string) $row->state,
                'note'            => null,
                'paid_at'         => $row->occurred_at,
            ];
        }, $rows);
    }

    public function log_activity(int $invoice_id, string $action, ?int $actor = null, ?string $details = null): void
    {
        global $wpdb;

        $wpdb->insert("{$wpdb->prefix}payslate_activity_log", [
            'invoice_id' => $invoice_id,
            'action'     => $action,
            'actor'      => $actor,
            'details'    => $details,
            'created_at' => current_time('mysql', true),
        ]);
    }

    public function get_activity(int $invoice_id): array
    {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, action, actor, details, created_at FROM {$wpdb->prefix}payslate_activity_log WHERE invoice_id = %d ORDER BY created_at DESC LIMIT 50",
                $invoice_id
            )
        );
    }

    public function get_stats(): array
    {
        return (new InvoiceTotals($this))->stats();
    }

    public function subtotal(int $invoice_id): string
    {
        return (new InvoiceTotals($this))->for_invoice($invoice_id)['subtotal'];
    }

    public function tax_total(int $invoice_id): string
    {
        return (new InvoiceTotals($this))->for_invoice($invoice_id)['tax'];
    }

    public function amount_paid(int $invoice_id): string
    {
        return (new InvoiceTotals($this))->for_invoice($invoice_id)['paid'];
    }

    /**
     * @param int[] $ids
     * @return array<int, array{subtotal: string, tax: string, paid: string}>
     */
    public function fetch_totals(array $ids): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            return [];
        }

        $totals = [];
        foreach ($ids as $id) {
            $totals[$id] = ['subtotal' => '0.00', 'tax' => '0.00', 'paid' => '0.00'];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $line_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT invoice_id, COALESCE(SUM((quantity * unit_price) - discount), 0) AS subtotal, COALESCE(SUM(((quantity * unit_price) - discount) * tax_rate / 100), 0) AS tax FROM {$wpdb->prefix}payslate_line_items WHERE invoice_id IN ({$placeholders}) GROUP BY invoice_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table name and dynamically generated integer placeholders.
                ...$ids
            )
        );
        foreach ($line_rows as $row) {
            $id      = (int) $row->invoice_id;
            $current = $totals[$id] ?? ['subtotal' => '0.00', 'tax' => '0.00', 'paid' => '0.00'];
            $totals[$id] = [
                'subtotal' => (string) $row->subtotal,
                'tax'      => (string) $row->tax,
                'paid'     => $current['paid'],
            ];
        }

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table names and generated integer placeholders.
        $payment_rows = !PaymentAuthority::ledger_is_authoritative()
            ? $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT invoice_id, COALESCE(SUM(amount - refunded_amount), 0) AS paid FROM {$wpdb->prefix}payslate_payments WHERE invoice_id IN ({$placeholders}) AND status IN ('completed', 'refunded') GROUP BY invoice_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table name and dynamically generated integer placeholders.
                    ...$ids
                )
            )
            : $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT t.invoice_id,t.currency,
                COALESCE(SUM(t.amount_minor-COALESCE(a.adjusted_minor,0)),0) AS paid_minor
                FROM {$wpdb->prefix}payslate_transactions t
                LEFT JOIN (
                    SELECT transaction_id,SUM(amount_minor) AS adjusted_minor
                    FROM {$wpdb->prefix}payslate_adjustments
                    WHERE state='completed' AND type IN ('refund','reversal')
                    GROUP BY transaction_id
                ) a ON a.transaction_id=t.id
                WHERE t.invoice_id IN ({$placeholders})
                AND t.state IN ('completed','partially_refunded','refunded','disputed')
                GROUP BY t.invoice_id,t.currency", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table names and dynamically generated integer placeholders.
                    ...$ids
                )
            );
        foreach ($payment_rows as $row) {
            $id      = (int) $row->invoice_id;
            $current = $totals[$id] ?? ['subtotal' => '0.00', 'tax' => '0.00', 'paid' => '0.00'];
            $currency = property_exists($row, 'currency') ? (string) $row->currency : 'USD';
            $paid = isset($row->paid_minor)
                ? PaymentMoney::from_minor($currency, (int) $row->paid_minor)->decimal()
                : (string) $row->paid;
            $totals[$id] = [
                'subtotal' => $current['subtotal'],
                'tax'      => $current['tax'],
                'paid'     => $paid,
            ];
        }

        return $totals;
    }

    /**
     * @param mixed $row
     * @return array{total_revenue: string, outstanding: string, overdue: string, draft_count: int, sent_count: int, paid_count: int, overdue_count: int}
     */
    private function shape_stats($row): array
    {
        // The ledger sums divide by an exponent and come back as floats, so
        // money is fixed to two places here. Otherwise the same figure reads
        // 225.5 from one store and 225.50 from the other.
        $money = static function ($value): string {
            return number_format(is_numeric($value) ? (float) $value : 0.0, 2, '.', '');
        };

        return [
            'total_revenue' => $money(is_object($row) ? ($row->total_revenue ?? 0) : 0),
            'outstanding'   => $money(is_object($row) ? ($row->outstanding ?? 0) : 0),
            'overdue'       => $money(is_object($row) ? ($row->overdue ?? 0) : 0),
            'draft_count'   => (int) (is_object($row) ? ($row->draft_count ?? 0) : 0),
            'sent_count'    => (int) (is_object($row) ? ($row->sent_count ?? 0) : 0),
            'paid_count'    => (int) (is_object($row) ? ($row->paid_count ?? 0) : 0),
            'overdue_count' => (int) (is_object($row) ? ($row->overdue_count ?? 0) : 0),
        ];
    }

    /**
     * @return array{total_revenue: string, outstanding: string, overdue: string, draft_count: int, sent_count: int, paid_count: int, overdue_count: int}
     */
    public function fetch_stats(): array
    {
        global $wpdb;

        $prefix = $wpdb->prefix;

        // Until the two stores reconcile, the figures on the dashboard have to
        // come from the one that still holds every payment.
        if (!PaymentAuthority::ledger_is_authoritative()) {
            $legacy_row = $wpdb->get_row(
                "SELECT (SELECT COALESCE(SUM(amount - refunded_amount), 0) FROM {$prefix}payslate_payments WHERE status IN ('completed', 'refunded')) AS total_revenue, COALESCE(SUM(CASE WHEN invoices.status IN ('sent', 'viewed', 'partial', 'overdue') THEN COALESCE(line_totals.total, 0) - COALESCE(payments.paid, 0) ELSE 0 END), 0) AS outstanding, COALESCE(SUM(CASE WHEN invoices.status = 'overdue' THEN COALESCE(line_totals.total, 0) - COALESCE(payments.paid, 0) ELSE 0 END), 0) AS overdue, COALESCE(SUM(invoices.status = 'draft'), 0) AS draft_count, COALESCE(SUM(invoices.status IN ('sent', 'viewed')), 0) AS sent_count, COALESCE(SUM(invoices.status = 'paid'), 0) AS paid_count, COALESCE(SUM(invoices.status = 'overdue'), 0) AS overdue_count FROM {$prefix}payslate_invoices AS invoices LEFT JOIN (SELECT invoice_id, SUM(((quantity * unit_price) - discount) * (1 + tax_rate / 100)) AS total FROM {$prefix}payslate_line_items GROUP BY invoice_id) AS line_totals ON line_totals.invoice_id = invoices.id LEFT JOIN (SELECT invoice_id, SUM(amount - refunded_amount) AS paid FROM {$prefix}payslate_payments WHERE status IN ('completed', 'refunded') GROUP BY invoice_id) AS payments ON payments.invoice_id = invoices.id"
            );
            return $this->shape_stats($legacy_row);
        }

        $row = $wpdb->get_row(
            "SELECT
            (SELECT COALESCE(SUM((t.amount_minor-COALESCE(a.adjusted_minor,0))/POW(10,t.exponent)),0)
                FROM {$prefix}payslate_transactions t
                LEFT JOIN (
                    SELECT transaction_id,SUM(amount_minor) adjusted_minor
                    FROM {$prefix}payslate_adjustments
                    WHERE state='completed' AND type IN ('refund','reversal')
                    GROUP BY transaction_id
                ) a ON a.transaction_id=t.id
                WHERE t.state IN ('completed','partially_refunded','refunded','disputed')
            ) total_revenue,
            COALESCE(SUM(CASE WHEN invoices.status IN ('sent','viewed','partial','overdue')
                THEN COALESCE(line_totals.total,0)-COALESCE(payments.paid,0) ELSE 0 END),0) outstanding,
            COALESCE(SUM(CASE WHEN invoices.status='overdue'
                THEN COALESCE(line_totals.total,0)-COALESCE(payments.paid,0) ELSE 0 END),0) overdue,
            COALESCE(SUM(invoices.status='draft'),0) draft_count,
            COALESCE(SUM(invoices.status IN ('sent','viewed')),0) sent_count,
            COALESCE(SUM(invoices.status='paid'),0) paid_count,
            COALESCE(SUM(invoices.status='overdue'),0) overdue_count
            FROM {$prefix}payslate_invoices invoices
            LEFT JOIN (
                SELECT invoice_id,SUM(((quantity*unit_price)-discount)*(1+tax_rate/100)) total
                FROM {$prefix}payslate_line_items GROUP BY invoice_id
            ) line_totals ON line_totals.invoice_id=invoices.id
            LEFT JOIN (
                SELECT t.invoice_id,
                SUM((t.amount_minor-COALESCE(a.adjusted_minor,0))/POW(10,t.exponent)) paid
                FROM {$prefix}payslate_transactions t
                LEFT JOIN (
                    SELECT transaction_id,SUM(amount_minor) adjusted_minor
                    FROM {$prefix}payslate_adjustments
                    WHERE state='completed' AND type IN ('refund','reversal')
                    GROUP BY transaction_id
                ) a ON a.transaction_id=t.id
                WHERE t.state IN ('completed','partially_refunded','refunded','disputed')
                GROUP BY t.invoice_id
            ) payments ON payments.invoice_id=invoices.id"
        );

        $stats = $this->shape_stats($row);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $stats;
    }
}
