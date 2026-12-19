<?php

declare(strict_types=1);

namespace PaySlate\Service;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class RecordResult
{
    public bool $recorded;
    public string $new_status;

    public function __construct(bool $recorded, string $new_status)
    {
        $this->recorded   = $recorded;
        $this->new_status = $new_status;
    }
}
