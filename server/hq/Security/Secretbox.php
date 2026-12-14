<?php
declare(strict_types=1);

namespace Hq\Security;

use RuntimeException;

/**
 * Chiffrement des secrets du HQ (libsodium secretbox : XSalsa20-Poly1305).
 * Clé : HQ_ENC_KEY (64 caractères hexadécimaux) dans config/hq/.env, JAMAIS en base.
 * Rotation sans coupure : HQ_ENC_KEY_OLD est essayée en lecture ; les nouvelles écritures utilisent HQ_ENC_KEY.
 */
final class Secretbox
{
    private const PREFIX = 'v1:';

    public static function encrypt(string $plain): string
    {
        $key = self::key('HQ_ENC_KEY');
        if ($key === null) {
            throw new RuntimeException('enc_key_missing');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $blob = $nonce . sodium_crypto_secretbox($plain, $nonce, $key);
        sodium_memzero($key);
        return self::PREFIX . base64_encode($blob);
    }

    public static function decrypt(string $stored): string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            throw new RuntimeException('enc_format');
        }
        $blob = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($blob === false || strlen($blob) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('enc_format');
        }
        $nonce = substr($blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        foreach (['HQ_ENC_KEY', 'HQ_ENC_KEY_OLD'] as $name) {
            $key = self::key($name);
            if ($key === null) {
                continue;
            }
            $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
            sodium_memzero($key);
            if ($plain !== false) {
                return $plain;
            }
        }
        throw new RuntimeException('enc_decrypt_failed');
    }

    private static function key(string $name): ?string
    {
        $hex = cfg($name, '');
        if (!is_string($hex) || preg_match('/^[a-f0-9]{64}$/', $hex) !== 1) {
            return null;
        }
        $bin = hex2bin($hex);
        return $bin === false ? null : $bin;
    }
}
