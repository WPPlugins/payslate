<?php

declare(strict_types=1);

namespace PaySlate\Cli;

use PaySlate\Database\LedgerMigration;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class LedgerCommand
{
    private LedgerMigration $migration;

    public function __construct(LedgerMigration $migration)
    {
        $this->migration = $migration;
    }

    /** @param string[] $args */
    public function __invoke(array $args): void
    {
        $subcommand = $args[0] ?? 'status';
        if ($subcommand === 'migrate') {
            // @phpstan-ignore argument.type (WP-CLI is loaded only in CLI runtime)
            call_user_func(['WP_CLI', 'success'], 'Processed ledger migration batch: ' . $this->migration->run_batch());
            return;
        }
        if ($subcommand === 'verify') {
            $result = $this->migration->verify();
            // @phpstan-ignore argument.type (WP-CLI is loaded only in CLI runtime)
            call_user_func(['WP_CLI', $result['ok'] ? 'success' : 'error'], $result['ok']
                ? 'Ledger reconciles with the legacy totals.'
                : 'Ledger verification failed: legacy ' . $result['legacy']
                    . ' vs ledger ' . $result['ledger']
                    . ', orphans ' . $result['orphans'] . '.');
            return;
        }
        $status = $this->migration->status();
        // @phpstan-ignore argument.type (WP-CLI is loaded only in CLI runtime)
        call_user_func(['WP_CLI', 'line'], 'state=' . $status['state']);
        // @phpstan-ignore argument.type (WP-CLI is loaded only in CLI runtime)
        call_user_func(['WP_CLI', 'line'], 'cursor=' . $status['cursor']);
    }
}
