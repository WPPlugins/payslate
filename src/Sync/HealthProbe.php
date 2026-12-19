<?php

declare(strict_types=1);

namespace PaySlate\Sync;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard.

/**
 * Ask the site, over a real request, whether it still works.
 *
 * A replacement can install cleanly and still leave the site fatal: a missing
 * dependency, a PHP version the new code needs, a file that did not survive
 * the copy. None of that shows up in the process doing the replacing, because
 * the old code is still the code running it.
 *
 * So the site is asked from outside, in a fresh request that loads the new
 * files for the first time. If that request cannot answer, the release goes
 * back.
 */
final class HealthProbe
{
    public const ROUTE_NAMESPACE = 'payslate/v1';
    public const ROUTE_PATH      = '/sync-health';

    private const TOKEN_TTL = 120;

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'route']);
    }

    public static function route(): void
    {
        register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE_PATH, [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle'],
            // The token is the credential. A logged in user is not required,
            // because the request comes from the site itself with no cookies.
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Load the plugin fresh and report what is actually running.
     */
    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        $offered = $request->get_param('token');
        $offered = is_scalar($offered) ? (string) $offered : '';
        if (!self::accepts($offered)) {
            return new \WP_REST_Response(['code' => 'invalid_token'], 403);
        }

        return new \WP_REST_Response([
            'ok'      => true,
            'plugin'  => defined('PAYSLATE_VERSION') ? PAYSLATE_VERSION : '',
            'addon'   => self::addon_version(),
        ], 200);
    }

    /**
     * Ask, and say whether the answer was good enough to keep the release.
     *
     * @param string $basename Plugin whose version must match.
     * @param string $expected Version the release claimed to be.
     * @return array{healthy: bool, reason: string}
     */
    public static function check(string $basename, string $expected): array
    {
        $token = self::issue();
        if ($token === '') {
            // Not being able to ask is not the same as a bad answer, and
            // rolling back a good release on that basis would be worse.
            return ['healthy' => true, 'reason' => 'not_asked'];
        }

        $response = wp_remote_post(
            rest_url(self::ROUTE_NAMESPACE . self::ROUTE_PATH),
            [
                'timeout'     => 20,
                'redirection' => 0,
                'sslverify'   => apply_filters('https_local_ssl_verify', false),
                'body'        => ['token' => $token],
            ]
        );
        self::revoke();

        if (is_wp_error($response)) {
            return ['healthy' => false, 'reason' => 'unreachable'];
        }
        $code = (int) wp_remote_retrieve_response_code($response);

        // The site answered, so it is running. A refusal means our own request
        // was not accepted, which says nothing about the release: an edge that
        // rewrites the request, or a host where the two sides cannot agree on
        // a secret. Rolling a good release back on that basis would cause the
        // outage this exists to prevent, so it counts as not asked.
        if ($code === 401 || $code === 403) {
            return ['healthy' => true, 'reason' => 'not_asked_http_' . $code];
        }
        if ($code !== 200) {
            return ['healthy' => false, 'reason' => 'http_' . $code];
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['ok'])) {
            return ['healthy' => false, 'reason' => 'no_answer'];
        }

        $running = $basename === ProSync::BASENAME
            ? (isset($body['addon']) && is_scalar($body['addon']) ? (string) $body['addon'] : '')
            : (isset($body['plugin']) && is_scalar($body['plugin']) ? (string) $body['plugin'] : '');

        if ($expected !== '' && $running !== $expected) {
            return ['healthy' => false, 'reason' => 'version_' . ($running === '' ? 'missing' : $running)];
        }
        return ['healthy' => true, 'reason' => 'ok'];
    }

    /** The add-on's version as the new request sees it, not as we remember it. */
    private static function addon_version(): string
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $file = WP_PLUGIN_DIR . '/' . ProSync::BASENAME;
        if (!is_readable($file)) {
            return '';
        }
        $data = get_plugin_data($file, false, false);
        return (string) $data['Version'];
    }

    /**
     * A short lived token the far side can check on its own.
     *
     * Nothing is stored. The two sides are separate requests and cannot be
     * relied on to share cache state, so the token carries its own proof: a
     * timestamp signed with a secret only this installation holds.
     */
    private static function issue(): string
    {
        $issued = (string) time();
        return $issued . '.' . hash_hmac('sha256', $issued, wp_salt('auth'));
    }

    private static function accepts(string $offered): bool
    {
        if (strpos($offered, '.') === false) {
            return false;
        }
        [$issued, $signature] = explode('.', $offered, 2);
        if (!ctype_digit($issued) || $signature === '') {
            return false;
        }
        // Expired, or issued in the future by a clock that cannot be trusted.
        $age = time() - (int) $issued;
        if ($age < 0 || $age > self::TOKEN_TTL) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $issued, wp_salt('auth')), $signature);
    }

    private static function revoke(): void
    {
        // Nothing is stored, so there is nothing to clear. The token expires
        // on its own two minutes after it was issued.
    }
}
