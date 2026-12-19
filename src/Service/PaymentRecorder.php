<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Math;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

require_once __DIR__ . '/RecordResult.php';

final class PaymentRecorder
{
    /** @var InvoiceRepository */
    private $repository;

    /** @var InvoiceTotals */
    private $totals;

    /** @var EmailNotifier */
    private $notifier;

    public function __construct(
        InvoiceRepository $repository,
        InvoiceTotals $totals,
        EmailNotifier $notifier
    ) {
        $this->repository = $repository;
        $this->totals     = $totals;
        $this->notifier   = $notifier;
    }

    /**
     * @param array<string, mixed> $payment_fields
     */
    public function record(int $invoice_id, array $payment_fields): RecordResult
    {
        global $wpdb;

        $unique_key = $this->string_value($payment_fields, 'unique_key');
        unset($payment_fields['unique_key']);

        $allowed = [
            'amount',
            'refunded_amount',
            'currency',
            'method',
            'stripe_event_id',
            'stripe_session_id',
            'stripe_payment_intent_id',
            'square_payment_id',
            'square_event_id',
            'status',
            'note',
            'paid_at',
        ];
        $data = ['invoice_id' => $invoice_id];
        foreach ($allowed as $column) {
            if (array_key_exists($column, $payment_fields)) {
                $data[$column] = $payment_fields[$column];
            }
        }
        $data['refunded_amount'] = $data['refunded_amount'] ?? '0.00';
        $data['status']          = $data['status'] ?? 'completed';
        $data['paid_at']         = $data['paid_at'] ?? current_time('mysql', true);
        $data['created_at']      = current_time('mysql', true);

        if ($unique_key !== '') {
            $insert_queries = [
                'stripe_event_id' => "INSERT INTO {$wpdb->prefix}payslate_payments (invoice_id, amount, refunded_amount, currency, method, stripe_event_id, stripe_session_id, stripe_payment_intent_id, status, note, paid_at, created_at) VALUES (%d, %s, %s, %s, %s, %s, NULLIF(%s, ''), NULLIF(%s, ''), %s, NULLIF(%s, ''), %s, %s) ON DUPLICATE KEY UPDATE id = id",
                'square_payment_id' => "INSERT INTO {$wpdb->prefix}payslate_payments (invoice_id, amount, refunded_amount, currency, method, square_payment_id, square_event_id, status, note, paid_at, created_at) VALUES (%d, %s, %s, %s, %s, %s, NULLIF(%s, ''), %s, NULLIF(%s, ''), %s, %s) ON DUPLICATE KEY UPDATE id = id",
                'square_event_id' => "INSERT INTO {$wpdb->prefix}payslate_payments (invoice_id, amount, refunded_amount, currency, method, square_payment_id, square_event_id, status, note, paid_at, created_at) VALUES (%d, %s, %s, %s, %s, NULLIF(%s, ''), %s, %s, NULLIF(%s, ''), %s, %s) ON DUPLICATE KEY UPDATE id = id",
            ];
            $insert_values = [
                'stripe_event_id' => [
                    $invoice_id,
                    $this->string_value($data, 'amount'),
                    $this->string_value($data, 'refunded_amount'),
                    $this->string_value($data, 'currency'),
                    $this->string_value($data, 'method'),
                    $this->string_value($data, 'stripe_event_id'),
                    $this->string_value($data, 'stripe_session_id'),
                    $this->string_value($data, 'stripe_payment_intent_id'),
                    $this->string_value($data, 'status'),
                    $this->string_value($data, 'note'),
                    $this->string_value($data, 'paid_at'),
                    $this->string_value($data, 'created_at'),
                ],
                'square_payment_id' => [
                    $invoice_id,
                    $this->string_value($data, 'amount'),
                    $this->string_value($data, 'refunded_amount'),
                    $this->string_value($data, 'currency'),
                    $this->string_value($data, 'method'),
                    $this->string_value($data, 'square_payment_id'),
                    $this->string_value($data, 'square_event_id'),
                    $this->string_value($data, 'status'),
                    $this->string_value($data, 'note'),
                    $this->string_value($data, 'paid_at'),
                    $this->string_value($data, 'created_at'),
                ],
                'square_event_id' => [
                    $invoice_id,
                    $this->string_value($data, 'amount'),
                    $this->string_value($data, 'refunded_amount'),
                    $this->string_value($data, 'currency'),
                    $this->string_value($data, 'method'),
                    $this->string_value($data, 'square_payment_id'),
                    $this->string_value($data, 'square_event_id'),
                    $this->string_value($data, 'status'),
                    $this->string_value($data, 'note'),
                    $this->string_value($data, 'paid_at'),
                    $this->string_value($data, 'created_at'),
                ],
            ];
            if (!isset($insert_queries[$unique_key], $insert_values[$unique_key]) || empty($data[$unique_key])) {
                throw new \InvalidArgumentException('Invalid payment unique key.');
            }
            $wpdb->query($wpdb->prepare($insert_queries[$unique_key], ...$insert_values[$unique_key])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The allowlisted key selects a complete literal query and aligned value list above.
            $inserted = (int) $wpdb->rows_affected > 0;
        } else {
            $wpdb->insert("{$wpdb->prefix}payslate_payments", $data);
            $inserted = (int) $wpdb->rows_affected > 0;
        }

        $invoice = $this->repository->find($invoice_id);
        $status  = (string) ($invoice->status ?? 'partial');
        if (!$inserted) {
            return new RecordResult(false, $status);
        }

        $totals     = $this->totals->for_invoice($invoice_id);
        $new_status = Math::comp($totals['due'], '0') <= 0 ? 'paid' : 'partial';
        $this->repository->update($invoice_id, ['status' => $new_status]);
        $this->repository->log_activity($invoice_id, 'payment_received', null, (string) wp_json_encode([
            'amount'   => $this->string_value($data, 'amount', '0.00'),
            'currency' => $this->string_value($data, 'currency'),
            'method'   => $this->string_value($data, 'method'),
        ]));

        if ($invoice !== null) {
            $payment = $this->find_payment($unique_key, $data);
            if ($payment !== null) {
                $this->notifier->send_payment_receipt($invoice, $payment);
            }
        }

        return new RecordResult(true, $new_status);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function find_payment(string $unique_key, array $data): ?object
    {
        global $wpdb;

        $queries = [
            '' => "SELECT * FROM {$wpdb->prefix}payslate_payments WHERE id = %d",
            'stripe_event_id' => "SELECT * FROM {$wpdb->prefix}payslate_payments WHERE stripe_event_id = %s",
            'square_payment_id' => "SELECT * FROM {$wpdb->prefix}payslate_payments WHERE square_payment_id = %s",
            'square_event_id' => "SELECT * FROM {$wpdb->prefix}payslate_payments WHERE square_event_id = %s",
        ];

        if ($unique_key === '') {
            $value = (int) $wpdb->insert_id;
        } else {
            $value = $this->string_value($data, $unique_key);
        }
        if (!isset($queries[$unique_key])) {
            return null;
        }

        $payment = $wpdb->get_row($wpdb->prepare($queries[$unique_key], $value)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The allowlisted key selects one complete literal query above.
        return is_object($payment) ? $payment : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function string_value(array $data, string $key, string $default = ''): string
    {
        $value = $data[$key] ?? $default;
        return is_scalar($value) ? (string) $value : $default;
    }
}
