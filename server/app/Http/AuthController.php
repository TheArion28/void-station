<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Db;
use App\Core\Logger;
use App\Core\Req;
use App\Game\Ledger;
use App\Security\Auth;
use App\Security\Csrf;
use App\Security\RateLimiter;
use App\Security\SecurityLog;
use App\Security\Tokens;
use App\Services\Queue;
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
        $created = false;
        if (!Db::val('SELECT 1 FROM users WHERE email = ?', [$email])) {
            try {
                Db::insert('users', ['username' => $username, 'email' => $email, 'password_hash' => $hash]);
                $created = true;
            } catch (PDOException $ex) {
                if ($ex->getCode() !== '23000') {
                    throw $ex;
                }
            }
        }
        if ($created) {
            $id = (int) Db::val('SELECT id FROM users WHERE username = ?', [$username]);
            $token = Tokens::issue($id, 'verify_email', 86400);
            Queue::push('mail', ['to' => $email, 'template' => 'verify_email', 'vars' => ['username' => $username, 'token' => $token]]);
        }
        json_out(['ok' => true, 'message' => 'registration_received']);
    }

    /** POST /api/verify-email : active le compte avec le jeton reçu par e-mail. */
    public function verifyEmail(): void
    {
        $uid = Tokens::consume(self::str('token'), 'verify_email');
        if ($uid === null) {
            json_out(['ok' => false, 'error' => 'token_invalid'], 400);
        }
        Db::exec("UPDATE users SET status = 'active', email_verified_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'", [$uid]);
        // Portefeuille et métal initial. Un échec ne bloque pas l'activation : /api/wallet réessaie à la première lecture.
        try {
            Ledger::openAccount($uid);
        } catch (\Throwable $ex) {
            Logger::error('wallet_open_failed', ['user' => $uid, 'err' => $ex->getMessage()]);
        }
        json_out(['ok' => true]);
    }

    /** POST /api/forgot : réponse toujours identique, que l'adresse existe ou non. */
    public function forgot(): void
    {
        $neutral = ['ok' => true, 'message' => 'reset_requested'];
        $email = strtolower(trim(self::str('email')));
        if (Auth::emailError($email) !== null) {
            json_out($neutral);
        }
        // Plafond par adresse : au-delà, on ne fait rien mais on répond pareil
        if (!RateLimiter::hit('game:mail:' . substr(hash('sha256', $email), 0, 32), 3, 3600)) {
            json_out($neutral);
        }
        $user = Db::one("SELECT id, username, email FROM users WHERE email = ? AND status = 'active'", [$email]);
        if ($user !== null) {
            $token = Tokens::issue((int) $user['id'], 'reset_password', 3600);
            Queue::push('mail', ['to' => $user['email'], 'template' => 'reset_password', 'vars' => ['username' => $user['username'], 'token' => $token]]);
        }
        json_out($neutral);
    }

    /** POST /api/reset : nouveau mot de passe avec le jeton. Ferme toutes les sessions du compte. */
    public function reset(): void
    {
        $token = self::str('token');
        $password = self::str('password');

        $uid = Tokens::peek($token, 'reset_password');
        $user = $uid === null ? null : Db::one("SELECT username, email FROM users WHERE id = ? AND status = 'active'", [$uid]);
        if ($user === null) {
            json_out(['ok' => false, 'error' => 'token_invalid'], 400);
        }
        // Mot de passe refusé : le jeton n'est pas consommé, le joueur peut réessayer
        $error = Auth::passwordError($password, $user['username'], $user['email']);
        if ($error !== null) {
            json_out(['ok' => false, 'errors' => ['password' => $error]], 422);
        }

        $hash = Auth::hash($password);
        $done = null;
        Db::tx(function () use ($token, $hash, &$done): void {
            $id = Tokens::consume($token, 'reset_password');
            if ($id === null) {
                return;
            }
            Db::exec("UPDATE users SET password_hash = ?, pw_version = pw_version + 1 WHERE id = ? AND status = 'active'", [$hash, $id]);
            Db::exec("UPDATE user_tokens SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND type = 'reset_password' AND used_at IS NULL", [$id]);
            $done = $id;
        });
        if ($done === null) {
            json_out(['ok' => false, 'error' => 'token_invalid'], 400);
        }
        Queue::push('mail', ['to' => $user['email'], 'template' => 'password_changed', 'vars' => ['username' => $user['username']]]);
        json_out(['ok' => true]);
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
