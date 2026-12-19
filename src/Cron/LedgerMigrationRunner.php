<?php

declare(strict_types=1);

namespace PaySlate\Cron;

use PaySlate\Database\LedgerMigration;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class LedgerMigrationRunner
{
    private LedgerMigration $migration;

    public function __construct(LedgerMigration $migration)
    {
        $this->migration = $migration;
    }

    public function run(): void
    {
        $this->migration->run_batch();
        if ($this->migration->status()['state'] === 'complete') {
            wp_clear_scheduled_hook('payslate_ledger_migrate');
        }
    }
}
