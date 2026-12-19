<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class OutboxItem
{
    public int $id;
    public string $kind;
    public int $aggregate_id;
    public int $attempts;
    public string $lease_owner;

    public function __construct(int $id, string $kind, int $aggregate_id, int $attempts, string $lease_owner)
    {
        $this->id = $id;
        $this->kind = $kind;
        $this->aggregate_id = $aggregate_id;
        $this->attempts = $attempts;
        $this->lease_owner = $lease_owner;
    }
}
