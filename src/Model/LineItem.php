<?php

declare(strict_types=1);

namespace PaySlate\Model;

use PaySlate\Math;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class LineItem
{
    public int $id;
    public int $invoice_id;
    public string $description;
    public string $quantity;
    public string $unit_price;
    public string $discount;
    public string $tax_rate;
    public int $sort_order;

    private function __construct()
    {
    }

    public static function from_row(object $row): self
    {
        $item              = new self();
        $item->id          = (int) ($row->id ?? 0);
        $item->invoice_id  = (int) ($row->invoice_id ?? 0);
        $item->description = $row->description ?? '';
        $item->quantity    = $row->quantity ?? '1.00';
        $item->unit_price  = $row->unit_price ?? '0.00';
        $item->discount    = $row->discount ?? '0.00';
        $item->tax_rate    = $row->tax_rate ?? '0.00';
        $item->sort_order  = (int) ($row->sort_order ?? 0);

        return $item;
    }

    public function line_total(): string
    {
        $gross = Math::mul($this->quantity, $this->unit_price);
        return Math::sub($gross, $this->discount);
    }

    public function line_tax(): string
    {
        $total = $this->line_total();
        return Math::mul($total, Math::div($this->tax_rate, '100', 4));
    }
}
