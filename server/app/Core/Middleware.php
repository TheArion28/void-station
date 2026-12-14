<?php
declare(strict_types=1);

namespace App\Core;

use App\Security\Auth;
use App\Security\RateLimiter;
use App\Security\SecurityLog;

/**
 * Middlewares VOID. Tout middleware inconnu bloque la requête (fail-closed).
 * session (démarre une session), auth, guest (jeu) ; staff (HQ : connecté ET TOTP validé) ;
 * json ; throttle:nom,max,fenetre ; nocsrf (traité par le Router).
 * perm:x arrive à l'étape 10 : d'ici là, il est refusé comme inconnu.
 */
final class Middleware
{
    public static function run(array $list): void
    {
        foreach ($list as $item) {
            [$name, $arg] = array_pad(explode(':', (string) $item, 2), 2, '');
            match ($name) {
                'nocsrf' => null,
                'session' => Session::start(APP_PROFILE),
                'auth' => self::auth(),
                'guest' => (APP_PROFILE === 'game' && Auth::check()) ? redirect('/') : null,
                'staff' => self::staff(),
                'json' => Req::wantsJson() ? null : abort(400),
                'throttle' => self::throttle($arg),
                default => self::unknown($name),
            };
        }
    }

    private static function auth(): void
    {
        if (APP_PROFILE !== 'game' || !Auth::check()) {
            Req::wantsJson() ? json_out(['error' => 'auth'], 401) : redirect('/connexion');
        }
    }

    private static function staff(): void
    {
        if (APP_PROFILE !== 'hq' || empty($_SESSION['staff_id']) || empty($_SESSION['mfa_ok'])) {
            redirect('/connexion');
        }
    }

    private static function throttle(string $arg): void
    {
        [$bucket, $max, $window] = array_pad(explode(',', $arg), 3, '');
        if ($bucket === '' || (int) $max < 1 || (int) $window < 1) {
            self::unknown('throttle:' . $arg);
        }
        $key = APP_PROFILE . ':' . $bucket . ':' . bin2hex(ip_bin());
        if (!RateLimiter::hit($key, (int) $max, (int) $window)) {
            SecurityLog::record('ratelimit', 5);
            header('Retry-After: ' . (int) $window);
            abort(429);
        }
    }

    private static function unknown(string $name): never
    {
        Logger::error('middleware_inconnu', ['name' => $name]);
        abort(500);
    }
}
