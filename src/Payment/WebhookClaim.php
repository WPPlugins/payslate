<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class WebhookClaim
{
    public int $id;
    public string $owner;
    public string $payload;

    public function __construct(int $id, string $owner, string $payload)
    {
        $this->id = $id;
        $this->owner = $owner;
        $this->payload = $payload;
    }
}
