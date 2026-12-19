<?php

declare(strict_types=1);

namespace PaySlate\Payment\Contract;

use PaySlate\Payment\PaymentMethod;

defined('ABSPATH') || exit;
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
interface VaultProviderInterface
{
    /**
     * Persist the payer's authorization to charge this instrument again later.
     *
     * @param int    $client_id    PaySlate client the instrument belongs to.
     * @param string $source_token Provider-issued token produced by the browser adapter.
     * @param string $mandate_text Exact consent wording the payer agreed to.
     */
    public function vault(int $client_id, string $source_token, string $mandate_text): PaymentMethod;
}
