<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class CheckoutResult
{
    private string $type;
    private ?string $client_secret;
    private ?string $redirect_url;
    private ?string $provider_id;
    /** @var array<mixed>|null */
    private ?array $client_payload;

    /** @param array<mixed>|null $client_payload */
    private function __construct(
        string $type,
        ?string $client_secret,
        ?string $redirect_url,
        ?string $provider_id,
        ?array $client_payload = null
    ) {
        $this->type          = $type;
        $this->client_secret = $client_secret;
        $this->redirect_url  = $redirect_url;
        $this->provider_id   = $provider_id;
        $this->client_payload = $client_payload;
    }

    public static function prepared(string $client_secret, ?string $provider_id = null): self
    {
        return new self('prepared', $client_secret, null, $provider_id);
    }

    /** @param string[] $allowed_hosts */
    public static function redirect(string $url, array $allowed_hosts, ?string $provider_id = null): self
    {
        $parts = wp_parse_url($url);
        $host  = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !in_array($host, $allowed_hosts, true)) {
            throw new \InvalidArgumentException('Unsafe checkout redirect URL.');
        }
        return new self('redirect', null, $url, $provider_id);
    }

    public static function processing(?string $provider_id = null): self
    {
        return new self('processing', null, null, $provider_id);
    }

    public static function completed(string $provider_id): self
    {
        return new self('completed', null, null, $provider_id);
    }

    /** @param array<mixed> $payload */
    public static function client(array $payload, ?string $provider_id = null): self
    {
        self::validate_payload($payload, 0);
        $encoded = wp_json_encode($payload);
        if (!is_string($encoded) || strlen($encoded) > 65536 || json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException('Invalid checkout client payload.');
        }
        return new self('client', null, null, $provider_id, $payload);
    }

    /** @return array<string, mixed> */
    public function response(): array
    {
        $response = ['type' => $this->type];
        if ($this->client_secret !== null) {
            $response['client_secret'] = $this->client_secret;
        }
        if ($this->redirect_url !== null) {
            $response['redirect_url'] = $this->redirect_url;
        }
        if ($this->provider_id !== null) {
            $response['provider_id'] = $this->provider_id;
        }
        if ($this->client_payload !== null) {
            $response['client_payload'] = $this->client_payload;
        }
        return $response;
    }

    /** @param array<mixed> $payload */
    private static function validate_payload(array $payload, int $depth): void
    {
        if ($depth > 8) {
            throw new \InvalidArgumentException('Checkout client payload is too deeply nested.');
        }
        foreach ($payload as $value) {
            if (is_array($value)) {
                self::validate_payload($value, $depth + 1);
                continue;
            }
            if (!is_null($value) && !is_scalar($value)) {
                throw new \InvalidArgumentException('Checkout client payload contains an invalid value.');
            }
            if (is_float($value) && (!is_finite($value) || is_nan($value))) {
                throw new \InvalidArgumentException('Checkout client payload contains an invalid number.');
            }
        }
    }
}
