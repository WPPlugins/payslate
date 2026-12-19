<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress guard and transactional SQL are intentional.
final class LedgerService
{
    private TransactionRepository $transactions;
    private AdjustmentRepository $adjustments;
    private EmailOutbox $outbox;

    public function __construct(
        TransactionRepository $transactions,
        AdjustmentRepository $adjustments,
        EmailOutbox $outbox
    ) {
        $this->transactions = $transactions;
        $this->adjustments  = $adjustments;
        $this->outbox       = $outbox;
    }

    public function apply_payment(
        int $invoice_id,
        ?CheckoutAttempt $attempt,
        string $gateway,
        string $external_id,
        Money $amount,
        ?WebhookClaim $claim = null
    ): PaymentOutcome {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            /** @var object{currency:string,status:string}|null $invoice */
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}payslate_invoices WHERE id=%d FOR UPDATE",
                $invoice_id
            ));
            if (!is_object($invoice) || strtoupper((string) $invoice->currency) !== $amount->currency()) {
                throw new \DomainException('Payment does not match invoice.');
            }
            $existing = $this->transactions->find_for_update($gateway, $external_id);
            if (is_object($existing)) {
                if (
                    (int) $existing->invoice_id !== $invoice_id
                    || strtoupper((string) $existing->currency) !== $amount->currency()
                    || (int) $existing->amount_minor !== $amount->minor_units()
                ) {
                    throw new \DomainException('Existing payment does not match webhook.');
                }
                if ($claim !== null) {
                    $wpdb->update(
                        "{$wpdb->prefix}payslate_webhook_events",
                        [
                            'state'        => 'processed',
                            'processed_at' => current_time('mysql', true),
                            'lease_owner'  => null,
                            'lease_until'  => null,
                        ],
                        ['id' => $claim->id, 'lease_owner' => $claim->owner]
                    );
                }
                $wpdb->query('COMMIT');
                return new PaymentOutcome(false, (string) $invoice->status, (int) $existing->id);
            }
            if (
                $attempt !== null && (
                $attempt->invoice_id !== $invoice_id ||
                $attempt->gateway_id !== $gateway ||
                $attempt->amount->compare($amount) !== 0
                )
            ) {
                throw new \DomainException('Payment does not match checkout attempt.');
            }
            $transaction_id = $this->transactions->insert(
                $invoice_id,
                $attempt !== null ? $attempt->id : null,
                $gateway,
                $external_id,
                $amount
            );

            // While the older table is still the one being read, a payment
            // written only here would be invisible: the customer is charged
            // and the invoice keeps showing a balance. Mirroring it costs one
            // insert and stops for good once authority moves across.
            if (!PaymentAuthority::ledger_is_authoritative()) {
                $wpdb->insert(
                    "{$wpdb->prefix}payslate_payments",
                    [
                        'invoice_id'      => $invoice_id,
                        'amount'          => $amount->decimal(),
                        'refunded_amount' => '0.00',
                        'currency'        => $amount->currency(),
                        'method'          => $gateway,
                        'status'          => 'completed',
                        'paid_at'         => current_time('mysql', true),
                        'created_at'      => current_time('mysql', true),
                    ]
                );
            }
            $due_minor = $this->invoice_due_minor($invoice_id, $amount->currency());
            $new_status = $due_minor <= 0 ? 'paid' : 'partial';
            $wpdb->update(
                "{$wpdb->prefix}payslate_invoices",
                ['status' => $new_status, 'updated_at' => current_time('mysql', true)],
                ['id' => $invoice_id]
            );
            if ($attempt !== null) {
                $wpdb->update(
                    "{$wpdb->prefix}payslate_checkout_attempts",
                    ['state' => 'succeeded', 'active_fingerprint' => null, 'updated_at' => current_time('mysql', true)],
                    ['id' => $attempt->id]
                );
            }
            $wpdb->insert(
                "{$wpdb->prefix}payslate_activity_log",
                [
                    'invoice_id' => $invoice_id,
                    'action'     => 'payment_received',
                    'details'    => wp_json_encode(['transaction_id' => $transaction_id]),
                    'created_at' => current_time('mysql', true),
                ]
            );
            if (get_option('payslate_send_payment_receipts', '1') === '1') {
                $this->outbox->enqueue(
                    'payment_receipt',
                    $transaction_id,
                    'payment-receipt-' . $transaction_id
                );
            }
            if ($claim !== null) {
                $wpdb->update(
                    "{$wpdb->prefix}payslate_webhook_events",
                    [
                        'state'        => 'processed',
                        'processed_at' => current_time('mysql', true),
                        'lease_owner'  => null,
                        'lease_until'  => null,
                    ],
                    ['id' => $claim->id, 'lease_owner' => $claim->owner]
                );
            }
            if ($wpdb->last_error !== '') {
                throw new \RuntimeException('Unable to commit payment state.');
            }
            $wpdb->query('COMMIT');
            return new PaymentOutcome(true, $new_status, $transaction_id);
        } catch (\Throwable $throwable) {
            $wpdb->query('ROLLBACK');
            throw $throwable;
        }
    }

    public function apply_adjustment(
        string $gateway,
        string $transaction_external_id,
        string $adjustment_external_id,
        string $type,
        Money $amount,
        ?WebhookClaim $claim = null,
        string $amount_semantics = 'incremental'
    ): bool {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            $transaction = $this->transactions->find_for_update($gateway, $transaction_external_id);
            if (
                !is_object($transaction)
                || strtoupper((string) $transaction->currency) !== $amount->currency()
                || $amount->minor_units() <= 0
            ) {
                throw new \DomainException('Adjustment does not match payment.');
            }
            $applied_amount = $amount;
            if ($amount_semantics === 'cumulative') {
                $existing_total = $this->adjustments->completed_sum((int) $transaction->id, $type);
                if ($amount->minor_units() < $existing_total) {
                    throw new \DomainException('Cumulative adjustment decreased.');
                }
                $delta = $amount->minor_units() - $existing_total;
                if ($delta === 0) {
                    $this->complete_claim($claim);
                    $wpdb->query('COMMIT');
                    return false;
                }
                $applied_amount = Money::from_minor($amount->currency(), $delta);
            } elseif ($amount_semantics !== 'incremental') {
                throw new \InvalidArgumentException('Invalid adjustment amount semantics.');
            }
            $applied = $this->adjustments->apply(
                (int) $transaction->id,
                $gateway,
                $adjustment_external_id,
                $type,
                $applied_amount
            );
            if ($applied) {
                $adjusted = $wpdb->get_var($wpdb->prepare(
                    "SELECT COALESCE(SUM(amount_minor),0) FROM {$wpdb->prefix}payslate_adjustments
                    WHERE transaction_id=%d AND state='completed' AND type IN ('refund','reversal')",
                    (int) $transaction->id
                ));
                $adjusted_minor = is_numeric($adjusted) ? (int) $adjusted : 0;
                if ($adjusted_minor > (int) $transaction->amount_minor) {
                    throw new \DomainException('Adjustment exceeds payment.');
                }
                $transaction_state = $type === 'dispute'
                    ? 'disputed'
                    : ($adjusted_minor === (int) $transaction->amount_minor ? 'refunded' : 'partially_refunded');
                $wpdb->update(
                    "{$wpdb->prefix}payslate_transactions",
                    ['state' => $transaction_state, 'updated_at' => current_time('mysql', true)],
                    ['id' => (int) $transaction->id]
                );
                $invoice_id = (int) $transaction->invoice_id;
                $due_minor = $this->invoice_due_minor($invoice_id, $amount->currency());
                $wpdb->update(
                    "{$wpdb->prefix}payslate_invoices",
                    ['status' => $due_minor <= 0 ? 'paid' : 'partial', 'updated_at' => current_time('mysql', true)],
                    ['id' => $invoice_id]
                );
                $wpdb->insert(
                    "{$wpdb->prefix}payslate_activity_log",
                    [
                        'invoice_id' => $invoice_id,
                        'action'     => $type . '_received',
                        'details'    => wp_json_encode(['adjustment_id' => $adjustment_external_id]),
                        'created_at' => current_time('mysql', true),
                    ]
                );
            }
            $this->complete_claim($claim);
            if ($wpdb->last_error !== '') {
                throw new \RuntimeException('Unable to commit adjustment state.');
            }
            $wpdb->query('COMMIT');
            return $applied;
        } catch (\Throwable $throwable) {
            $wpdb->query('ROLLBACK');
            throw $throwable;
        }
    }

    private function complete_claim(?WebhookClaim $claim): void
    {
        if ($claim === null) {
            return;
        }
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}payslate_webhook_events",
            [
                'state'        => 'processed',
                'processed_at' => current_time('mysql', true),
                'lease_owner'  => null,
                'lease_until'  => null,
            ],
            ['id' => $claim->id, 'lease_owner' => $claim->owner]
        );
    }

    private function invoice_due_minor(int $invoice_id, string $currency): int
    {
        global $wpdb;
        $total_value = $wpdb->get_var($wpdb->prepare(
            "SELECT ROUND(COALESCE(SUM((quantity*unit_price)-discount+(((quantity*unit_price)-discount)*tax_rate/100)),0),2)
            FROM {$wpdb->prefix}payslate_line_items WHERE invoice_id=%d",
            $invoice_id
        ));
        $paid_value = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_minor),0) FROM {$wpdb->prefix}payslate_transactions
            WHERE invoice_id=%d AND currency=%s
            AND state IN ('completed','partially_refunded','refunded','disputed')",
            $invoice_id,
            $currency
        ));
        $adjusted_value = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(a.amount_minor),0) FROM {$wpdb->prefix}payslate_adjustments a
            INNER JOIN {$wpdb->prefix}payslate_transactions t ON t.id=a.transaction_id
            WHERE t.invoice_id=%d AND a.state='completed' AND a.type IN ('refund','reversal')",
            $invoice_id
        ));
        $total_decimal = is_scalar($total_value) ? (string) $total_value : '0';
        if (CurrencyCatalog::exponent($currency) === 0) {
            $total_decimal = strstr($total_decimal, '.', true) ?: $total_decimal;
        }
        $total_minor = Money::from_decimal($currency, $total_decimal)->minor_units();
        $paid_minor  = is_numeric($paid_value) ? (int) $paid_value : 0;
        $adjusted    = is_numeric($adjusted_value) ? (int) $adjusted_value : 0;
        return $total_minor - ($paid_minor - $adjusted);
    }
}
