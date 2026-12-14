<?php
declare(strict_types=1);

namespace App\Security;

/** TOTP RFC 6238 (SHA1, 6 chiffres, 30 s, tolérance ±1 pas) + codes de secours. */
final class Totp
{
    private const ALPHA = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(int $bytes = 20): string { return self::b32encode(random_bytes($bytes)); }

    public static function b32encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHA[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function b32decode(string $s): string
    {
        $s = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $s));
        $bits = '';
        foreach (str_split($s) as $c) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHA, $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    public static function code(string $secret, ?int $counter = null): string
    {
        $counter ??= intdiv(time(), 30);
        $h = hash_hmac('sha1', pack('J', $counter), self::b32decode($secret), true);
        $o = ord($h[19]) & 0x0F;
        $n = ((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Vérifie un code ; $lastStep empêche la réutilisation d'un même code. */
    public static function verify(string $secret, string $code, ?int &$usedStep = null): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) {
            return false;
        }
        $now = intdiv(time(), 30);
        foreach ([-1, 0, 1] as $d) {
            if (hash_equals(self::code($secret, $now + $d), $code)) {
                $usedStep = $now + $d;
                return true;
            }
        }
        return false;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    /** QR code SVG via l'outil système qrencode (apt install qrencode). */
    public static function qrSvg(string $uri): ?string
    {
        $bin = '/usr/bin/qrencode';
        if (!is_executable($bin)) {
            return null;
        }
        $p = proc_open([$bin, '-t', 'SVG', '-m', '1', '-s', '6', '--foreground=0B132B', '--background=FFFFFF', '-o', '-', $uri], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            return null;
        }
        $svg = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        if (!is_string($svg) || !str_contains($svg, '<svg')) {
            return null;
        }
        return substr($svg, (int) strpos($svg, '<svg'));
    }
}
