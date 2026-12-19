<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class AdapterAsset
{
    public string $gateway_id;
    public string $adapter_id;
    public string $handle;
    public string $url;
    /** @var string[] */
    public array $dependencies;
    public ?string $version;

    /** @param string[] $dependencies */
    public function __construct(
        string $gateway_id,
        string $adapter_id,
        string $handle,
        string $url,
        array $dependencies = [],
        ?string $version = null
    ) {
        foreach ([$gateway_id, $adapter_id, $handle] as $identifier) {
            if (preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $identifier) !== 1) {
                throw new \InvalidArgumentException('Invalid adapter asset identifier.');
            }
        }
        $parts = wp_parse_url($url);
        $scheme = $parts['scheme'] ?? '';
        if (!in_array($scheme, ['https', 'http'], true)) {
            throw new \InvalidArgumentException('Unsafe adapter asset URL.');
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $site_host = function_exists('home_url')
            ? strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST))
            : 'localhost';
        if ($scheme !== 'https' && $host !== $site_host) {
            throw new \InvalidArgumentException('Remote adapter assets require HTTPS.');
        }
        $this->gateway_id   = $gateway_id;
        $this->adapter_id   = $adapter_id;
        $this->handle       = $handle;
        $this->url          = $url;
        $this->dependencies = array_values($dependencies);
        $this->version      = $version;
    }
}
