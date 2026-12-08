<?php

namespace SEOAgentApp;

/**
 * Encrypts site credentials and API keys at rest (libsodium secretbox).
 * The key lives in data/secret.key (created on first use, readable by the owner only).
 */
final class Crypto
{
    private static function key(): string
    {
        $file = App::dataDir() . '/secret.key';
        if (!file_exists($file)) {
            file_put_contents($file, sodium_bin2hex(sodium_crypto_secretbox_keygen()));
            chmod($file, 0600);
        }
        return sodium_hex2bin(trim((string) file_get_contents($file)));
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $cipher): string
    {
        if ($cipher === '') {
            return '';
        }
        $raw = base64_decode($cipher, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key()
        );
        return $plain === false ? '' : $plain;
    }
}
