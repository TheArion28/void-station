<?php
declare(strict_types=1);

namespace App\Core;

use App\Security\Csrf;

/**
 * Routeur minimaliste : motifs {param} / {param:regex}, middlewares par route.
 * Middlewares : auth, guest, admin, perm:x.y, ajax, nocsrf, throttle:nom,max,fenetre
 * LOT 4 : correction — les regex de paramètres peuvent contenir des quantificateurs {n} / {n,m}
 *         (auparavant « {token:[A-Za-z0-9_-]{43}} » était mal interprété : liens de réinitialisation en 404).
 */
final class Router
{
    private static array $routes = [];

    public static function get(string $p, array $h, array $mw = []): void { self::add(['GET', 'HEAD'], $p, $h, $mw); }
    public static function post(string $p, array $h, array $mw = []): void { self::add(['POST'], $p, $h, $mw); }
    public static function any(string $p, array $h, array $mw = []): void { self::add(['GET', 'HEAD', 'POST'], $p, $h, $mw); }

    private static function add(array $methods, string $pattern, array $handler, array $mw): void
    {
        $regex = preg_replace_callback('/\{(\w+)(?::((?:[^{}]|\{[^{}]*\})+))?\}/',
            fn($m) => '(?P<' . $m[1] . '>' . (($m[2] ?? '') !== '' ? $m[2] : '[^/]+') . ')', $pattern);
        self::$routes[] = ['methods' => $methods, 'regex' => '#^' . $regex . '$#u', 'handler' => $handler, 'mw' => $mw];
    }

    /** Indique si une page GET existe pour ce chemin (liens de menu, pied de page, sitemap). */
    public static function exists(string $path): bool
    {
        $path = '/' . trim((string) parse_url($path, PHP_URL_PATH), '/');
        foreach (self::$routes as $r) {
            if (in_array('GET', $r['methods'], true) && preg_match($r['regex'], $path)) {
                return true;
            }
        }
        return false;
    }

    public static function dispatch(): void
    {
        $path = Req::path();
        $method = Req::method();
        $allowed = false;
        foreach (self::$routes as $r) {
            if (!preg_match($r['regex'], $path, $m)) {
                continue;
            }
            $allowed = true;
            if (!in_array($method, $r['methods'], true)) {
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            if ($method === 'POST' && !in_array('nocsrf', $r['mw'], true)) {
                Csrf::verify();
            }
            Middleware::run($r['mw']);
            [$class, $fn] = $r['handler'];
            $out = (new $class())->$fn(...array_values($params));
            if (is_string($out)) {
                echo $out;
            }
            return;
        }
        abort($allowed ? 405 : 404);
    }
}
