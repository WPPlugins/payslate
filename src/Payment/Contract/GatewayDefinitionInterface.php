<?php

declare(strict_types=1);

namespace PaySlate\Payment\Contract;

use PaySlate\Payment\GatewayCapabilities;
use PaySlate\Payment\GatewayStatus;

defined('ABSPATH') || exit;
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
interface GatewayDefinitionInterface
{
    public function id(): string;
    public function label(): string;
    public function capabilities(): GatewayCapabilities;
    public function status(): GatewayStatus;
}
