<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Session sécurisée en base. Cookie __Host- (Secure, Path=/, sans Domain), HttpOnly, SameSite=Strict.
 * Profils : 'game' (jeu) et 'hq' (15 min d'inactivité, 8 h maximum, sans remember).
 *
 * Session « lazy » : resume() ne crée jamais de session. Seules les routes marquées 'session'
 * (après limitation de débit) appellent start() pour en créer une (G6 : pas de session anonyme gratuite).
 */
final class Session
{
    private const PROFILES = [
        'game' => ['name' => 'vs_sess',   'idle' => 7200, 'max' => 0],
        'hq'   => ['name' => 'vshq_sess', 'idle' => 900,  'max' => 28800],
    ];

    /** Reprend une session existante ET valide en base. Aucune écriture pour une requête anonyme. */
    public static function resume(string $profile): void
    {
        $p = self::profile($profile);
        $name = (Req::isHttps() ? '__Host-' : '') . $p['name'];
        $id = $_COOKIE[$name] ?? '';
        if (!is_string($id) || preg_match('/^[A-Za-z0-9,-]{16,128}$/', $id) !== 1) {
            return;
        }
        if (!(new DbSessionHandler($profile, $p['idle']))->validateId($id)) {
            return;
        }
        self::start($profile);
    }

    /** Démarre (ou reprend) la session. Sans effet si elle est déjà active. */
    public static function start(string $profile): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $p = self::profile($profile);
        $secure = Req::isHttps();

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_probability', '0');
        ini_set('session.gc_maxlifetime', (string) $p['idle']);

        session_set_save_handler(new DbSessionHandler($profile, $p['idle']), true);
        session_name($secure ? '__Host-' . $p['name'] : $p['name']);
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => $secure,
            'httponly' => true, 'samesite' => 'Strict',
        ]);
        session_start();

        $now = time();
        $created = (int) ($_SESSION['_created'] ?? $now);
        $last = (int) ($_SESSION['_last'] ?? $now);
        $expired = ($now - $last > $p['idle']) || ($p['max'] > 0 && $now - $created > $p['max']);

        if ($expired) {
            session_unset();
            session_regenerate_id(true);
            $created = $now;
            $_SESSION['_expired'] = true;
        }
        $_SESSION['_created'] = $created;
        $_SESSION['_last'] = $now;
    }

    /** À appeler à chaque changement de privilège (connexion, validation TOTP). */
    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600, 'path' => '/', 'secure' => $p['secure'],
            'httponly' => true, 'samesite' => 'Strict',
        ]);
    }

    private static function profile(string $profile): array
    {
        return self::PROFILES[$profile] ?? throw new \InvalidArgumentException('Profil de session inconnu');
    }
}
