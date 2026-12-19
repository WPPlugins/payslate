<?php

declare(strict_types=1);

namespace PaySlate\Payment\Contract;

use PaySlate\Payment\WebhookEnvelope;
use PaySlate\Payment\WebhookOutcome;

defined('ABSPATH') || exit;
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
interface WebhookProviderInterface
{
    public function verify(WebhookEnvelope $envelope): bool;
    public function map(WebhookEnvelope $envelope): WebhookOutcome;
}
