<?php
declare(strict_types=1);

namespace App\Core;

/** Accès normalisé à la requête HTTP courante. */
final class Req
{
    public static function method(): string { return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')); }

    public static function path(): string
    {
        $p = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $p = '/' . trim(rawurldecode($p), '/');
        return $p;
    }

    public static function uri(): string { return (string) ($_SERVER['REQUEST_URI'] ?? '/'); }

    public static function get(string $k, mixed $d = null): mixed { return $_GET[$k] ?? $d; }

    public static function post(string $k, mixed $d = null): mixed { return $_POST[$k] ?? $d; }

    public static function input(string $k, mixed $d = null): mixed { return $_POST[$k] ?? $_GET[$k] ?? self::json()[$k] ?? $d; }

    /** Chaîne nettoyée (trim, limite de longueur, suppression des caractères de contrôle). */
    public static function str(string $k, int $max = 255, string $d = ''): string
    {
        $v = self::input($k, $d);
        if (!is_scalar($v)) {
            return $d;
        }
        $v = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim((string) $v));
        return mb_substr($v, 0, $max);
    }

    public static function text(string $k, int $max = 20000): string
    {
        $v = self::input($k, '');
        if (!is_string($v)) {
            return '';
        }
        $v = str_replace("\r\n", "\n", $v);
        $v = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
        return mb_substr(trim($v), 0, $max);
    }

    public static function int(string $k, int $d = 0): int
    {
        $v = self::input($k, $d);
        return is_numeric($v) ? (int) $v : $d;
    }

    public static function bool(string $k): bool { return in_array(self::input($k), ['1', 1, 'on', 'true', true], true); }

    public static function arr(string $k): array { $v = self::input($k, []); return is_array($v) ? $v : []; }

    public static function file(string $k): ?array
    {
        $f = $_FILES[$k] ?? null;
        return (is_array($f) && isset($f['error']) && $f['error'] !== UPLOAD_ERR_NO_FILE) ? $f : null;
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($_SERVER[$key]) ? (string) $_SERVER[$key] : null;
    }

    public static function isAjax(): bool { return self::header('X-Requested-With') === 'XMLHttpRequest'; }

    public static function wantsJson(): bool
    {
        return self::isAjax() || str_starts_with(self::path(), '/api/') || str_contains((string) self::header('Accept'), 'application/json');
    }

    public static function json(): array
    {
        static $json = null;
        if ($json === null) {
            $json = [];
            if (str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
                $d = json_decode((string) file_get_contents('php://input'), true);
                $json = is_array($d) ? $d : [];
            }
        }
        return $json;
    }

    public static function raw(): string
    {
        static $raw = null;
        return $raw ??= (string) file_get_contents('php://input');
    }

    public static function ua(): string { return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255); }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || str_starts_with((string) cfg('APP_URL'), 'https://');
    }
}
