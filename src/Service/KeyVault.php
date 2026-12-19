<?php

declare(strict_types=1);

namespace PaySlate\Service;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class KeyVault
{
    private const ENVELOPE_MARKER = 'DPKV';
    private const ENVELOPE_VERSION = '1';
    private const ENVELOPE_ALGORITHM = 'sodium-secretbox';
    private const FINGERPRINT_LENGTH = 16;

    public static function is_available(): bool
    {
        $available = function_exists('sodium_crypto_secretbox')
            && function_exists('sodium_crypto_secretbox_open')
            && function_exists('sodium_crypto_generichash')
            && defined('SODIUM_CRYPTO_SECRETBOX_KEYBYTES')
            && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')
            && defined('SODIUM_CRYPTO_SECRETBOX_MACBYTES');

        /**
         * Filters crypto availability for diagnostics and isolated tests.
         *
         * @param bool $available Whether native sodium or sodium_compat provides the complete API.
         */
        return (bool) apply_filters('payslate_keyvault_crypto_available', $available);
    }

    public static function read_option(string $option): string
    {
        $raw = get_option($option, '');
        if (!is_string($raw) || $raw === '') {
            return '';
        }

        if (self::is_encrypted_payload($raw)) {
            $plaintext = self::decrypt($raw);
            if ($plaintext !== '') {
                update_option($option, $plaintext, false);
            }
            return $plaintext;
        }

        return $raw;
    }

    public static function encrypt(string $plaintext): string
    {
        if ($plaintext === '' || !self::is_available()) {
            return '';
        }

        $key = self::derive_key();
        if ($key === null) {
            return '';
        }

        try {
            $nonce      = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);
        } catch (\Throwable $e) {
            return '';
        }

        $payload = base64_encode($nonce . $ciphertext);

        // DPKV:<version>:<algorithm>:<key fingerprint>:<payload>
        // The fingerprint is the first 8 bytes of SHA-256 over the derived key.
        // It identifies a key change without storing reversible key material.
        return implode(':', [
            self::ENVELOPE_MARKER,
            self::ENVELOPE_VERSION,
            self::ENVELOPE_ALGORITHM,
            self::key_fingerprint($key),
            $payload,
        ]);
    }

    public static function decrypt(string $encrypted): string
    {
        if ($encrypted === '' || !self::is_available()) {
            return '';
        }

        $key = self::derive_key();
        if ($key === null) {
            return '';
        }

        $payload = $encrypted;
        if (self::is_envelope($encrypted)) {
            $envelope = self::parse_envelope($encrypted);
            if ($envelope === null || !hash_equals($envelope['fingerprint'], self::key_fingerprint($key))) {
                return '';
            }
            $payload = $envelope['payload'];
        }

        $decoded = base64_decode($payload, true);
        if ($decoded === false || strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return '';
        }

        $nonce      = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        try {
            $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
        } catch (\Throwable $e) {
            return '';
        }
        if ($plaintext === false) {
            return '';
        }

        return $plaintext;
    }

    private static function derive_key(): ?string
    {
        $key_material = self::key_material();
        if (!self::is_available() || $key_material === null) {
            return null;
        }

        try {
            return sodium_crypto_generichash($key_material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function key_material(): ?string
    {
        $dedicated_key = defined('PAYSLATE_ENCRYPTION_KEY') ? constant('PAYSLATE_ENCRYPTION_KEY') : null;
        if (is_string($dedicated_key) && self::is_valid_key_material($dedicated_key)) {
            return $dedicated_key;
        }

        $auth_key = self::auth_key();
        return $auth_key !== null && self::is_valid_key_material($auth_key) ? $auth_key : null;
    }

    /**
     * Resolve WordPress-managed key material for key derivation.
     *
     * WordPress can provide a stable salt even when installations manage secrets
     * outside wp-config.php and do not expose AUTH_KEY as a constant.
     */
    private static function auth_key(): ?string
    {
        $override = apply_filters('payslate_keyvault_auth_key_override', null);
        if (is_string($override) && self::is_valid_key_material($override)) {
            return $override;
        }

        if (function_exists('wp_salt')) {
            $wordpress_salt = wp_salt('auth');
            if (self::is_valid_key_material($wordpress_salt)) {
                return $wordpress_salt;
            }
        }

        $auth_key = defined('AUTH_KEY') ? constant('AUTH_KEY') : null;
        return is_string($auth_key) ? $auth_key : null;
    }

    private static function is_encrypted_payload(string $value): bool
    {
        if (self::is_envelope($value)) {
            return true;
        }

        $decoded = base64_decode($value, true);
        if (
            $decoded === false
            || !defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')
            || !defined('SODIUM_CRYPTO_SECRETBOX_MACBYTES')
        ) {
            return false;
        }

        $minimum = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        return strlen($decoded) >= $minimum;
    }

    /** @param mixed $value */
    private static function is_valid_key_material($value): bool
    {
        return is_string($value) && $value !== '' && $value !== 'put your unique phrase here';
    }

    private static function key_fingerprint(string $key): string
    {
        return substr(hash('sha256', $key), 0, self::FINGERPRINT_LENGTH);
    }

    private static function is_envelope(string $value): bool
    {
        return stripos(ltrim($value), self::ENVELOPE_MARKER . ':') === 0;
    }

    /**
     * Parse an envelope tolerantly: surrounding whitespace and marker/algorithm
     * case are accepted, while unknown versions and malformed fields fail closed.
     *
     * @return array{fingerprint: string, payload: string}|null
     */
    private static function parse_envelope(string $value): ?array
    {
        $parts = explode(':', trim($value), 5);
        if (
            count($parts) !== 5
            || strcasecmp($parts[0], self::ENVELOPE_MARKER) !== 0
            || $parts[1] !== self::ENVELOPE_VERSION
            || strcasecmp($parts[2], self::ENVELOPE_ALGORITHM) !== 0
            || preg_match('/^[a-f0-9]{16}$/i', $parts[3]) !== 1
            || $parts[4] === ''
        ) {
            return null;
        }

        return [
            'fingerprint' => strtolower($parts[3]),
            'payload'     => $parts[4],
        ];
    }
}
