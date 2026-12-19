<?php

declare(strict_types=1);

namespace PaySlate\Admin;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
/**
 * PaySlate's own links on the plugins screen.
 *
 * This is the one place to edit when a destination is built. A link with an
 * empty URL is skipped, so an entry can be declared here before its page
 * exists without ever showing anyone a dead link.
 *
 * PaySlate Pro declares its own set the same way and shares the renderer.
 */
final class RowLinks
{
    /** The PaySlate settings screen, inside wp-admin. */
    private const SETTINGS_PATH = 'admin.php?page=payslate#/settings';

    private const DOCS_URL = 'https://payslate.app/docs';

    private const SUPPORT_URL = '';

    /**
     * Build the links when the screen is built, not when the plugin loads.
     *
     * The labels are translated, and calling __() before init triggers
     * WordPress 6.7's just-in-time textdomain notice. That notice is printed
     * output, which then breaks every later header() call on the page.
     */
    public static function register(): void
    {
        add_action('admin_init', static function (): void {
            new self();
        });
    }

    public function __construct()
    {
        new PluginRowLinks(plugin_basename(PAYSLATE_FILE), $this->actions(), $this->meta());
    }

    /** @return array<int, PluginLink> */
    public function actions(): array
    {
        return [
            new PluginLink(
                __('Settings', 'payslate'),
                admin_url(self::SETTINGS_PATH),
                __('View PaySlate settings', 'payslate')
            ),
        ];
    }

    /** @return array<int, PluginLink> */
    public function meta(): array
    {
        return [
            new PluginLink(
                __('Docs', 'payslate'),
                self::DOCS_URL,
                __('View PaySlate documentation', 'payslate')
            ),
            new PluginLink(
                __('Support', 'payslate'),
                self::SUPPORT_URL,
                __('Visit PaySlate support', 'payslate')
            ),
        ];
    }
}
