<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Math;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

require_once __DIR__ . '/InvoiceQueries.php';

final class InvoiceTotals
{
    /** @var InvoiceQueries */
    private $queries;

    public function __construct(InvoiceQueries $queries)
    {
        $this->queries = $queries;
    }

    /**
     * @return array{subtotal: string, tax: string, paid: string, due: string}
     */
    public function for_invoice(int $id): array
    {
        $totals = $this->for_invoices([$id]);
        return $totals[$id] ?? $this->empty_totals();
    }

    /**
     * @param int[] $ids
     * @return array<int, array{subtotal: string, tax: string, paid: string, due: string}>
     */
    public function for_invoices(array $ids): array
    {
        $rows   = $this->queries->fetch_totals($ids);
        $totals = [];

        foreach ($ids as $id) {
            $id       = (int) $id;
            $row      = $rows[$id] ?? ['subtotal' => '0.00', 'tax' => '0.00', 'paid' => '0.00'];
            $subtotal = Math::add((string) $row['subtotal'], '0');
            $tax      = Math::add((string) $row['tax'], '0');
            $paid     = Math::add((string) $row['paid'], '0');
            $total    = Math::add($subtotal, $tax);

            $totals[$id] = [
                'subtotal' => $subtotal,
                'tax'      => $tax,
                'paid'     => $paid,
                'due'      => Math::sub($total, $paid),
            ];
        }

        return $totals;
    }

    /**
     * @return array{total_revenue: string, outstanding: string, overdue: string, draft_count: int, sent_count: int, paid_count: int, overdue_count: int}
     */
    public function stats(): array
    {
        $stats = $this->queries->fetch_stats();

        return [
            'total_revenue' => Math::add((string) $stats['total_revenue'], '0'),
            'outstanding'   => Math::add((string) $stats['outstanding'], '0'),
            'overdue'       => Math::add((string) $stats['overdue'], '0'),
            'draft_count'   => (int) $stats['draft_count'],
            'sent_count'    => (int) $stats['sent_count'],
            'paid_count'    => (int) $stats['paid_count'],
            'overdue_count' => (int) $stats['overdue_count'],
        ];
    }

    /**
     * @return array{subtotal: string, tax: string, paid: string, due: string}
     */
    private function empty_totals(): array
    {
        return ['subtotal' => '0.00', 'tax' => '0.00', 'paid' => '0.00', 'due' => '0.00'];
    }
}
