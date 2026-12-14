<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Db;
use App\Core\Req;
use App\Security\Auth;
use App\Security\Csrf;
use App\Security\RateLimiter;
use App\Security\SecurityLog;
use PDOException;

/**
 * API des comptes joueurs. Les réponses contiennent des CODES, jamais de texte :
 * le front les traduit avec ses chaînes par identifiant (§13).
 */
final class AuthController
{
    private static function str(string $key): string
    {
        $v = Req::input($key, '');
        return is_string($v) ? $v : '';
    }

    /** GET /api/session : état de connexion + jeton CSRF. Seule route qui crée une session. */
    public function session(): void
    {
        $user = Auth::user();
        json_out([
            'authenticated' => $user !== null,
            'username' => $user['username'] ?? null,
            'csrf' => Csrf::token(),
            'registration_open' => cfg('REGISTRATION_OPEN') === true,
        ]);
    }

    /** POST /api/register */
    public function register(): void
    {
        if (cfg('REGISTRATION_OPEN') !== true) {
            json_out(['ok' => false, 'error' => 'registration_closed'], 403);
        }

        $username = trim(self::str('username'));
        $email = strtolower(trim(self::str('email')));
        $password = self::str('password');

        $errors = array_filter([
            'username' => Auth::usernameError($username),
            'email' => Auth::emailError($email),
            'password' => Auth::passwordError($password, $username, $email),
        ]);
        if ($errors !== []) {
            json_out(['ok' => false, 'errors' => $errors], 422);
        }

        // Toujours calculé, même si le compte existe : temps de réponse comparable
        $hash = Auth::hash($password);

        if (Db::val('SELECT 1 FROM users WHERE username = ?', [$username])) {
            json_out(['ok' => false, 'errors' => ['username' => 'username_taken']], 422);
        }
        // E-mail déjà inscrit : réponse identique à un succès (pas d'énumération des comptes)
        if (!Db::val('SELECT 1 FROM users WHERE email = ?', [$email])) {
            try {
                Db::insert('users', ['username' => $username, 'email' => $email, 'password_hash' => $hash]);
            } catch (PDOException $ex) {
                if ($ex->getCode() !== '23000') {
                    throw $ex;
                }
            }
        }
        json_out(['ok' => true, 'message' => 'registration_received']);
    }

    /** POST /api/login */
    public function login(): void
    {
        if (Auth::check()) {
            json_out(['ok' => true]);
        }

        $identifier = trim(self::str('identifier'));
        $password = self::str('password');
        // Plafond par compte visé, en plus du plafond par IP (middleware throttle)
        $bucket = 'game:acct:' . substr(hash('sha256', mb_strtolower($identifier)), 0, 32);

        if (RateLimiter::tooMany($bucket, 10, 900)) {
            SecurityLog::record('ratelimit', 3);
            header('Retry-After: 900');
            json_out(['ok' => false, 'error' => 'too_many_attempts'], 429);
        }

        $uid = null;
        if ($identifier !== '' && strlen($identifier) <= 190 && strlen($password) <= 1024) {
            $uid = Auth::attempt($identifier, $password);
        }
        if ($uid === null) {
            RateLimiter::hit($bucket, 10, 900);
            SecurityLog::record('login_fail', 2);
            Auth::history(null, $identifier, false, 'bad_credentials');
            // Même réponse pour : compte inconnu, mot de passe faux, compte non activé ou suspendu
            json_out(['ok' => false, 'error' => 'invalid_credentials'], 401);
        }

        RateLimiter::clear($bucket);
        Auth::login($uid);
        Auth::history($uid, $identifier, true, null);
        json_out(['ok' => true]);
    }

    /** POST /api/logout */
    public function logout(): void
    {
        Auth::logout();
        json_out(['ok' => true]);
    }
}
