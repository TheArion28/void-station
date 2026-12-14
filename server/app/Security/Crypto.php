<?php
declare(strict_types=1);

namespace App\Security;

/** Chiffrement symétrique (libsodium secretbox) et signatures HMAC basées sur APP_KEY. */
final class Crypto
{
    private static function key(string $purpose = 'enc'): string
    {
        $raw = base64_decode((string) cfg('APP_KEY', ''), true);
        if ($raw === false || strlen($raw) < 32) {
            throw new \RuntimeException('APP_KEY absente ou invalide dans .env');
        }
        return hash_hkdf('sha256', $raw, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'shendow-' . $purpose);
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce . sodium_crypto_secretbox($plain, $nonce, self::key());
    }

    public static function decrypt(?string $blob): ?string
    {
        if ($blob === null || strlen($blob) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $nonce = substr($blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
        return $plain === false ? null : $plain;
    }

    public static function hmac(string $data, string $purpose = 'sign'): string
    {
        return hash_hmac('sha256', $data, self::key($purpose), true);
    }

    public static function token(int $bytes = 32): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }
}
