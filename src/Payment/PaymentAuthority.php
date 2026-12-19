<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.

/**
 * Which store PaySlate believes about money.
 *
 * A payment lives in two places while the backfill runs, and only one of them
 * can be right. Reading from the ledger before every row has arrived would
 * show settled invoices as unpaid, so the older table stays authoritative
 * until the two reconcile exactly. That check already exists: LedgerMigration
 * compares both totals and counts orphans.
 *
 * Nothing here is a setting. It resolves itself, and the flag exists so the
 * answer does not change halfway through a request.
 */
final class PaymentAuthority
{
    public const OPTION = 'payslate_payments_authority';

    public const LEDGER = 'ledger';
    public const LEGACY = 'legacy';

    public static function current(): string
    {
        return get_option(self::OPTION, self::LEGACY) === self::LEDGER
            ? self::LEDGER
            : self::LEGACY;
    }

    public static function ledger_is_authoritative(): bool
    {
        return self::current() === self::LEDGER;
    }

    /**
     * Hand authority to the ledger. Only ever called once the backfill has
     * reconciled, so it is a statement of fact rather than a preference.
     */
    public static function promote_ledger(): void
    {
        update_option(self::OPTION, self::LEDGER, true);
    }

    /**
     * A fresh install has nothing to carry over and no older rows to be wrong
     * about, so the ledger is authoritative from the first invoice.
     */
    public static function start_on_ledger(): void
    {
        add_option(self::OPTION, self::LEDGER, '', true);
    }
}
