<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class WebhookEnvelope
{
    public string $body;
    /** @var array<string, string> */
    public array $headers;
    public string $notification_url;

    /** @param array<string, string> $headers */
    public function __construct(string $body, array $headers, string $notification_url)
    {
        if ($body === '' || strlen($body) > 1048576) {
            throw new \InvalidArgumentException('Invalid webhook body.');
        }
        $this->body = $body;
        $this->headers = $headers;
        $this->notification_url = $notification_url;
    }
}
