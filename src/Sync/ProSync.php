<?php

declare(strict_types=1);

namespace PaySlate\Sync;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard.

/**
 * Keep the paid add-on current from here.
 *
 * The add-on carries its own licence and can fetch its own releases, but a
 * broken or deactivated add-on cannot repair itself. This side can, because it
 * reads the stored licence rather than asking the add-on for it, and so keeps
 * working when the add-on does not.
 *
 * Every release is fetched from the licence host and nowhere else, and the
 * reply is checked field by field before a single file is touched.
 */
final class ProSync
{
    public const BASENAME = 'payslate-pro/payslate-pro.php';
    public const SLUG     = 'payslate-pro';

    public const CRON_HOOK  = 'payslate_pro_recovery_sync';
    public const RETRY_HOOK = 'payslate_pro_recovery_retry';

    public const STATE_OPTION      = 'payslate_pro_recovery_state';
    public const OUTCOME_OPTION    = 'payslate_pro_recovery_last';
    public const QUARANTINE_OPTION = 'payslate_pro_recovery_quarantine';
    public const LOCK_OPTION       = 'payslate_pro_recovery_lock';

    /** Where the add-on's licence lives, written by the add-on itself. */
    private const ACTIVATION_OPTION = 'payslate_pro_license';
    private const INSTANCE_OPTION   = 'payslate_pro_license_instance';

    /** Only this host may serve the add-on. */
    private const LICENCE_HOST = 'payslate.app';

    /**
     * The add-on already lets a site point its licensing at another host
     * through this constant, for staging and for development. Both sides read
     * the same one, so they can never disagree about where releases come from.
     */
    private const HOST_OVERRIDE = 'PAYSLATE_PRO_LICENSE_API_URL';

    private const LOCK_TTL          = 900;
    private const SUCCESS_THROTTLE  = 21600;
    private const QUARANTINE_AFTER  = 3;

    public static function register(): void
    {
        add_action(self::CRON_HOOK, [self::class, 'run']);
        add_action(self::RETRY_HOOK, [self::class, 'run']);

        // Finish or undo anything a dead request left behind, before any of
        // this release's code decides the add-on is missing.
        (new SyncTransaction(self::BASENAME, self::STATE_OPTION))->recover();

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + (5 * MINUTE_IN_SECONDS), 'twicedaily', self::CRON_HOOK);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        wp_clear_scheduled_hook(self::RETRY_HOOK);
        delete_option(self::LOCK_OPTION);
    }

    public static function run(): void
    {
        if (!self::installed() || self::quarantined() || self::recently_succeeded()) {
            return;
        }
        if (!self::lock()) {
            return;
        }

        try {
            $release = self::latest_release(self::installed_version());
            if ($release === null) {
                return;
            }
            if (version_compare($release['version'], self::installed_version(), '<=')) {
                self::note('already current');
                return;
            }
            self::apply($release);
        } catch (\Throwable $throwable) {
            self::failed('failed: ' . $throwable->getMessage());
        } finally {
            self::unlock();
        }
    }

    /**
     * Ask the licence host what the add-on's current release is.
     *
     * The licence is read from where the add-on stored it, so this still works
     * when the add-on is deactivated or its code is damaged. An unlicensed site
     * still asks, because the host decides what an unlicensed site may have.
     *
     * @return array{version: string, package: string}|null
     */
    public static function latest_release(string $current)
    {
        $activation = get_option(self::ACTIVATION_OPTION, []);
        $activation = is_array($activation) ? $activation : [];

        $key = isset($activation['key']) && is_scalar($activation['key'])
            ? substr((string) $activation['key'], 0, 256)
            : '';
        $product = isset($activation['product_id']) && is_scalar($activation['product_id'])
            ? (string) $activation['product_id']
            : '97';
        $instance = isset($activation['instance']) && is_scalar($activation['instance'])
            ? substr((string) $activation['instance'], 0, 128)
            : self::fallback_instance();

        $response = wp_safe_remote_post(
            'https://' . self::host() . '/?wc-api=wc-am-api',
            [
                'timeout'     => 20,
                'redirection' => 0,
                'body'        => [
                    'wc_am_action'     => 'update',
                    'slug'             => self::SLUG,
                    'plugin_name'      => self::BASENAME,
                    'version'          => $current,
                    'product_id'       => $product,
                    'api_key'          => $key === '' ? 'unlicensed' : $key,
                    'instance'         => $instance,
                    'object'           => substr((string) wp_parse_url(home_url('/'), PHP_URL_HOST), 0, 253),
                    'software_version' => $current,
                ],
            ]
        );

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['success'])) {
            return null;
        }
        $data = $body['data'] ?? null;
        $package = is_array($data) ? ($data['package'] ?? null) : null;
        if (!is_array($package)) {
            return null;
        }
        $version = isset($package['new_version']) && is_scalar($package['new_version']) ? (string) $package['new_version'] : '';
        $url     = isset($package['package']) && is_scalar($package['package']) ? (string) $package['package'] : '';
        $slug    = isset($package['slug']) && is_scalar($package['slug']) ? (string) $package['slug'] : '';
        $plugin  = isset($package['plugin']) && is_scalar($package['plugin']) ? (string) $package['plugin'] : '';

        // A package is only ever accepted from the licence host over https, and
        // only when it says it is the plugin we asked about. Anything else is
        // somebody else's file.
        $expected = self::host();
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if (
            $version === ''
            || $url === ''
            || wp_parse_url($url, PHP_URL_SCHEME) !== 'https'
            || ($host !== $expected && $host !== 'www.' . $expected)
            || $slug !== self::SLUG
            || $plugin !== self::BASENAME
        ) {
            return null;
        }

        return ['version' => $version, 'package' => $url];
    }

    /** @param array{version: string, package: string} $release */
    private static function apply(array $release): void
    {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        $transaction = new SyncTransaction(self::BASENAME, self::STATE_OPTION);
        $begun = $transaction->begin($release['version']);
        if (is_wp_error($begun)) {
            self::failed('failed: ' . $begun->get_error_message());
            return;
        }

        // The update data is put back exactly as it was afterwards, so this
        // never leaves the site believing something about another plugin.
        $before = get_site_transient('update_plugins');
        $working = $before instanceof \stdClass ? clone $before : new \stdClass();
        $response = isset($working->response) && is_array($working->response) ? $working->response : [];
        $response[self::BASENAME] = (object) [
            'slug'        => self::SLUG,
            'plugin'      => self::BASENAME,
            'new_version' => $release['version'],
            'package'     => $release['package'],
        ];
        $working->response = $response;
        set_site_transient('update_plugins', $working);

        try {
            $upgrader = new \Plugin_Upgrader(new \Automatic_Upgrader_Skin());
            $upgrader->maintenance_mode(true);
            $result = $upgrader->upgrade(self::BASENAME, ['clear_update_cache' => false]);
            $upgrader->maintenance_mode(false);
        } catch (\Throwable $throwable) {
            $result = new \WP_Error('payslate_pro_sync_exception', $throwable->getMessage());
        } finally {
            if ($before === false) {
                delete_site_transient('update_plugins');
            } else {
                set_site_transient('update_plugins', $before);
            }
        }

        $why = is_wp_error($result) ? $result->get_error_message() : '';

        // Installing cleanly is not the same as still working. Ask the site
        // from outside, where the new files are loaded for the first time.
        if ($result === true) {
            $health = HealthProbe::check(self::BASENAME, $release['version']);
            if (!$health['healthy']) {
                $result = false;
                $why = 'the site did not answer after the update (' . $health['reason'] . ')';
            }
        }

        $settled = $transaction->finish($result === true, $why);

        if (is_wp_error($settled)) {
            self::failed($settled->get_error_message());
            return;
        }

        wp_clean_plugins_cache();
        update_option(self::QUARANTINE_OPTION, 0, false);
        self::note('updated to ' . $release['version']);
        update_option(self::OUTCOME_OPTION . '_at', time(), false);
    }

    public static function installed(): bool
    {
        return is_readable(WP_PLUGIN_DIR . '/' . self::BASENAME);
    }

    public static function installed_version(): string
    {
        return (new SyncTransaction(self::BASENAME, self::STATE_OPTION))->installed_version();
    }

    public static function quarantined(): bool
    {
        $count = get_option(self::QUARANTINE_OPTION, 0);
        return (is_numeric($count) ? (int) $count : 0) >= self::QUARANTINE_AFTER;
    }

    /**
     * A site that updated recently does not need asking again on the next
     * pass, and the licence host does not need the traffic.
     */
    private static function recently_succeeded(): bool
    {
        $at = get_option(self::OUTCOME_OPTION . '_at', 0);
        $at = is_numeric($at) ? (int) $at : 0;
        return $at > 0 && (time() - $at) < self::SUCCESS_THROTTLE;
    }

    private static function failed(string $outcome): void
    {
        $count = get_option(self::QUARANTINE_OPTION, 0);
        $count = (is_numeric($count) ? (int) $count : 0) + 1;
        update_option(self::QUARANTINE_OPTION, $count, false);
        self::note($outcome . ($count >= self::QUARANTINE_AFTER ? ' (stopping after ' . $count . ' attempts)' : ''));

        // Come back sooner than the next scheduled pass, but not immediately.
        if ($count < self::QUARANTINE_AFTER && !wp_next_scheduled(self::RETRY_HOOK)) {
            wp_schedule_single_event(time() + (30 * MINUTE_IN_SECONDS), self::RETRY_HOOK);
        }
    }

    private static function note(string $outcome): void
    {
        update_option(self::OUTCOME_OPTION, ['at' => time(), 'outcome' => $outcome], false);
    }

    /** A site-wide lock, so two passes cannot replace the same files at once. */
    private static function lock(): bool
    {
        $held = get_option(self::LOCK_OPTION, 0);
        $held = is_numeric($held) ? (int) $held : 0;
        if ($held > 0 && (time() - $held) < self::LOCK_TTL) {
            return false;
        }
        update_option(self::LOCK_OPTION, time(), false);
        return true;
    }

    private static function unlock(): void
    {
        delete_option(self::LOCK_OPTION);
    }

    /**
     * The host releases come from, and the only host a package is accepted
     * from. Overriding it is a deliberate act in wp-config, not something a
     * reply from the network can do.
     */
    private static function host(): string
    {
        if (defined(self::HOST_OVERRIDE)) {
            $configured = constant(self::HOST_OVERRIDE);
            $host = is_string($configured) ? strtolower((string) wp_parse_url($configured, PHP_URL_HOST)) : '';
            if ($host !== '') {
                return $host;
            }
        }
        return self::LICENCE_HOST;
    }

    /**
     * An instance the licence host will still recognise as this site when the
     * add-on has never recorded one.
     */
    private static function fallback_instance(): string
    {
        $stored = get_option(self::INSTANCE_OPTION, '');
        if (is_string($stored) && $stored !== '') {
            return substr($stored, 0, 128);
        }
        return substr(hash_hmac('sha256', home_url('/'), wp_salt('auth')), 0, 32);
    }
}
