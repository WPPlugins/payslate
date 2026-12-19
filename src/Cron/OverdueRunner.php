<?php

declare(strict_types=1);

namespace PaySlate\Cron;

use PaySlate\Service\EmailNotifier;
use PaySlate\Service\InvoiceRepository;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and fixed SQL are intentionally explicit.

final class OverdueRunner
{
    /** @var InvoiceRepository */
    private $repository;

    /** @var EmailNotifier */
    private $notifier;

    public function __construct(InvoiceRepository $repository, EmailNotifier $notifier)
    {
        $this->repository = $repository;
        $this->notifier   = $notifier;
    }

    public function run(): void
    {
        global $wpdb;

        $max_batches = 20;
        $batch       = 0;
        $prefix      = $wpdb->prefix;

        do {
            $rows = $wpdb->get_results(
                "SELECT id FROM {$prefix}payslate_invoices WHERE due_date < CURDATE() AND status IN ('sent','viewed','partial') LIMIT 50" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses the trusted WordPress prefix.
            );

            foreach ($rows as $row) {
                $invoice_id = (int) $row->id;
                $this->repository->update($invoice_id, ['status' => 'overdue']);
                $this->repository->log_activity($invoice_id, 'overdue');
                $invoice = $this->repository->find($invoice_id);
                if ($invoice !== null) {
                    $this->notifier->send_reminder($invoice);
                }
            }

            ++$batch;
        } while (!empty($rows) && $batch < $max_batches);
    }
}
