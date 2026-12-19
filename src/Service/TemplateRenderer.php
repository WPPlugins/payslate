<?php

declare(strict_types=1);

namespace PaySlate\Service;

use PaySlate\Payment\PaymentKernel;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class TemplateRenderer
{
    /** @var InvoiceRepository */
    private $repository;
    /** @var string[] */
    private array $payment_script_handles = ['payslate-public-invoice'];

    public function __construct(
        InvoiceRepository $repository
    ) {
        $this->repository = $repository;
    }

    public function register(): void
    {
        add_action('init', [$this, 'add_rewrite_rule']);
        add_filter('query_vars', [$this, 'add_query_var']);
        add_action('template_redirect', [$this, 'handle_request']);
    }

    public function add_rewrite_rule(): void
    {
        add_rewrite_rule(
            'invoice/([a-zA-Z0-9]{32})/?$',
            'index.php?payslate_invoice_token=$matches[1]',
            'top'
        );
    }

    public function add_query_var(array $vars): array
    {
        $vars[] = 'payslate_invoice_token';
        return $vars;
    }

    public function handle_request(): void
    {
        $token = get_query_var('payslate_invoice_token');
        if (empty($token)) {
            return;
        }

        $invoice = $this->repository->find_by_token($token);

        if ($invoice === null) {
            wp_die(
                esc_html__('Invoice not found.', 'payslate'),
                '',
                ['response' => 404]
            );
        }

        if ($invoice->status === 'sent' && $invoice->viewed_at === null) {
            $this->repository->update((int) $invoice->id, [
                'status'    => 'viewed',
                'viewed_at' => current_time('mysql', true),
            ]);
            $this->repository->log_activity((int) $invoice->id, 'viewed');
            $invoice->status    = 'viewed';
            $invoice->viewed_at = current_time('mysql', true);
        }

        header('X-Robots-Tag: noindex');
        header('Cache-Control: no-store');

        $payslate_payment_context = $this->register_invoice_assets($invoice);
        add_filter('script_loader_tag', [$this, 'add_cfasync_attr'], 10, 2);

        $template = PAYSLATE_DIR . 'templates/invoice-public.php';
        $template = apply_filters('payslate_invoice_public_template', $template, $invoice);

        $theme_template = locate_template('payslate/invoice-public.php');
        if (!empty($theme_template)) {
            $template = $theme_template;
        }

        $repo = $this->repository;
        include $template;
        exit;
    }

    /** @return array<string, mixed> */
    private function register_invoice_assets(object $invoice): array
    {
        $version = defined('PAYSLATE_VERSION') ? (string) constant('PAYSLATE_VERSION') : null;

        wp_register_style('payslate-public-invoice', PAYSLATE_URL . 'assets/css/public-invoice.css', [], $version);
        $accent = get_option('payslate_accent_color', InvoiceBranding::DEFAULT_ACCENT);
        $accent = is_string($accent) ? $accent : InvoiceBranding::DEFAULT_ACCENT;
        wp_add_inline_style('payslate-public-invoice', InvoiceBranding::root_variables($accent));

        $configured = get_option('payslate_payment_gateway', 'stripe');
        $configured = is_string($configured) ? $configured : 'stripe';
        $pinned = property_exists($invoice, 'gateway_id') && is_string($invoice->gateway_id)
            ? $invoice->gateway_id
            : '';
        $gateway = $pinned !== '' ? $pinned : $configured;
        $kernel = PaymentKernel::instance();
        $provider = $kernel->gateways()->get($gateway);
        $asset = $kernel->adapters()->get($gateway);
        $sdk_handle = '';
        if ($provider !== null && $asset !== null) {
            wp_register_script(
                $asset->handle,
                $asset->url,
                $asset->dependencies,
                $asset->version,
                true
            );
            $sdk_handle = $asset->handle;
            $this->payment_script_handles[] = $asset->handle;
        }

        // The app script depends on the SDK so wp_print_scripts prints the SDK first.
        $dependencies = $sdk_handle !== '' ? [$sdk_handle] : [];
        wp_register_script('payslate-public-invoice', PAYSLATE_URL . 'assets/js/public-invoice.js', $dependencies, $version, true);
        return [
            'gateway'         => $gateway,
            'capabilities'    => $provider !== null ? $provider->capabilities()->response() : null,
            'provider_status' => $provider !== null ? $provider->status()->value() : 'unavailable',
            'adapter_handle'  => $sdk_handle,
        ];
    }

    /**
     * Keep Cloudflare Rocket Loader from deferring the payment SDKs and the
     * invoice script, matching the previous hardcoded data-cfasync attribute.
     */
    public function add_cfasync_attr(string $tag, string $handle): string
    {
        if (in_array($handle, $this->payment_script_handles, true) && strpos($tag, 'data-cfasync') === false) {
            $tag = str_replace('<script ', '<script data-cfasync="false" ', $tag);
        }
        return $tag;
    }
}
