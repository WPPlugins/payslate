<?php

declare(strict_types=1);

namespace PaySlate\Service;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.

/**
 * Builds the public invoice accent-color design tokens.
 *
 * Pure and input-validated: it emits only a :root custom-property block derived
 * from a single sanitized hex color, never arbitrary author input. Invalid input
 * falls back to the default accent so the output is always safe CSS.
 */
final class InvoiceBranding
{
    public const DEFAULT_ACCENT = '#059669';

    public static function root_variables(string $accent): string
    {
        $hex = self::normalize_hex($accent);
        [$r, $g, $b] = self::hex_to_rgb($hex);

        return sprintf(
            ':root{'
            . '--ps-accent:%1$s;'
            . '--ps-accent-soft:rgba(%2$d,%3$d,%4$d,0.15);'
            . '--ps-accent-subtle:rgba(%2$d,%3$d,%4$d,0.06);'
            . '}',
            $hex,
            $r,
            $g,
            $b
        );
    }

    private static function normalize_hex(string $accent): string
    {
        $accent = strtolower(trim($accent));
        if (preg_match('/^#[0-9a-f]{6}$/', $accent) === 1) {
            return $accent;
        }
        if (preg_match('/^#[0-9a-f]{3}$/', $accent) === 1) {
            return '#' . $accent[1] . $accent[1] . $accent[2] . $accent[2] . $accent[3] . $accent[3];
        }
        return self::DEFAULT_ACCENT;
    }

    /** @return array{0:int,1:int,2:int} */
    private static function hex_to_rgb(string $hex): array
    {
        return [
            (int) hexdec(substr($hex, 1, 2)),
            (int) hexdec(substr($hex, 3, 2)),
            (int) hexdec(substr($hex, 5, 2)),
        ];
    }
}
