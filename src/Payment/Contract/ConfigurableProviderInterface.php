<?php

declare(strict_types=1);

namespace PaySlate\Payment\Contract;

defined('ABSPATH') || exit;
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
interface ConfigurableProviderInterface
{
    /** @return \PaySlate\Payment\SettingField[] */
    public function settings_fields(): array;
}
