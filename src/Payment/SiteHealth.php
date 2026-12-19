<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and translated disclosure copy.
final class SiteHealth
{
    /**
     * @param array<string, array<string, array<string, mixed>>> $tests
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function tests(array $tests): array
    {
        $tests['direct']['payslate_payments'] = [
            'label' => __('PaySlate payments engine', 'payslate'),
            'test'  => [$this, 'result'],
        ];
        $tests['direct']['payslate_webhooks'] = [
            'label' => __('PaySlate payment notifications', 'payslate'),
            'test'  => [$this, 'webhook_result'],
        ];
        return $tests;
    }

    /** @return array<string, mixed> */
    public function result(): array
    {
        $kernel = PaymentKernel::instance();
        $errors = count($kernel->gateways()->diagnostics());
        return [
            'label'       => $errors === 0
                ? __('PaySlate payment providers are registered correctly.', 'payslate')
                : __('PaySlate has payment provider registration errors.', 'payslate'),
            'status'      => $errors === 0 ? 'good' : 'critical',
            'badge'       => ['label' => 'PaySlate', 'color' => 'blue'],
            'description' => '<p>' .
                esc_html__('Payment diagnostics contain no credentials or payer data.', 'payslate') .
                '</p>',
            'actions'     => '',
            'test'        => 'payslate_payments',
        ];
    }

    /**
     * Report whether payment providers can reach this site's webhook.
     *
     * A blocked webhook is invisible during checkout: the payment succeeds and
     * the invoice never updates, so this is the only place it shows up before
     * a customer complains.
     *
     * @return array<string, mixed>
     */
    public function webhook_result(): array
    {
        $reachability = new WebhookReachability();
        $status = $reachability->status();
        $blocked = $reachability->blocked();

        if ($status['checked_at'] === 0) {
            return [
                'label'       => __('PaySlate has not checked payment notifications yet.', 'payslate'),
                'status'      => 'recommended',
                'badge'       => ['label' => 'PaySlate', 'color' => 'blue'],
                'description' => '<p>' . esc_html__('The check runs automatically once a day. It confirms your payment provider can reach this site to confirm payments.', 'payslate') . '</p>',
                'actions'     => '',
                'test'        => 'payslate_webhooks',
            ];
        }

        if ($blocked === []) {
            return [
                'label'       => __('Payment providers can reach PaySlate.', 'payslate'),
                'status'      => 'good',
                'badge'       => ['label' => 'PaySlate', 'color' => 'blue'],
                'description' => '<p>' . esc_html__('Payment confirmations are able to reach this site, so paid invoices update on their own.', 'payslate') . '</p>',
                'actions'     => '',
                'test'        => 'payslate_webhooks',
            ];
        }

        return [
            'label'       => __('Payment confirmations are being blocked before they reach PaySlate.', 'payslate'),
            'status'      => 'critical',
            'badge'       => ['label' => 'PaySlate', 'color' => 'red'],
            'description' => '<p>' . esc_html(
                sprintf(
                    /* translators: %s: comma separated list of payment provider names */
                    __('Something in front of WordPress is refusing the notification requests from: %s. Payments will still be taken, but those invoices will not mark themselves paid.', 'payslate'),
                    implode(', ', $blocked)
                )
            ) . '</p><p>' . esc_html__('This is usually a firewall, security plugin or CDN rule that blocks requests to /wp-json/. Allow POST requests to the addresses below and run this check again.', 'payslate') . '</p><ul><li><code>' .
                implode('</code></li><li><code>', array_map('esc_url', $this->blocked_urls($status['results'], $blocked))) .
                '</code></li></ul>',
            'actions'     => '',
            'test'        => 'payslate_webhooks',
        ];
    }

    /**
     * @param array<string, array{status: string, code: int, url: string}> $results
     * @param array<int, string> $blocked
     * @return array<int, string>
     */
    private function blocked_urls(array $results, array $blocked): array
    {
        $urls = [];
        foreach ($blocked as $gateway) {
            if (isset($results[$gateway]['url'])) {
                $urls[] = (string) $results[$gateway]['url'];
            }
        }
        return $urls;
    }
}
