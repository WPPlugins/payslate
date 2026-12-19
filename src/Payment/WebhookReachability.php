<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard.

/**
 * Checks that a payment provider can actually reach this site's webhook.
 *
 * A firewall or CDN in front of WordPress can block the webhook path while
 * leaving the rest of the site working. Nothing surfaces: the provider takes
 * the money, the callback is refused at the edge, and the invoice silently
 * never updates. This is the check that turns that into something the
 * administrator can see.
 *
 * The probe is an unsigned POST. A healthy path reaches PaySlate, which
 * refuses it as unsigned and answers with JSON. A blocked path answers with
 * someone else's HTML error page, or a 403 that never reached PHP.
 */
final class WebhookReachability
{
    public const OPTION = 'payslate_webhook_reachability';

    public const OK = 'ok';
    public const BLOCKED = 'blocked';
    public const UNKNOWN = 'unknown';

    /**
     * Run the probe for every configured gateway and store the verdict.
     *
     * @return array<string, array{status: string, code: int, url: string}>
     */
    public function check(): array
    {
        $results = [];
        foreach ($this->endpoints() as $gateway => $url) {
            $results[$gateway] = $this->probe($url);
        }
        update_option(self::OPTION, ['checked_at' => time(), 'results' => $results], false);
        return $results;
    }

    /**
     * The stored verdict, without running a new probe.
     *
     * @return array{checked_at: int, results: array<string, array{status: string, code: int, url: string}>}
     */
    public function status(): array
    {
        $stored = get_option(self::OPTION, []);
        if (!is_array($stored) || !isset($stored['results']) || !is_array($stored['results'])) {
            return ['checked_at' => 0, 'results' => []];
        }
        $checked = isset($stored['checked_at']) && is_numeric($stored['checked_at']) ? (int) $stored['checked_at'] : 0;
        /** @var array<string, array{status: string, code: int, url: string}> $results */
        $results = $stored['results'];
        return ['checked_at' => $checked, 'results' => $results];
    }

    /** @return array<int, string> Gateways whose webhook cannot be reached. */
    public function blocked(): array
    {
        $blocked = [];
        foreach ($this->status()['results'] as $gateway => $result) {
            if ($result['status'] === self::BLOCKED) {
                $blocked[] = (string) $gateway;
            }
        }
        return $blocked;
    }

    /**
     * Webhook URLs worth probing, keyed by gateway.
     *
     * Only gateways the site has actually configured are probed. Warning about
     * a provider nobody uses would be noise.
     *
     * @return array<string, string>
     */
    private function endpoints(): array
    {
        if (!class_exists(PaymentKernel::class) || !PaymentKernel::is_built()) {
            return [];
        }

        // A site configured on an earlier release still posts to the path it
        // was given then. Probing only the current one would report healthy
        // while the provider is being refused at the address it actually uses.
        $legacy = [
            'stripe' => 'payslate/v1/webhook',
            'square' => 'payslate/v1/square-webhook',
        ];

        $endpoints = [];
        foreach (PaymentKernel::instance()->gateways()->all() as $gateway) {
            $id = $gateway->id();
            if (!$gateway->status()->webhook_ready()) {
                continue;
            }
            $endpoints[$id] = rest_url('payslate/v1/webhooks/' . $id);
            if (isset($legacy[$id])) {
                $endpoints[$id . ' (previous address)'] = rest_url($legacy[$id]);
            }
        }
        return $endpoints;
    }

    /**
     * @return array{status: string, code: int, url: string}
     */
    private function probe(string $url): array
    {
        $response = wp_remote_post($url, [
            'timeout'     => 12,
            'redirection' => 0,
            'headers'     => ['Content-Type' => 'application/json'],
            'body'        => '{"payslate_reachability_probe":true}',
        ]);

        if (is_wp_error($response)) {
            // The site could not reach itself at all. That is usually local
            // networking rather than a firewall rule, so it is not reported
            // as blocked; saying "broken" here would cry wolf.
            return ['status' => self::UNKNOWN, 'code' => 0, 'url' => $url];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);

        // PaySlate refuses an unsigned webhook with JSON. Anything that
        // answers in JSON therefore reached PaySlate, whatever it decided.
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            return ['status' => self::OK, 'code' => $code, 'url' => $url];
        }

        // HTML, or a status that never reaches PHP, means something in front
        // of WordPress answered instead.
        if ($code === 403 || $code === 401 || $code === 406 || $code === 503 || stripos($body, '<html') !== false) {
            return ['status' => self::BLOCKED, 'code' => $code, 'url' => $url];
        }

        return ['status' => self::UNKNOWN, 'code' => $code, 'url' => $url];
    }
}
