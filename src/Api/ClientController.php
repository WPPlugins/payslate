<?php

declare(strict_types=1);

namespace PaySlate\Api;

use PaySlate\Model\Client;
use PaySlate\Service\ClientRepository;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class ClientController
{
    /** @var ClientRepository */
    private $repository;

    public function __construct(ClientRepository $repository)
    {
        $this->repository = $repository;
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void
    {
        $ns = 'payslate/v1';
        $perm = static function (): bool {
            return current_user_can('manage_payslate');
        };

        register_rest_route($ns, '/clients', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'list_clients'],
                'permission_callback' => $perm,
                'args'                => [
                    'search'   => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => ''],
                    'page'     => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
                    'per_page' => ['type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100],
                ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'create_client'],
                'permission_callback' => $perm,
                'args'                => $this->client_args(true),
            ],
        ]);

        register_rest_route($ns, '/clients/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'get_client'],
                'permission_callback' => $perm,
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [$this, 'update_client'],
                'permission_callback' => $perm,
                'args'                => $this->client_args(false),
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [$this, 'delete_client'],
                'permission_callback' => $perm,
            ],
        ]);

        register_rest_route($ns, '/wp-users', [
            'methods'             => 'GET',
            'callback'            => [$this, 'search_wp_users'],
            'permission_callback' => $perm,
            'args'                => [
                'search' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);
    }

    public function list_clients(\WP_REST_Request $request): \WP_REST_Response
    {
        $search   = $request->get_param('search');
        $page     = (int) $request->get_param('page');
        $per_page = (int) $request->get_param('per_page');

        $search_value = is_scalar($search) ? (string) $search : '';
        $clients      = $this->repository->list($search_value, $page, $per_page);
        $client_ids   = array_map(static function (Client $client): int {
            return $client->id;
        }, $clients);

        $invoice_counts  = [];
        $payment_counts  = [];

        if (!empty($client_ids)) {
            global $wpdb;
            $prefix       = $wpdb->prefix;
            $placeholders = implode(',', array_fill(0, count($client_ids), '%d'));

            // Invoice count per client.
            $inv_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT client_id, COUNT(*) AS cnt FROM {$prefix}payslate_invoices WHERE client_id IN ({$placeholders}) GROUP BY client_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table name and dynamically generated integer placeholders.
                    ...$client_ids
                )
            );
            foreach ($inv_rows as $row) {
                $invoice_counts[(int) $row->client_id] = (int) $row->cnt;
            }

            // Completed payment count per client.
            $pay_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT i.client_id, COUNT(*) AS cnt FROM {$prefix}payslate_payments p JOIN {$prefix}payslate_invoices i ON p.invoice_id = i.id WHERE i.client_id IN ({$placeholders}) AND p.status = 'completed' GROUP BY i.client_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table names and dynamically generated integer placeholders.
                    ...$client_ids
                )
            );
            foreach ($pay_rows as $row) {
                $payment_counts[(int) $row->client_id] = (int) $row->cnt;
            }
        }

        $items = [];

        foreach ($clients as $client) {
            $items[] = [
                'id'            => $client->id,
                'name'          => $client->name,
                'company'       => $client->company,
                'email'         => $client->email,
                'phone'         => $client->phone,
                'invoice_count' => $invoice_counts[$client->id] ?? 0,
                'payment_count' => $payment_counts[$client->id] ?? 0,
            ];
        }

        $total = $this->repository->count($search_value);

        return new \WP_REST_Response([
            'items' => $items,
            'total' => $total,
            'pages' => (int) ceil($total / $per_page),
        ]);
    }

    public function get_client(\WP_REST_Request $request): \WP_REST_Response
    {
        $id     = (int) $request->get_param('id');
        $client = $this->repository->find($id);

        if ($client === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Client not found.', 'payslate')], 404);
        }

        global $wpdb;
        $invoice_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}payslate_invoices WHERE client_id = %d",
                $id
            )
        );

        return new \WP_REST_Response([
            'id'            => $client->id,
            'name'          => $client->name,
            'company'       => $client->company,
            'email'         => $client->email,
            'phone'         => $client->phone,
            'phones'        => $client->phones(),
            'names'         => $client->names(),
            'address_1'     => $client->address_1,
            'address_2'     => $client->address_2,
            'city'          => $client->city,
            'state'         => $client->state,
            'postal_code'   => $client->postal_code,
            'country'       => $client->country,
            'country_name'  => $client->country_name(),
            'tax_id'        => $client->tax_id,
            'invoice_count' => $invoice_count,
            'wp_user_id'    => $client->wp_user_id(),
        ]);
    }

    public function create_client(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        $title = sanitize_text_field($body['title'] ?? '');
        if (empty($title)) {
            return new \WP_REST_Response(['code' => 'missing_title', 'message' => __('Client name is required.', 'payslate')], 400);
        }

        $client_id = $this->repository->create($this->client_data($body, $title));
        if ($client_id <= 0) {
            return new \WP_REST_Response(['code' => 'create_failed', 'message' => __('Client could not be created.', 'payslate')], 500);
        }

        return new \WP_REST_Response(['id' => $client_id], 201);
    }

    public function update_client(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $client = $this->repository->find($id);
        if ($client === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Client not found.', 'payslate')], 404);
        }

        $body  = $request->get_json_params();
        $title = sanitize_text_field($body['title'] ?? '');

        $this->repository->update($id, $this->client_data($body, $title));

        return new \WP_REST_Response(['id' => $id, 'updated' => true]);
    }

    public function delete_client(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        if ($this->repository->find($id) === null) {
            return new \WP_REST_Response(['code' => 'not_found', 'message' => __('Client not found.', 'payslate')], 404);
        }

        try {
            $this->repository->delete($id);
        } catch (\DomainException $e) {
            return new \WP_REST_Response([
                'code'    => 'has_invoices',
                'message' => $e->getMessage(),
            ], 403);
        }

        return new \WP_REST_Response(['deleted' => true]);
    }

    public function search_wp_users(\WP_REST_Request $request): \WP_REST_Response
    {
        $search = $request->get_param('search');

        if (strlen($search) < 2) {
            return new \WP_REST_Response(['items' => []]);
        }

        $query = new \WP_User_Query([
            'search'         => '*' . $search . '*',
            'search_columns' => ['user_login', 'user_email', 'display_name'],
            'number'         => 10,
            'orderby'        => 'display_name',
            'order'          => 'ASC',
        ]);

        $items = [];
        foreach ($query->get_results() as $user) {
            $item = [
                'id'           => $user->ID,
                'display_name' => $user->display_name ?: $user->user_login,
                'email'        => $user->user_email,
                'company'      => '',
                'phone'        => '',
                'address_1'    => '',
                'address_2'    => '',
                'city'         => '',
                'state'        => '',
                'postal_code'  => '',
                'country'      => '',
            ];

            $billing_map = [
                'billing_company'   => 'company',
                'billing_phone'     => 'phone',
                'billing_address_1' => 'address_1',
                'billing_address_2' => 'address_2',
                'billing_city'      => 'city',
                'billing_state'     => 'state',
                'billing_postcode'  => 'postal_code',
                'billing_country'   => 'country',
            ];

            foreach ($billing_map as $meta_key => $field) {
                $val = get_user_meta($user->ID, $meta_key, true);
                if (is_string($val) && $val !== '') {
                    $item[$field] = $val;
                }
            }

            $billing_email = get_user_meta($user->ID, 'billing_email', true);
            if (is_string($billing_email) && $billing_email !== '') {
                $item['email'] = $billing_email;
            }

            $items[] = $item;
        }

        return new \WP_REST_Response(['items' => $items]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function client_data(array $body, string $title): array
    {
        $data = [];
        if ($title !== '') {
            $data['name'] = $title;
        }

        $text_fields = [
            'company', 'email', 'address_1', 'address_2', 'city', 'state',
            'postal_code', 'country', 'tax_id',
        ];

        foreach ($text_fields as $key) {
            if (isset($body[$key])) {
                $value      = $body[$key];
                $data[$key] = sanitize_text_field(is_scalar($value) ? (string) $value : '');
            }
        }

        $wp_user_id = $body['wp_user_id'] ?? null;
        if (is_scalar($wp_user_id) && absint($wp_user_id) > 0) {
            $data['wp_user_id'] = absint($wp_user_id);
        }

        if (isset($body['names']) && is_array($body['names'])) {
            $names = array_values(array_filter(array_map('sanitize_text_field', $body['names'])));
            $data['names'] = (string) wp_json_encode($names);
        }

        if (isset($body['phones']) && is_array($body['phones'])) {
            $phones = array_values(array_filter(array_map('sanitize_text_field', $body['phones'])));
            $data['phones'] = (string) wp_json_encode($phones);
            $data['phone']  = $phones[0] ?? '';
        }

        return $data;
    }

    /** @return array<string, array<string, mixed>> */
    private function client_args(bool $creating): array
    {
        $args = [
            'title'       => ['type' => 'string', 'required' => $creating],
            'company'     => ['type' => 'string'],
            'email'       => [
                'type'              => 'string',
                'validate_callback' => [self::class, 'valid_optional_email'],
            ],
            'address_1'   => ['type' => 'string'],
            'address_2'   => ['type' => 'string'],
            'city'        => ['type' => 'string'],
            'state'       => ['type' => 'string'],
            'postal_code' => ['type' => 'string'],
            'country'     => [
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'validate_callback' => static function ($value): bool {
                    return is_string($value) && ($value === '' || preg_match('/^[A-Z]{2}$/', $value) === 1);
                },
            ],
            'tax_id'      => ['type' => 'string'],
            'wp_user_id'  => ['type' => 'integer', 'minimum' => 1],
            'names'       => ['type' => 'array', 'items' => ['type' => 'string']],
            'phones'      => ['type' => 'array', 'items' => ['type' => 'string']],
        ];
        return $args;
    }

    /** @param mixed $value */
    public static function valid_optional_email($value): bool
    {
        return is_string($value) && ($value === '' || is_email($value) !== false);
    }
}
