<?php

declare(strict_types=1);

namespace PaySlate\Sync;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.

/**
 * Keep PaySlate current without anyone having to remember.
 *
 * WordPress already updates plugins it hosts, but only when the site owner has
 * switched it on for that plugin. Asking here and answering the core filter is
 * stronger than the per-plugin toggle: `should_update()` reads the stored
 * preference first and then hands the decision to `auto_update_plugin`, so
 * this has the last word.
 *
 * What it cannot do is override a site that has turned background updates off
 * outright. Those checks run before the filter is ever reached, so the honest
 * thing is to detect them and say so rather than show a switch that does
 * nothing.
 */
final class SelfSync
{
    public const OPTION = 'payslate_auto_update';

    /** Our own sweep, because core's only fires from a real cron pass. */
    public const HOOK = 'payslate_self_recovery_sync';

    /** What the last sweep did, so the operator is not guessing. */
    public const RESULT_OPTION = 'payslate_self_recovery_last';

    /** Consecutive failures, so a broken update is not retried forever. */
    public const FAILURES_OPTION = 'payslate_self_recovery_failures';

    /** Stop trying after this many failures in a row. */
    private const QUARANTINE_AFTER = 3;

    public static function register(): void
    {
        add_filter('auto_update_plugin', [self::class, 'decide'], 10, 2);
        add_action(self::HOOK, [self::class, 'run']);

        if (self::enabled() && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'twicedaily', self::HOOK);
        }
    }

    /**
     * Install a waiting update now.
     *
     * Answering core's filter marks the plugin as wanting updates, but core
     * only acts on that from inside a cron pass: wp_version_check() fires
     * wp_maybe_auto_update only when $doing_cron is true. A site with cron
     * disabled, broken, or simply too quiet would sit marked and never update.
     * This closes that gap for this plugin and touches no other.
     */
    public static function run(): void
    {
        if (!self::enabled() || self::blocked_reason() !== '') {
            return;
        }
        // An update that keeps failing is not going to start working on the
        // next pass, and retrying it forever risks leaving the site in pieces.
        if (self::quarantined()) {
            return;
        }
        // Core is already doing it; stay out of the way.
        if (doing_action('wp_maybe_auto_update')) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        $basename = self::basename();

        // One updater at a time, site wide. Core uses the same lock, so this
        // will not run alongside core's own pass.
        if (!\WP_Upgrader::create_lock('auto_updater', 3600)) {
            return;
        }

        try {
            wp_update_plugins();
            $updates = get_site_transient('update_plugins');
            if (!is_object($updates) || !isset($updates->response[$basename])) {
                self::record('nothing to do');
                return;
            }

            $target = (string) ($updates->response[$basename]->new_version ?? '');
            $before = self::installed_version();

            // Upgrading can leave the plugin deactivated. Remember how the
            // site had it, so an update never silently switches PaySlate off.
            $activation = self::activation_snapshot();

            $skin = new \Automatic_Upgrader_Skin();
            $upgrader = new \Plugin_Upgrader($skin);
            $upgrader->maintenance_mode(true);
            $result = $upgrader->upgrade($basename, ['clear_update_cache' => false]);
            $upgrader->maintenance_mode(false);

            if ($result !== true) {
                $why = is_wp_error($result) ? $result->get_error_message() : 'upgrade did not complete';
                self::restore_activation($activation);
                self::fail('failed: ' . $why);
                return;
            }

            if (!self::restore_activation($activation)) {
                self::fail('failed: PaySlate was left deactivated');
                return;
            }

            // Believe the files, not the return value.
            $after = self::installed_version();
            if ($target !== '' && $after !== $target) {
                self::fail('failed: expected ' . $target . ' but found ' . $after);
                return;
            }

            wp_clean_plugins_cache();
            update_option(self::FAILURES_OPTION, 0, false);
            self::record('updated ' . $before . ' to ' . $after);
        } catch (\Throwable $throwable) {
            self::fail('failed: ' . $throwable->getMessage());
        } finally {
            \WP_Upgrader::release_lock('auto_updater');
        }
    }

    public static function quarantined(): bool
    {
        $failures = get_option(self::FAILURES_OPTION, 0);
        return (is_numeric($failures) ? (int) $failures : 0) >= self::QUARANTINE_AFTER;
    }

    private static function fail(string $outcome): void
    {
        $failures = get_option(self::FAILURES_OPTION, 0);
        $failures = (is_numeric($failures) ? (int) $failures : 0) + 1;
        update_option(self::FAILURES_OPTION, $failures, false);
        $note = $failures >= self::QUARANTINE_AFTER
            ? ' (stopping after ' . $failures . ' attempts)'
            : '';
        self::record($outcome . $note);
    }

    private static function installed_version(): string
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $file = WP_PLUGIN_DIR . '/' . self::basename();
        if (!is_readable($file)) {
            return '';
        }
        $data = get_plugin_data($file, false, false);
        return (string) $data['Version'];
    }

    /**
     * How the site had PaySlate switched on, before anything moves.
     *
     * @return array{local: bool, index: int, network: bool, network_time: int}
     */
    private static function activation_snapshot(): array
    {
        $basename = self::basename();
        $local = get_option('active_plugins', []);
        $local = is_array($local) ? array_values(array_filter($local, 'is_string')) : [];
        $index = array_search($basename, $local, true);
        $network = is_multisite() ? get_site_option('active_sitewide_plugins', []) : [];
        $network = is_array($network) ? $network : [];

        return [
            'local'        => $index !== false,
            'index'        => $index === false ? 0 : (int) $index,
            'network'      => isset($network[$basename]),
            'network_time' => isset($network[$basename]) && is_numeric($network[$basename])
                ? (int) $network[$basename]
                : 0,
        ];
    }

    /**
     * Put it back exactly as it was, in the same position in the load order.
     *
     * @param array{local: bool, index: int, network: bool, network_time: int} $activation
     */
    private static function restore_activation(array $activation): bool
    {
        $basename = self::basename();
        $local = get_option('active_plugins', []);
        $local = is_array($local) ? array_values(array_filter($local, 'is_string')) : [];
        $local = array_values(array_diff($local, [$basename]));
        if ($activation['local']) {
            array_splice($local, min($activation['index'], count($local)), 0, [$basename]);
        }
        update_option('active_plugins', $local);

        if (is_multisite()) {
            $network = get_site_option('active_sitewide_plugins', []);
            $network = is_array($network) ? $network : [];
            unset($network[$basename]);
            if ($activation['network']) {
                $network[$basename] = max(1, $activation['network_time']);
            }
            update_site_option('active_sitewide_plugins', $network);
        }

        $now = self::activation_snapshot();
        return $now['local'] === $activation['local'] && $now['network'] === $activation['network'];
    }

    private static function record(string $outcome): void
    {
        update_option(self::RESULT_OPTION, [
            'at'      => time(),
            'outcome' => $outcome,
            'version' => defined('PAYSLATE_VERSION') ? PAYSLATE_VERSION : '',
        ], false);
    }

    /** Start or stop the sweep alongside the setting. */
    public static function schedule(bool $on): void
    {
        $next = wp_next_scheduled(self::HOOK);
        if ($on && $next === false) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'twicedaily', self::HOOK);
        } elseif (!$on && $next !== false) {
            wp_unschedule_event($next, self::HOOK);
        }
    }

    public static function enabled(): bool
    {
        return get_option(self::OPTION, '0') === '1';
    }

    /** The plugin's own file, as WordPress identifies it. */
    public static function basename(): string
    {
        return defined('PAYSLATE_FILE') ? plugin_basename(PAYSLATE_FILE) : 'payslate/payslate.php';
    }

    /**
     * Answer core's question for this plugin, and leave every other plugin
     * exactly as the site had it.
     *
     * @param mixed $update
     * @param mixed $item
     * @return mixed
     */
    public static function decide($update, $item)
    {
        $plugin = is_object($item) && isset($item->plugin) ? (string) $item->plugin : '';
        if ($plugin === '' || $plugin !== self::basename()) {
            return $update;
        }
        return self::enabled() ? true : $update;
    }

    /**
     * Keep the Plugins screen and this setting telling the same story.
     *
     * The filter alone would update the plugin while that screen still read
     * "Enable auto-updates", which is the sort of disagreement nobody should
     * have to reconcile.
     */
    public static function sync_core_preference(bool $on): void
    {
        $stored = get_site_option('auto_update_plugins', []);
        $stored = is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];
        $basename = self::basename();
        $has = in_array($basename, $stored, true);

        if ($on && !$has) {
            $stored[] = $basename;
        } elseif (!$on && $has) {
            $stored = array_values(array_diff($stored, [$basename]));
        } else {
            return;
        }
        update_site_option('auto_update_plugins', $stored);
    }

    /**
     * Why the site could not run an unattended update, or an empty string when
     * nothing is in the way.
     *
     * Each of these is checked by core before the filter above is consulted,
     * so none of them can be overridden from here.
     */
    public static function blocked_reason(): string
    {
        if (defined('AUTOMATIC_UPDATER_DISABLED') && AUTOMATIC_UPDATER_DISABLED) {
            return __('This site sets AUTOMATIC_UPDATER_DISABLED, which turns off all background updates.', 'payslate');
        }
        // This covers DISALLOW_FILE_MODS as well as anything else the host
        // uses to keep the filesystem read only.
        if (function_exists('wp_is_file_mod_allowed') && !wp_is_file_mod_allowed('automatic_updater')) {
            return __(
                'This site does not allow WordPress to change plugin files, so background updates cannot run.',
                'payslate'
            );
        }
        /** This filter is documented in wp-admin/includes/class-wp-automatic-updater.php */
        if (apply_filters('automatic_updater_disabled', false)) {
            return __('Something on this site is switching background updates off.', 'payslate');
        }
        return '';
    }
}
