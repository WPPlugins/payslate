<?php

declare(strict_types=1);

namespace PaySlate\Support;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.

final class AssetVersion
{
    private const HASH_LENGTH = 12;

    public static function from_file(string $file_path, string $plugin_version): string
    {
        if (!is_file($file_path) || !is_readable($file_path)) {
            return $plugin_version;
        }

        $hash = hash_file('sha256', $file_path);
        if (!is_string($hash)) {
            return $plugin_version;
        }

        return $plugin_version . '-' . substr($hash, 0, self::HASH_LENGTH);
    }
}
