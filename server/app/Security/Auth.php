<?php
declare(strict_types=1);

namespace App\Security;

use App\Core\Db;
use App\Core\Logger;
use App\Core\Session;
use PDOException;

/** Authentification des joueurs (profil « game »). Les comptes staff du HQ arrivent à l'étape 10. */
final class Auth
{
    private const ARGON = ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];
    private const RESERVED = ['admin', 'administrator', 'root', 'nova', 'staff', 'support', 'system',
        'moderator', 'modo', 'void', 'voidstation', 'hq', 'null', 'undefined', 'shendow'];

    private static ?array $user = null;
    private static bool $loaded = false;

    public static function id(): ?int
    {
        return isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    /**
     * Utilisateur rechargé depuis la base : un compte suspendu ou supprimé perd son accès immédiatement.
     * pw_version : un changement de mot de passe ferme toutes les sessions ouvertes du compte.
     */
    public static function user(): ?array
    {
        $id = self::id();
        if ($id === null) {
            return null;
        }
        if (!self::$loaded) {
            $row = Db::one(
                "SELECT id, username, pw_version, (last_seen_at IS NULL OR last_seen_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR) AS seen_due
                 FROM users WHERE id = ? AND status = 'active'",
                [$id]
            );
            if ($row !== null && (!isset($_SESSION['pwv']) || (int) $_SESSION['pwv'] !== (int) $row['pw_version'])) {
                $row = null;
            }
            self::$user = $row;
            self::$loaded = true;
            if ($row === null) {
                unset($_SESSION['uid'], $_SESSION['pwv']);
            } elseif ((int) $row['seen_due'] === 1) {
                // 0.2-5 : présence du joueur (succession des guildes) : au plus une écriture par heure et par joueur.
                // 0.2-6 : écriture seulement quand elle est due (avant, l'UPDATE verrouillait la ligne du joueur à CHAQUE requête et
                // pouvait s'interbloquer avec un don simultané du même joueur : réponse 500). Une présence non écrite n'empêche
                // jamais de jouer : elle sera écrite à la requête suivante.
                try {
                    Db::exec(
                        'UPDATE users SET last_seen_at = UTC_TIMESTAMP()
                         WHERE id = ? AND (last_seen_at IS NULL OR last_seen_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR)',
                        [(int) $row['id']]
                    );
                } catch (PDOException $ex) {
                    Logger::warning('presence_write_skipped', ['user' => (int) $row['id'], 'code' => (int) ($ex->errorInfo[1] ?? 0)]);
                }
            }
            unset(self::$user['seen_due']);
        }
        return self::$user;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, self::ARGON);
    }

    /** Hash factice : un identifiant inconnu coûte le même temps qu'un mot de passe faux (H7). */
    private static function dummyHash(): string
    {
        $file = BASE_PATH . '/storage/cache/' . APP_PROFILE . '/dummy.hash';
        $hash = is_file($file) ? trim((string) @file_get_contents($file)) : '';
        if ($hash === '') {
            $hash = self::hash(bin2hex(random_bytes(16)));
            @file_put_contents($file, $hash, LOCK_EX);
        }
        return $hash;
    }

    /** Retourne l'id du joueur si les identifiants sont valides ET le compte actif, sinon null. */
    public static function attempt(string $identifier, string $password): ?int
    {
        $row = Db::one(
            'SELECT id, password_hash, status FROM users WHERE username = ? OR email = ? LIMIT 1',
            [$identifier, strtolower($identifier)]
        );
        $ok = password_verify($password, $row['password_hash'] ?? self::dummyHash());
        if ($row === null || !$ok || $row['status'] !== 'active') {
            return null;
        }
        if (password_needs_rehash($row['password_hash'], PASSWORD_ARGON2ID, self::ARGON)) {
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [self::hash($password), $row['id']]);
        }
        return (int) $row['id'];
    }

    /** Ouvre la session du joueur : nouvel identifiant de session et nouveau jeton CSRF. */
    public static function login(int $userId): void
    {
        $pwv = (int) Db::val('SELECT pw_version FROM users WHERE id = ?', [$userId]);
        Session::regenerate();
        $_SESSION['uid'] = $userId;
        $_SESSION['pwv'] = $pwv;
        Csrf::rotate();
        Db::exec('UPDATE users SET last_login_at = UTC_TIMESTAMP(), last_seen_at = UTC_TIMESTAMP() WHERE id = ?', [$userId]);
        self::$user = null;
        self::$loaded = false;
    }

    public static function logout(): void
    {
        self::$user = null;
        self::$loaded = false;
        Session::destroy();
    }

    /** Historique de connexion en base (H15). Un échec d'écriture ne bloque pas la requête mais est journalisé. */
    public static function history(?int $userId, string $identifier, bool $ok, ?string $reason): void
    {
        // Jamais de saisie libre : un mot de passe tapé dans le champ pseudo ne doit pas finir en base
        $id = preg_match('/^[A-Za-z0-9_.@+-]{1,190}$/', $identifier) === 1 ? mb_strtolower($identifier) : '[invalide]';
        try {
            Db::insert('login_history', [
                'profile' => APP_PROFILE, 'user_id' => $userId, 'identifier' => $id,
                'ip' => ip_bin(), 'success' => $ok ? 1 : 0, 'reason' => $reason,
            ]);
        } catch (\Throwable $ex) {
            Logger::error('login_history_failed', ['err' => $ex->getMessage()]);
        }
    }

    // --- Validation : retourne un code d'erreur (le front le traduit via fr.ts), ou null si valide

    public static function usernameError(string $username): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{3,24}$/', $username) !== 1) {
            return 'username_invalid';
        }
        return in_array(strtolower($username), self::RESERVED, true) ? 'username_reserved' : null;
    }

    public static function emailError(string $email): ?string
    {
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'email_invalid';
        }
        return null;
    }

    public static function passwordError(string $password, string $username, string $email): ?string
    {
        $len = mb_strlen($password);
        if ($len < 12) {
            return 'password_short';
        }
        if ($len > 128) {
            return 'password_long';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            return 'password_chars';
        }
        $lower = mb_strtolower($password);
        $local = mb_strtolower(strstr($email, '@', true) ?: '');
        if (($username !== '' && str_contains($lower, mb_strtolower($username)))
            || (mb_strlen($local) >= 4 && str_contains($lower, $local))) {
            return 'password_contains_identity';
        }
        if (count(array_unique(mb_str_split($password))) < 6) {
            return 'password_weak';
        }
        return null;
    }
}
