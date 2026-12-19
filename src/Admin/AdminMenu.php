<?php

declare(strict_types=1);

namespace PaySlate\Admin;

use PaySlate\Support\AssetVersion;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class AdminMenu
{
    public function __construct()
    {
        add_action('admin_menu', [$this, 'register_menus']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_init', [$this, 'redirect_old_urls']);
        add_action('admin_notices', [$this, 'webhook_notice']);
    }

    /**
     * Warn when payment confirmations cannot reach the site.
     *
     * A blocked webhook is silent: the customer pays, the provider is refused
     * at the edge, and the invoice sits unpaid with nothing in any log the
     * site owner would think to read. This is deliberately not dismissible,
     * because money is being taken and not recorded, and it disappears by
     * itself as soon as the next check succeeds.
     */
    public function webhook_notice(): void
    {
        if (!current_user_can('manage_payslate')) {
            return;
        }
        $blocked = (new \PaySlate\Payment\WebhookReachability())->blocked();
        if ($blocked === []) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p><strong>%s</strong></p><p>%s</p><p>%s</p></div>',
            esc_html__('PaySlate cannot receive payment confirmations', 'payslate'),
            esc_html(
                sprintf(
                    /* translators: %s: comma separated list of payment provider names */
                    __('Requests from %s are being blocked before they reach PaySlate. Customers can still pay, but those invoices will not mark themselves as paid.', 'payslate'),
                    implode(', ', $blocked)
                )
            ),
            wp_kses(
                sprintf(
                    /* translators: %s: URL of the Site Health screen */
                    __('This is usually a firewall, security plugin or CDN blocking requests to /wp-json/. <a href="%s">Site Health</a> lists the exact addresses to allow.', 'payslate'),
                    esc_url(admin_url('site-health.php'))
                ),
                ['a' => ['href' => []]]
            )
        );
    }

    public function register_menus(): void
    {
        add_menu_page(
            __('PaySlate', 'payslate'),
            __('PaySlate', 'payslate'),
            'manage_payslate',
            'payslate',
            [$this, 'render_app'],
            'dashicons-money-alt',
            30
        );

        add_submenu_page(
            'payslate',
            __('Invoices', 'payslate'),
            __('Invoices', 'payslate'),
            'manage_payslate',
            'payslate',
            [$this, 'render_app']
        );

        add_submenu_page(
            'payslate',
            __('Clients', 'payslate'),
            __('Clients', 'payslate'),
            'manage_payslate',
            'payslate-clients',
            [$this, 'render_app']
        );

        add_submenu_page(
            'payslate',
            __('Settings', 'payslate'),
            __('Settings', 'payslate'),
            'manage_payslate',
            'payslate-settings',
            [$this, 'render_app']
        );

        add_submenu_page(
            'payslate',
            __('License', 'payslate'),
            __('License', 'payslate'),
            'manage_payslate',
            'payslate-license',
            [$this, 'render_app']
        );

        foreach ($this->extension_pages() as $slug => $label) {
            add_submenu_page(
                'payslate',
                $label,
                $label,
                'manage_payslate',
                $slug,
                [$this, 'render_app']
            );
        }
    }

    /**
     * Screens contributed by an add-on, as slug => label.
     *
     * An add-on registers the screens it actually backs, so PaySlate never
     * shows a menu entry for a feature this site does not have. A slug must
     * start with 'payslate-' and carry the route in its suffix.
     *
     * @return array<string, string>
     */
    private function extension_pages(): array
    {
        /** @var mixed $pages */
        $pages = apply_filters('payslate_admin_pages', []);
        if (!is_array($pages)) {
            return [];
        }

        $clean = [];
        foreach ($pages as $slug => $label) {
            if (
                !is_string($slug)
                || !is_string($label)
                || $label === ''
                || preg_match('/^payslate-[a-z][a-z0-9-]{0,31}$/', $slug) !== 1
            ) {
                continue;
            }
            $clean[$slug] = $label;
        }
        return $clean;
    }

    public function enqueue_assets(string $hook): void
    {
        if (strpos($hook, 'payslate') === false) {
            return;
        }

        $dist_dir = PAYSLATE_DIR . 'assets/dist/';
        $dist_url = PAYSLATE_URL . 'assets/dist/';

        $css_file = $dist_dir . 'payslate-admin.css';
        $js_file  = $dist_dir . 'payslate-admin.js';
        if (!is_file($css_file) || !is_file($js_file)) {
            return;
        }

        wp_enqueue_style(
            'payslate-admin',
            $dist_url . 'payslate-admin.css',
            [],
            AssetVersion::from_file($css_file, PAYSLATE_VERSION)
        );

        wp_enqueue_script(
            'payslate-admin',
            $dist_url . 'payslate-admin.js',
            [],
            AssetVersion::from_file($js_file, PAYSLATE_VERSION),
            true
        );

        $inline_css = '#wpcontent { padding-left: 0; } #wpbody-content > .wrap { margin: 0; padding: 0; max-width: none; }';
        wp_add_inline_style('payslate-admin', $inline_css);

        $config = wp_json_encode([
            'restUrl'  => rest_url('payslate/v1/'),
            'nonce'    => wp_create_nonce('wp_rest'),
            'currency' => get_option('payslate_default_currency', 'USD'),
            'version'  => PAYSLATE_VERSION,
        ]);
        wp_add_inline_script('payslate-admin', "window.payslateConfig={$config};", 'before');
    }

    public function render_app(): void
    {
        echo '<div class="wrap"><div id="payslate-app"></div></div>';
    }

    public function redirect_old_urls(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only admin routing parameters do not mutate state.
        if (!isset($_GET['page'])) {
            return;
        }

        $redirects = [
            'payslate-new'      => 'payslate#/invoices/new',
            'payslate-clients'  => 'payslate#/clients',
            'payslate-settings' => 'payslate#/settings',
            'payslate-license'  => 'payslate#/license',
        ];

        // An add-on screen routes by its own slug, so it needs no separate map.
        foreach (array_keys($this->extension_pages()) as $slug) {
            $redirects[$slug] = 'payslate#/' . substr($slug, strlen('payslate-'));
        }

        $page = sanitize_text_field(wp_unslash($_GET['page']));

        if (isset($redirects[$page])) {
            $target = $redirects[$page];
            if ($page === 'payslate-new' && !empty($_GET['id'])) {
                $target = 'payslate#/invoices/' . (int) $_GET['id'];
            }
            wp_safe_redirect(admin_url('admin.php?page=' . $target));
            exit;
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }
}
