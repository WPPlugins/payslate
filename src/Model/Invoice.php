<?php

declare(strict_types=1);

namespace PaySlate\Model;

use PaySlate\Math;
use PaySlate\Service\InvoiceRepository;
use PaySlate\Service\InvoiceTotals;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class Invoice
{
    public int $id;
    public int $client_id;
    public string $invoice_number;
    public string $status;
    public string $currency;
    public string $public_token;
    public ?string $issued_date;
    public ?string $due_date;
    public ?string $sent_at;
    public ?string $viewed_at;
    public ?string $notes;
    public ?string $deposit_type;
    public ?string $deposit_amount;
    public string $created_at;
    public string $updated_at;

    /** @var LineItem[]|null */
    private ?array $line_items = null;

    /** @var Payment[]|null */
    private ?array $payments = null;

    /** @var InvoiceRepository|null */
    private $repository;

    private function __construct()
    {
    }

    public static function from_row(object $row, ?InvoiceRepository $repo = null): self
    {
        $invoice                 = new self();
        $invoice->id             = (int) $row->id;
        $invoice->client_id      = (int) $row->client_id;
        $invoice->invoice_number = $row->invoice_number ?? '';
        $invoice->status         = $row->status ?? 'draft';
        $invoice->currency       = $row->currency ?? 'USD';
        $invoice->public_token   = $row->public_token ?? '';
        $invoice->issued_date    = $row->issued_date ?? null;
        $invoice->due_date       = $row->due_date ?? null;
        $invoice->sent_at        = $row->sent_at ?? null;
        $invoice->viewed_at      = $row->viewed_at ?? null;
        $invoice->notes          = $row->notes ?? null;
        $invoice->deposit_type   = $row->deposit_type ?? null;
        $invoice->deposit_amount = $row->deposit_amount ?? null;
        $invoice->created_at     = $row->created_at ?? '';
        $invoice->updated_at     = $row->updated_at ?? '';
        $invoice->repository     = $repo;

        return $invoice;
    }

    public static function from_id(int $id): ?self
    {
        $repo = new InvoiceRepository();
        $row  = $repo->find($id);

        if ($row === null) {
            return null;
        }

        return self::from_row($row, $repo);
    }

    /**
     * @return LineItem[]
     */
    public function line_items(): array
    {
        if ($this->line_items === null) {
            $rows             = $this->repository()->get_line_items($this->id);
            $this->line_items = array_map(
                static fn(object $row): LineItem => LineItem::from_row($row),
                $rows
            );
        }

        return $this->line_items;
    }

    /**
     * @return Payment[]
     */
    public function payments(): array
    {
        if ($this->payments === null) {
            $rows           = $this->repository()->get_payments($this->id);
            $this->payments = array_map(
                static fn(object $row): Payment => Payment::from_row($row),
                $rows
            );
        }

        return $this->payments;
    }

    public function subtotal(): string
    {
        return $this->totals()->for_invoice($this->id)['subtotal'];
    }

    public function tax_total(): string
    {
        return $this->totals()->for_invoice($this->id)['tax'];
    }

    public function total(): string
    {
        return Math::add($this->subtotal(), $this->tax_total());
    }

    public function amount_paid(): string
    {
        return $this->totals()->for_invoice($this->id)['paid'];
    }

    public function amount_due(): string
    {
        return Math::sub($this->total(), $this->amount_paid());
    }

    public function deposit_remaining(): string
    {
        if (empty($this->deposit_amount) || Math::comp($this->amount_paid(), '0') > 0) {
            return $this->amount_due();
        }

        if ($this->deposit_type === 'percent') {
            return Math::mul($this->total(), Math::div($this->deposit_amount, '100', 4));
        }

        return $this->deposit_amount;
    }

    public function is_overdue(): bool
    {
        if (empty($this->due_date)) {
            return false;
        }

        return $this->due_date < gmdate('Y-m-d')
            && in_array($this->status, ['sent', 'viewed', 'partial'], true);
    }

    public function public_url(): string
    {
        return site_url(sprintf('/invoice/%s', $this->public_token));
    }

    public function can_accept_payment(): bool
    {
        return in_array($this->status, ['sent', 'viewed', 'partial'], true)
            && Math::comp($this->amount_due(), '0') > 0;
    }

    private function repository(): InvoiceRepository
    {
        if ($this->repository === null) {
            $this->repository = new InvoiceRepository();
        }

        return $this->repository;
    }

    private function totals(): InvoiceTotals
    {
        return new InvoiceTotals($this->repository());
    }
}
