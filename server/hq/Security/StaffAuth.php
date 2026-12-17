<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;
use App\Core\Req;
use App\Core\Session;
use App\Security\Csrf;
use RuntimeException;
use Throwable;

/**
 * Authentification des comptes staff du HQ (B2, B3, B4) : mot de passe + TOTP obligatoires, jamais l'un sans l'autre.
 * - Un compte sans TOTP confirmé ne reçoit AUCUN accès : il doit d'abord enrôler son 2FA (statut pending_mfa).
 * - Anti-rejeu du TOTP : le dernier pas utilisé est mémorisé et mis à jour de façon atomique.
 * - La session est liée à l'appareil (IP /24 ou /48 + User-Agent) et revérifiée en base à chaque requête :
 *   désactivation du compte ou changement de sess_version = session morte immédiatement.
 */
final class StaffAuth
{
    private const ARGON = ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];
    private const ENROL_WINDOW = 600;

    private static ?array $row = null;

    public static function current(): ?array
    {
        return self::$row;
    }

    public static function id(): ?int
    {
        return self::$row === null ? null : (int) self::$row['id'];
    }

    /** Session valide ET compte actif ET appareil inchangé. Recharge le compte en base à chaque requête. */
    public static function check(): bool
    {
        if (self::$row !== null) {
            return true;
        }
        $id = $_SESSION['staff_id'] ?? null;
        if (!is_int($id) || empty($_SESSION['mfa_ok'])) {
            return false;
        }
        // Compte de secours (DEC-055) : une fenêtre échue est refermée AVANT toute réponse, quel que soit le compte connecté
        Breakglass::closeIfExpired();
        $row = Db::one(
            'SELECT s.id, s.username, s.email, s.status, s.sess_version, s.last_login_at, r.slug AS role_slug, r.name AS role_name, r.weight AS role_weight
             FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE s.id = ?',
            [$id]
        );
        if ($row === null || $row['status'] !== 'active' || (int) $row['sess_version'] !== (int) ($_SESSION['sv'] ?? -1)) {
            self::revoke('stale_session', $id, $row);
            return false;
        }
        if (!hash_equals((string) ($_SESSION['fp'] ?? ''), self::fingerprint())) {
            self::revoke('device_changed', $id, $row);
            return false;
        }
        if ($row['role_slug'] === Breakglass::ROLE && !Breakglass::isOpenFor((int) $row['id'])) {
            self::revoke('breakglass_closed', $id, $row);
            return false;
        }
        self::$row = $row;
        return true;
    }

    /** Empreinte de l'appareil : réseau (IPv4 /24, IPv6 /48) + User-Agent. */
    public static function fingerprint(): string
    {
        return hash('sha256', self::ipPrefix((string) ($_SERVER['REMOTE_ADDR'] ?? '')) . '|' . Req::ua());
    }

    public static function ipPrefix(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '';
        }
        return bin2hex(substr($bin, 0, strlen($bin) === 4 ? 3 : 6));
    }

    /**
     * Mot de passe + second facteur. Ne dit JAMAIS à l'appelant quel élément a échoué : seul le motif interne
     * (journal d'audit) le sait. @return array{status:string, staff?:array, reason?:string, backup?:bool}
     */
    public static function attempt(string $identifier, string $password, string $code): array
    {
        $row = ($identifier !== '' && strlen($identifier) <= 190 && strlen($password) <= 1024)
            ? Db::one(
                'SELECT s.id, s.username, s.password_hash, s.status, r.slug AS role_slug
                 FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE s.username = ? OR s.email = ? LIMIT 1',
                [$identifier, strtolower($identifier)]
            )
            : null;

        // Toujours un calcul Argon2id, même si le compte n'existe pas : temps de réponse comparable (H7)
        $passwordOk = password_verify($password, $row['password_hash'] ?? self::dummyHash());
        if ($row === null) {
            return ['status' => 'fail', 'reason' => 'unknown_account'];
        }
        $staff = ['id' => (int) $row['id'], 'username' => (string) $row['username'], 'role' => (string) $row['role_slug']];
        if (!$passwordOk) {
            return ['status' => 'fail', 'reason' => 'bad_password', 'staff' => $staff];
        }
        // Compte de secours (DEC-055) : jamais de TOTP ni d'enrôlement ; uniquement pendant une fenêtre ouverte par SSH,
        // et uniquement avec un code de secours à usage unique. AUCUN autre compte ne passe par cette branche : sans TOTP
        // confirmé, un compte ordinaire reste refusé (no_mfa), même s'il possède un code de secours valide.
        if ($row['role_slug'] === Breakglass::ROLE) {
            return Breakglass::login($staff, $code);
        }
        if ($row['status'] === 'disabled') {
            return ['status' => 'fail', 'reason' => 'disabled', 'staff' => $staff];
        }
        if ($row['status'] === 'pending_mfa') {
            return ['status' => 'enrol', 'staff' => $staff];
        }

        $mfa = Db::one('SELECT secret_enc FROM hq_mfa_totp WHERE staff_id = ? AND confirmed_at IS NOT NULL', [$staff['id']]);
        if ($mfa === null) {
            return ['status' => 'fail', 'reason' => 'no_mfa', 'staff' => $staff];
        }
        return self::secondFactor($staff, (string) $mfa['secret_enc'], $code);
    }

    /** Calcul Argon2id sans effet : égalise le temps de réponse des refus décidés avant la vérification. */
    public static function burn(): void
    {
        password_verify('burn-' . bin2hex(random_bytes(4)), self::dummyHash());
    }

    private static function secondFactor(array $staff, string $secretEnc, string $input): array
    {
        $code = strtoupper((string) preg_replace('/[\s-]+/', '', $input));

        if (preg_match('/^\d{6}$/', $code) === 1) {
            try {
                $secret = Secretbox::decrypt($secretEnc);
            } catch (Throwable) {
                return ['status' => 'fail', 'reason' => 'secret_error', 'staff' => $staff];
            }
            $step = HqTotp::verify($secret, $code);
            if ($step === null) {
                return ['status' => 'fail', 'reason' => 'bad_code', 'staff' => $staff];
            }
            // Anti-rejeu : un seul appel concurrent peut faire avancer le dernier pas utilisé
            $n = Db::exec('UPDATE hq_mfa_totp SET last_step = ? WHERE staff_id = ? AND last_step < ?', [$step, $staff['id'], $step]);
            if ($n !== 1) {
                return ['status' => 'fail', 'reason' => 'code_replayed', 'staff' => $staff];
            }
            return ['status' => 'ok', 'staff' => $staff, 'backup' => false];
        }

        if (preg_match('/^[A-Z2-7]{16}$/', $code) === 1) {
            $n = Db::exec(
                'UPDATE hq_mfa_backup_codes SET used_at = UTC_TIMESTAMP() WHERE staff_id = ? AND code_hash = ? AND used_at IS NULL',
                [$staff['id'], HqTotp::backupHash($staff['id'], $code)]
            );
            return $n === 1
                ? ['status' => 'ok', 'staff' => $staff, 'backup' => true]
                : ['status' => 'fail', 'reason' => 'bad_code', 'staff' => $staff];
        }
        return ['status' => 'fail', 'reason' => 'bad_code', 'staff' => $staff];
    }

    // --- Enrôlement du 2FA (obligatoire avant tout accès)

    public static function beginEnrolment(int $staffId): void
    {
        Session::regenerate();
        unset($_SESSION['staff_id'], $_SESSION['mfa_ok'], $_SESSION['enrol_secret']);
        $_SESSION['enrol_staff'] = $staffId;
        $_SESSION['enrol_at'] = time();
        Csrf::rotate();
    }

    /** Compte en cours d'enrôlement (fenêtre de 10 minutes), ou null. */
    public static function enrolmentStaff(): ?array
    {
        $id = $_SESSION['enrol_staff'] ?? null;
        $at = $_SESSION['enrol_at'] ?? null;
        if (!is_int($id) || !is_int($at) || time() - $at > self::ENROL_WINDOW) {
            return null;
        }
        return Db::one(
            "SELECT s.id, s.username, s.email, r.slug AS role_slug FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id
             WHERE s.id = ? AND s.status = 'pending_mfa'",
            [$id]
        );
    }

    /** Secret en cours d'enrôlement : gardé chiffré dans la session, jamais en clair en base. */
    public static function enrolmentSecret(): string
    {
        $stored = $_SESSION['enrol_secret'] ?? null;
        if (is_string($stored) && $stored !== '') {
            return Secretbox::decrypt($stored);
        }
        $secret = HqTotp::generateSecret();
        $_SESSION['enrol_secret'] = Secretbox::encrypt($secret);
        return $secret;
    }

    /**
     * Confirme l'enrôlement : enregistre le secret chiffré, les 10 codes de secours (hachés) et active le compte.
     * Tout ou rien. @return list<string> codes de secours en clair, à afficher UNE seule fois.
     */
    public static function completeEnrolment(array $staff, string $secret, int $step): array
    {
        $codes = [];
        Db::tx(function () use ($staff, $secret, $step, &$codes): void {
            // Après une réinitialisation (DEC-056), l'ancienne ligne existe encore, invalidée (confirmed_at NULL) :
            // elle est remplacée sur place. Aucun DELETE n'est nécessaire (le HQ n'en a pas le droit).
            Db::exec(
                'INSERT INTO hq_mfa_totp (staff_id, secret_enc, last_step, confirmed_at) VALUES (?, ?, ?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE secret_enc = VALUES(secret_enc), last_step = VALUES(last_step), confirmed_at = VALUES(confirmed_at)',
                [$staff['id'], Secretbox::encrypt($secret), $step]
            );
            for ($i = 0; $i < 10; $i++) {
                $raw = HqTotp::b32encode(random_bytes(10));
                $codes[] = $raw;
                Db::insert('hq_mfa_backup_codes', ['staff_id' => $staff['id'], 'code_hash' => HqTotp::backupHash((int) $staff['id'], $raw)]);
            }
            if (Db::exec("UPDATE hq_staff SET status = 'active' WHERE id = ? AND status = 'pending_mfa'", [$staff['id']]) !== 1) {
                throw new RuntimeException('enrol_state');
            }
            Audit::record('staff.enrol.done', 'ok', [
                'staff_id' => $staff['id'], 'actor' => $staff['username'], 'role' => $staff['role_slug'] ?? null,
                'target_type' => 'staff', 'target_id' => (string) $staff['id'], 'details' => ['backup_codes' => 10],
            ]);
        });
        return $codes;
    }

    // --- Session

    /** Ouvre la session HQ : nouvel identifiant de session et nouveau jeton CSRF (anti-fixation). */
    public static function establish(int $staffId): void
    {
        $sv = (int) Db::val('SELECT sess_version FROM hq_staff WHERE id = ?', [$staffId]);
        Session::regenerate();
        unset($_SESSION['enrol_staff'], $_SESSION['enrol_at'], $_SESSION['enrol_secret']);
        $_SESSION['staff_id'] = $staffId;
        $_SESSION['mfa_ok'] = true;
        $_SESSION['sv'] = $sv;
        $_SESSION['fp'] = self::fingerprint();
        $_SESSION['auth_at'] = time();
        Csrf::rotate();
        Db::exec('UPDATE hq_staff SET last_login_at = UTC_TIMESTAMP(), last_login_ip = ? WHERE id = ?', [ip_bin(), $staffId]);
        // Purge opportuniste des sessions HQ expirées (le cron du jeu n'a pas accès à cette table)
        Db::exec('DELETE FROM hq_sessions WHERE last_activity < ?', [time() - 86400]);
        self::$row = null;
    }

    public static function logout(): void
    {
        self::$row = null;
        Session::destroy();
    }

    private static function revoke(string $reason, ?int $staffId, ?array $row): void
    {
        Audit::record('staff.session_revoked', 'denied', [
            'staff_id' => $staffId, 'actor' => $row['username'] ?? null, 'role' => $row['role_slug'] ?? null,
            'details' => ['reason' => $reason],
        ], false);
        self::$row = null;
        Session::destroy();
    }

    // --- Mots de passe

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, self::ARGON);
    }

    /** Politique HQ : plus exigeante que celle du jeu (16 caractères minimum). Retourne un code d'erreur ou null. */
    public static function passwordError(string $password, string $username, string $email): ?string
    {
        $len = mb_strlen($password);
        if ($len < 16) {
            return 'password_short';
        }
        if ($len > 128) {
            return 'password_long';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            return 'password_chars';
        }
        $lower = mb_strtolower($password);
        $local = mb_strtolower((string) strstr($email, '@', true));
        if (($username !== '' && str_contains($lower, mb_strtolower($username)))
            || (mb_strlen($local) >= 4 && str_contains($lower, $local))) {
            return 'password_contains_identity';
        }
        if (count(array_unique(mb_str_split($password))) < 8) {
            return 'password_weak';
        }
        return null;
    }

    private static function dummyHash(): string
    {
        $file = BASE_PATH . '/storage/cache/' . APP_PROFILE . '/dummy.hash';
        $hash = is_file($file) ? trim((string) @file_get_contents($file)) : '';
        if ($hash === '') {
            $hash = self::hashPassword(bin2hex(random_bytes(16)));
            @file_put_contents($file, $hash, LOCK_EX);
        }
        return $hash;
    }
}
