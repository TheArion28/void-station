<?php
declare(strict_types=1);

namespace Hq\Security;

use RuntimeException;

/** TOTP (RFC 6238) : HMAC-SHA1, pas de 30 s, 6 chiffres, fenêtre ±1 pas. Retourne le pas validé pour l'anti-rejeu. */
final class HqTotp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const PERIOD = 30;

    public static function generateSecret(): string
    {
        return self::b32encode(random_bytes(20));
    }

    public static function code(string $secret, ?int $step = null): string
    {
        $key = self::b32decode($secret);
        if ($key === '') {
            throw new RuntimeException('totp_secret_invalid');
        }
        $step ??= intdiv(time(), self::PERIOD);
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);
        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Pas de temps dont le code correspond (fenêtre ±1), ou null. Les trois pas sont toujours évalués. */
    public static function verify(string $secret, string $code): ?int
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }
        $now = intdiv(time(), self::PERIOD);
        $matched = null;
        for ($delta = -1; $delta <= 1; $delta++) {
            if (hash_equals(self::code($secret, $now + $delta), $code)) {
                $matched = $now + $delta;
            }
        }
        return $matched;
    }

    /**
     * Empreinte d'un code de secours (80 bits aléatoires : SHA-256 suffit, aucun mot de passe humain ici).
     * Salée par compte, et INDÉPENDANTE de toute clé : une rotation de HQ_ENC_KEY n'invalide pas les codes.
     */
    public static function backupHash(int $staffId, string $normalizedCode): string
    {
        return hash('sha256', 'hq-backup-v1|' . $staffId . '|' . $normalizedCode);
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    public static function b32encode(string $binary): string
    {
        $bits = '';
        foreach (str_split($binary) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[(int) bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        return $out;
    }

    public static function b32decode(string $text): string
    {
        $text = strtoupper((string) preg_replace('/[\s=-]+/', '', $text));
        $bits = '';
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $pos = strpos(self::ALPHABET, $text[$i]);
            if ($pos === false) {
                return '';
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }
        return $out;
    }
}
