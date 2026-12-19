<?php

declare(strict_types=1);

namespace PaySlate\Service;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

interface InvoiceQueries
{
    /**
     * @param int[] $ids
     * @return array<int, array{subtotal: string, tax: string, paid: string}>
     */
    public function fetch_totals(array $ids): array;

    /**
     * @return array{total_revenue: string, outstanding: string, overdue: string, draft_count: int, sent_count: int, paid_count: int, overdue_count: int}
     */
    public function fetch_stats(): array;
}
