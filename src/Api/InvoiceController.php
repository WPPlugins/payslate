<?php

declare(strict_types=1);

namespace PaySlate\Api;

use PaySlate\Math;
use PaySlate\Payment\AdjustmentRepository;
use PaySlate\Payment\EmailOutbox;
use PaySlate\Payment\InvoicePaymentService;
use PaySlate\Payment\LedgerService;
use PaySlate\Payment\Money;
use PaySlate\Payment\TransactionRepository;
use PaySlate\Model\Invoice;
use PaySlate\Service\ClientRepository;
use PaySlate\Service\EmailNotifier;
use PaySlate\Service\InvoiceRepository;
use PaySlate\Service\InvoiceTotals;
use PaySlate\Service\NumberGenerator;
use PaySlate\Service\StripeCheckout;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class InvoiceController
{
    public const MONEY_PATTERN = '^\d{1,10}(\.\d{1,2})?$';
    /** @var InvoiceRepository */
    private $repository;

    /** @var NumberGenerator */
    private $number_gen;

    /** @var EmailNotifier */
    private $notifier;

    /** @var InvoiceTotals */
    private $totals;

    /** @var ClientRepository */
    private $clients;

    /**
     * Every payment goes through the ledger, so this is on the path of most
     * routes here. It is injected rather than built inline so a test can
     * exercise those routes without a database.
     *
     * @var InvoicePaymentService
     */
    private $payments;

    public function __construct(
        InvoiceRepository $repository,
        NumberGenerator $number_gen,
        StripeCheckout $stripe,
        EmailNotifier $notifier,
        ClientRepository $clients,
        ?InvoicePaymentService $payments = null
    ) {
        // Reaching the gateway and writing payments both belong to the ledger
        // now, so this controller does neither itself.
        unset($stripe);
        $this->repository = $repository;
        $this->number_gen = $number_gen;
        $this->notifier   = $notifier;
        $this->totals     = new InvoiceTotals($repository);
        $this->clients    = $clients;
        $this->payments   = $payments ?? new InvoicePaymentService();

        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void
    {
        $ns = 'payslate/v1';
        $perm = static function (): bool {
            return current_user_can('manage_payslate');
        };

        register_rest_route($ns, '/invoices', [
            'methods'             => 'GET',
            'callback'            => [$this, 'list_invoices'],
            'permission_callback' => $perm,
            'args'                => [
                'status'    => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => ''],
                'client_id' => ['type' => 'integer', 'default' => 0],
                'search'    => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => ''],
                'page'      => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
                'per_page'  => ['type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100],
                'orderby'   => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'created_at'],
                'order'     => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'DESC'],
            ],
        ]);

        register_rest_route($ns, '/invoices/stats', [
            'methods'             => 'GET',
            'callback'            => [$this, 'get_stats'],
            'permission_callback' => $perm,
        ]);

        register_rest_route($ns, '/invoices/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'get_invoice'],
                'permission_callback' => $perm,
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [$this, 'update_invoice'],
                'permission_callback' => $perm,
                'args'                => $this->invoice_args(false),
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [$this, 'delete_invoice'],
                'permission_callback' => $perm,
            ],
        ]);

        register_rest_route($ns, '/invoices', [
            'methods'             => 'POST',
            'callback'            => [$this, 'create_invoice'],
            'permission_callback' => $perm,
            'args'                => $this->invoice_args(true),
        ]);

        register_rest_route($ns, '/invoices/(?P<id>\d+)/send', [
            'methods'             => 'POST',
            'callback'            => [$this, 'send_invoice'],
            'permission_callback' => $perm,
        ]);

        register_rest_route($ns, '/invoices/(?P<id>\d+)/cancel', [
            'methods'             => 'POST',
            'callback'            => [$this, 'cancel_invoice'],
            'permission_callback' => $perm,
        ]);

        register_rest_route($ns, '/invoices/(?P<id>\d+)/payment', [
            'methods'             => 'POST',
            'callback'            => [$this, 'record_payment'],
            'permission_callback' => $perm,
            'args'                => [
                'amount' => ['type' => 'string', 'required' => true, 'pattern' => self::MONEY_PATTERN],
                'note'   => ['type' => 'string'],
            ],
        ]);
    }

    public function list_invoices(\WP_REST_Request $request): \WP_REST_Response
    {
        $filters = array_filter([
            'status'    => $request->get_param('status'),
            'client_id' => $request->get_param('client_id'),
            'search'    => $request->get_param('search'),
            'orderby'   => $request->get_param('orderby'),
            'order'     => $request->get_param('order'),
        ]);

        $page     = (int) $request->get_param('page');
        $per_page = (int) $request->get_param('per_page');

        $items = $this->repository->list_invoices($filters, $page, $per_page);
        $total = $this->repository->count($filters);

        // Batch-fetch payment counts and client invoice counts for this page.
        $payment_counts       = [];
        $client_invoice_counts = [];
        $invoice_ids = array_map(fn($r) => (int) $r->id, $items);
        $client_ids  = array_values(array_unique(array_filter(array_map(fn($r) => (int) $r->client_id, $items))));
        $invoice_totals = $this->totals->for_invoices($invoice_ids);

        if (!empty($invoice_ids)) {
            global $wpdb;
            $prefix       = $wpdb->prefix;
            $placeholders = implode(',', array_fill(0, count($invoice_ids), '%d'));
            $pay_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT invoice_id, COUNT(*) AS cnt FROM {$prefix}payslate_payments WHERE invoice_id IN ({$placeholders}) AND status = 'completed' GROUP BY invoice_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table name and dynamically generated integer placeholders.
                    ...$invoice_ids
                )
            );
            foreach ($pay_rows as $pr) {
                $payment_counts[(int) $pr->invoice_id] = (int) $pr->cnt;
            }
        }

        if (!empty($client_ids)) {
            global $wpdb;
            $prefix       = $wpdb->prefix;
            $placeholders = implode(',', array_fill(0, count($client_ids), '%d'));
            $inv_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT client_id, COUNT(*) AS cnt FROM {$prefix}payslate_invoices WHERE client_id IN ({$placeholders}) GROUP BY client_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table name and dynamically generated integer placeholders.
                    ...$client_ids
                )
            );
            foreach ($inv_rows as $ir) {
                $client_invoice_counts[(int) $ir->client_id] = (int) $ir->cnt;
            }
        }

        $data = [];
        foreach ($items as $row) {
            $totals       = $invoice_totals[(int) $row->id];
            $total_amount = Math::add($totals['subtotal'], $totals['tax']);

            $client_name = '';
            if (!empty($row->client_id)) {
                $client_name = $this->clients->display_name((int) $row->client_id);
            }

            $data[] = [
                'id'             => (int) $row->id,
                'invoice_number' => $row->invoice_number,
                'client_id'      => (int) $row->client_id,
                'client_name'    => $client_name,
                'status'         => $row->status,
                'currency'       => $row->currency,
                'total'          => $total_amount,
                'amount_paid'    => $totals['paid'],
                'amount_due'     => $totals['due'],
                'due_date'       => $row->due_date,
                'issued_date'    => $row->issued_date,
                'created_at'            => $row->created_at,
                'payment_count'         => $payment_counts[(int) $row->id] ?? 0,
                'client_invoice_count'  => $client_invoice_counts[(int) $row->client_id] ?? 0,
            ];
        }

        return new \WP_REST_Response([
            'items' => $data,
            'total' => $total,
            'pages' => (int) ceil($total / $per_page),
        ]);
    }

    public function get_invoice(\WP_REST_Request $request): \WP_REST_Response
    {
        $id  = (int) $request->get_param('id');
        $row = $this->repository->find($id);

        if ($row === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Invoice not found.', 'payslate')], 404);
        }

        $invoice = Invoice::from_row($row);
        $client_name = '';
        if ($invoice->client_id > 0) {
            $client_name = $this->clients->display_name($invoice->client_id);
        }

        return new \WP_REST_Response([
            'id'              => $invoice->id,
            'invoice_number'  => $invoice->invoice_number,
            'client_id'       => $invoice->client_id,
            'client_name'     => $client_name,
            'status'          => $invoice->status,
            'currency'        => $invoice->currency,
            'issued_date'     => $invoice->issued_date,
            'due_date'        => $invoice->due_date,
            'notes'           => $invoice->notes,
            'deposit_type'    => $invoice->deposit_type,
            'deposit_amount'  => $invoice->deposit_amount,
            'public_token'    => $invoice->public_token,
            'sent_at'         => $invoice->sent_at,
            'viewed_at'       => $invoice->viewed_at,
            'total'           => $invoice->total(),
            'amount_paid'     => $invoice->amount_paid(),
            'amount_due'      => $invoice->amount_due(),
            'public_url'      => $invoice->public_url(),
            'line_items'      => array_map(static function (object $item): array {
                return [
                    'id'          => (int) $item->id,
                    'description' => $item->description,
                    'quantity'    => $item->quantity,
                    'unit_price'  => $item->unit_price,
                    'discount'    => $item->discount,
                    'tax_rate'    => $item->tax_rate,
                ];
            }, $this->repository->get_line_items($id)),
            'payments'        => array_map(static function (object $p): array {
                return [
                    'id'              => (int) $p->id,
                    'amount'          => $p->amount,
                    'refunded_amount' => $p->refunded_amount,
                    'currency'        => $p->currency,
                    'method'          => $p->method,
                    'status'          => $p->status,
                    'note'            => $p->note,
                    'paid_at'         => $p->paid_at,
                ];
            }, $this->repository->get_payments($id)),
            'activity'        => array_map(static function (object $a): array {
                return [
                    'id'         => (int) $a->id,
                    'action'     => $a->action,
                    'actor'      => $a->actor ? (int) $a->actor : null,
                    'details'    => $a->details,
                    'created_at' => $a->created_at,
                ];
            }, $this->repository->get_activity($id)),
        ]);
    }

    public function create_invoice(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        $data = [
            'client_id'      => (int) ($body['client_id'] ?? 0),
            'issued_date'    => self::issue_date($body['issued_date'] ?? null),
            'due_date'       => sanitize_text_field($body['due_date'] ?? ''),
            'currency'       => sanitize_text_field($body['currency'] ?? get_option('payslate_default_currency', 'USD')),
            'notes'          => sanitize_textarea_field($body['notes'] ?? ''),
            'deposit_type'   => sanitize_text_field($body['deposit_type'] ?? ''),
            'deposit_amount' => sanitize_text_field($body['deposit_amount'] ?? ''),
            'status'         => 'draft',
            'invoice_number' => $this->number_gen->next(),
            'created_by'     => get_current_user_id(),
        ];

        $invoice_id = $this->repository->create($data);

        $line_items = $this->parse_line_items($body['line_items'] ?? []);
        $this->repository->save_line_items($invoice_id, $line_items);

        $this->repository->log_activity($invoice_id, 'created', get_current_user_id());

        return new \WP_REST_Response([
            'id'             => $invoice_id,
            'invoice_number' => $data['invoice_number'],
        ], 201);
    }

    public function update_invoice(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $row  = $this->repository->find($id);

        if ($row === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Invoice not found.', 'payslate')], 404);
        }

        $body = $request->get_json_params();
        if (
            $this->payments->has_financial_state($id)
            && (
                isset($body['currency'])
                || isset($body['deposit_type'])
                || isset($body['deposit_amount'])
                || isset($body['line_items'])
            )
        ) {
            return new \WP_REST_Response(['code' => 'financial_fields_locked'], 409);
        }

        $data = [
            'client_id'      => (int) ($body['client_id'] ?? $row->client_id),
            'issued_date'    => self::issue_date($body['issued_date'] ?? $row->issued_date ?? null),
            'due_date'       => sanitize_text_field($body['due_date'] ?? $row->due_date ?? ''),
            'currency'       => sanitize_text_field($body['currency'] ?? $row->currency),
            'notes'          => sanitize_textarea_field($body['notes'] ?? $row->notes ?? ''),
            'deposit_type'   => sanitize_text_field($body['deposit_type'] ?? $row->deposit_type ?? ''),
            'deposit_amount' => sanitize_text_field($body['deposit_amount'] ?? $row->deposit_amount ?? ''),
        ];

        $this->repository->update($id, $data);

        if (isset($body['line_items'])) {
            $line_items = $this->parse_line_items($body['line_items']);
            $this->repository->save_line_items($id, $line_items);
        }

        $this->repository->log_activity($id, 'saved', get_current_user_id());

        return new \WP_REST_Response(['id' => $id, 'updated' => true]);
    }

    public function delete_invoice(\WP_REST_Request $request): \WP_REST_Response
    {
        $id  = (int) $request->get_param('id');
        $row = $this->repository->find($id);

        if ($row === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Invoice not found.', 'payslate')], 404);
        }
        if ($this->payments->has_financial_state($id)) {
            return new \WP_REST_Response(['code' => 'financial_history_exists'], 409);
        }

        $this->repository->delete($id);

        return new \WP_REST_Response(['deleted' => true]);
    }

    public function send_invoice(\WP_REST_Request $request): \WP_REST_Response
    {
        $id      = (int) $request->get_param('id');
        $invoice = $this->repository->find($id);

        if ($invoice === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Invoice not found.', 'payslate')], 404);
        }

        $subtotal = $this->repository->subtotal($id);
        $tax      = $this->repository->tax_total($id);
        $total    = Math::add($subtotal, $tax);

        if (Math::comp($total, '0') <= 0) {
            $this->repository->update($id, [
                'status'  => 'paid',
                'sent_at' => current_time('mysql', true),
            ]);
            $this->repository->log_activity($id, 'auto_paid_zero_total', get_current_user_id());
            $sent = $this->notifier->send_invoice($invoice);

            return $sent
                ? new \WP_REST_Response(['sent' => true, 'status' => 'paid'])
                : $this->email_delivery_failure('paid');
        }

        // The invoice is pinned to the gateway it will be paid on before the
        // customer ever sees it, so a later settings change cannot strand it.
        $gateway = get_option('payslate_payment_gateway', 'stripe');
        $gateway_id = is_scalar($gateway) ? (string) $gateway : 'stripe';
        if (!$this->payments->pin_gateway($id, $gateway_id)) {
            return new \WP_REST_Response(['code' => 'gateway_assignment_failed'], 409);
        }

        $sent = $this->notifier->send_invoice($invoice);
        if ($sent) {
            $this->repository->update($id, [
                'status'  => 'sent',
                'sent_at' => current_time('mysql', true),
            ]);
            $this->repository->log_activity($id, 'sent', get_current_user_id());
        }

        if (!$sent) {
            $this->repository->update($id, [
                'status'  => 'sent',
                'sent_at' => current_time('mysql', true),
            ]);
            $this->repository->log_activity($id, 'email_delivery_failed', get_current_user_id());

            return $this->email_delivery_failure('sent');
        }

        return new \WP_REST_Response(['sent' => true, 'status' => 'sent']);
    }

    private function email_delivery_failure(string $status): \WP_REST_Response
    {
        return new \WP_REST_Response([
            'code'    => 'invoice_email_delivery_failed',
            'message' => __(
                'The invoice was saved, but the email could not be sent. Check your site email delivery settings and try again.',
                'payslate'
            ),
            'sent'           => false,
            'status'         => $status,
            'invoice_status' => $status,
        ], 422);
    }

    /** Cancel an invoice and cancel recent Stripe checkout resources. */
    public function cancel_invoice(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $invoice = $this->repository->find($id);

        if ($invoice === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Invoice not found.', 'payslate')], 404);
        }

        // Cancelling reaches through to the gateway to void anything still
        // open, so the reply reports whether every attempt actually died.
        $result = $this->payments->cancel_attempts($id);
        $status = $result['failed'] === 0 ? 'cancelled' : 'cancel_pending';
        $this->repository->update($id, ['status' => $status]);
        $this->repository->log_activity($id, $status, get_current_user_id());
        return new \WP_REST_Response([
            'cancelled' => $result['failed'] === 0,
            'status'    => $status,
            'attempts'  => $result,
        ], $result['failed'] === 0 ? 200 : 409);
    }

    public function record_payment(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $invoice = $this->repository->find($id);

        if ($invoice === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Invoice not found.', 'payslate')], 404);
        }

        $body   = $request->get_json_params();
        $amount = sanitize_text_field($body['amount'] ?? '0.00');
        $note   = sanitize_text_field($body['note'] ?? '');

        if (Math::comp($amount, '0') <= 0) {
            return new \WP_REST_Response(['code' => 'invalid_amount', 'message' => __('Amount must be greater than zero.', 'payslate')], 400);
        }

        try {
            $currency = property_exists($invoice, 'currency') ? (string) $invoice->currency : 'USD';
            $money = Money::from_decimal($currency, $amount);
            $result = (new LedgerService(
                new TransactionRepository(),
                new AdjustmentRepository(),
                new EmailOutbox()
            ))->apply_payment(
                $id,
                null,
                'manual',
                'manual-' . wp_generate_uuid4(),
                $money
            );
            return new \WP_REST_Response([
                'recorded'   => $result->applied,
                'new_status' => $result->invoice_status,
            ]);
        } catch (\InvalidArgumentException $exception) {
            return new \WP_REST_Response(['code' => 'invalid_amount'], 400);
        }
    }

    public function get_stats(\WP_REST_Request $request): \WP_REST_Response
    {
        return new \WP_REST_Response($this->totals->stats());
    }

    private function parse_line_items(array $items): array
    {
        $parsed = [];
        foreach ($items as $item) {
            if (empty($item['description'])) {
                continue;
            }
            $parsed[] = [
                'description' => sanitize_text_field($item['description']),
                'quantity'    => sanitize_text_field($item['quantity'] ?? '1.00'),
                'unit_price'  => sanitize_text_field($item['unit_price'] ?? '0.00'),
                'discount'    => sanitize_text_field($item['discount'] ?? '0.00'),
                'tax_rate'    => sanitize_text_field($item['tax_rate'] ?? '0.00'),
            ];
        }
        return $parsed;
    }

    /**
     * A real calendar date for the invoice, defaulting to today.
     *
     * An empty string reaches MariaDB as 0000-00-00, which is truthy in PHP
     * and formats as "November 30, -0001" on the invoice the customer opens.
     * Every invoice has an issue date, so an omitted one is today rather than
     * a value that cannot be rendered.
     *
     * @param mixed $value
     */
    private static function issue_date($value): string
    {
        $date = is_scalar($value) ? sanitize_text_field((string) $value) : '';
        if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $date) === 1) {
            [$y, $m, $d] = array_map('intval', explode('-', $date));
            if (checkdate($m, $d, $y)) {
                return $date;
            }
        }
        return (string) current_time('Y-m-d');
    }

    /** @return array<string, array<string, mixed>> */
    private function invoice_args(bool $creating): array
    {
        $money = ['type' => 'string', 'pattern' => self::MONEY_PATTERN];
        return [
            'client_id'      => ['type' => 'integer', 'required' => $creating, 'minimum' => 1],
            'issued_date'    => ['type' => 'string'],
            'due_date'       => ['type' => 'string'],
            'currency'       => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
            'notes'          => ['type' => 'string'],
            'deposit_type'   => ['type' => 'string', 'enum' => ['', 'fixed', 'percent']],
            'deposit_amount' => $money,
            'line_items'     => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'properties' => [
                        'description' => ['type' => 'string'],
                        'quantity'    => $money,
                        'unit_price'  => $money,
                        'discount'    => $money,
                        'tax_rate'    => $money,
                    ],
                ],
            ],
        ];
    }
}
