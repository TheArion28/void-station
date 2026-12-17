<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;
use App\Core\Logger;
use RuntimeException;
use Throwable;

/**
 * Compte de secours du HQ (DEC-055, B13) : un deuxième approbateur pour la classe C quand le fondateur est seul,
 * sans jamais devenir un accès permanent.
 *
 * - Un seul compte (`secours`, grade `emergency`), DÉSACTIVÉ en permanence. Il ne s'ouvre que par la commande SSH
 *   (hq/cli_hq_breakglass.php open), pour 5 à 120 minutes, avec un motif, puis se referme seul.
 * - Chaque ouverture consomme le scellé : sealed -> open -> used. Une rotation (nouveau mot de passe, nouveaux codes,
 *   à re-sceller sur papier) est obligatoire avant la suivante.
 * - Accès : mot de passe + UN code de secours à usage unique. Jamais de TOTP, jamais d'enrôlement.
 * - Source de temps UNIQUE : la base (UTC_TIMESTAMP). L'horloge des VM n'intervient dans aucune décision.
 * - Le scellé (seal_mac) est un HMAC de l'état ET des identifiants (empreinte du mot de passe, grade, état de chaque
 *   code de secours), avec une clé dérivée de HQ_AUDIT_KEY. Chaque écriture prévue par la procédure re-scelle dans
 *   la même transaction ; toute autre modification de la base est détectée et bloque l'ouverture.
 * - Le compte ne se gère QUE par la commande SSH : les écrans du HQ refusent toute action sur lui (bg_protected).
 * - Le mot de passe et les codes ne sont jamais journalisés ni stockés en clair (seules leurs empreintes sont en base).
 */
final class Breakglass
{
    public const ROLE = 'emergency';
    public const USERNAME = 'secours';
    public const EMAIL = 'secours@hq.invalid';
    public const MIN_MINUTES = 5;
    public const MAX_MINUTES = 120;
    public const MIN_REASON = 10;
    public const CODES = 10;

    /** Types d'alerte et leur niveau (liste fermée). */
    public const KINDS = [
        'bg_create' => 'info', 'bg_rotate' => 'info',
        'bg_login' => 'warning', 'bg_close' => 'warning',
        'bg_open' => 'critical', 'bg_seal_invalid' => 'critical',
    ];

    private const ROW = "SELECT b.id, b.staff_id, b.state, b.generation, b.sealed_at, b.opened_at, b.expires_at, b.closed_at,
            b.open_reason, b.close_cause, b.seal_mac, s.username, s.role_id, s.status AS staff_status, s.password_hash,
            r.slug AS role_slug,
            (b.state = 'open' AND b.expires_at > UTC_TIMESTAMP()) AS live,
            GREATEST(0, COALESCE(TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), b.expires_at), 0)) AS remaining
        FROM hq_breakglass b JOIN hq_staff s ON s.id = b.staff_id JOIN hq_roles r ON r.id = s.role_id WHERE b.id = 1";

    private const CONSOLE = ['actor' => 'console', 'role' => 'ssh'];
    private const SYSTEM = ['actor' => 'system', 'role' => 'system'];

    // --- Lecture

    /** Ligne du scellé et du compte rattaché, ou null si `create` n'a jamais été lancé. */
    public static function row(): ?array
    {
        return Db::one(self::ROW);
    }

    /** Le compte est-il le compte de secours ? (par son grade ou par son lien avec le scellé) */
    public static function protects(int $staffId, string $roleSlug): bool
    {
        if ($roleSlug === self::ROLE) {
            return true;
        }
        $id = Db::val('SELECT staff_id FROM hq_breakglass WHERE id = 1');
        return $id !== null && (int) $id === $staffId;
    }

    /** Fenêtre ouverte et non expirée pour ce compte (heure de la base). */
    public static function isOpenFor(int $staffId): bool
    {
        return (bool) Db::val(
            "SELECT 1 FROM hq_breakglass WHERE id = 1 AND staff_id = ? AND state = 'open' AND expires_at > UTC_TIMESTAMP()",
            [$staffId]
        );
    }

    /**
     * Anomalies du scellé (liste vide = conforme) :
     * seal_mac (modification hors procédure), role_changed, staff_not_active (fenêtre ouverte mais compte inactif),
     * staff_active_unexpected (compte actif hors fenêtre), totp_present (un secret TOTP confirmé existe pour ce compte).
     * @return list<string>
     */
    public static function anomalies(array $row): array
    {
        $out = [];
        if (!hash_equals(self::mac($row), (string) $row['seal_mac'])) {
            $out[] = 'seal_mac';
        }
        if ($row['role_slug'] !== self::ROLE) {
            $out[] = 'role_changed';
        }
        if ($row['state'] === 'open' && $row['staff_status'] !== 'active') {
            $out[] = 'staff_not_active';
        }
        if ($row['state'] !== 'open' && $row['staff_status'] !== 'disabled') {
            $out[] = 'staff_active_unexpected';
        }
        if (Db::val('SELECT 1 FROM hq_mfa_totp WHERE staff_id = ? AND confirmed_at IS NOT NULL', [(int) $row['staff_id']])) {
            $out[] = 'totp_present';
        }
        return $out;
    }

    /**
     * État complet (commande `status` et tableau de bord). Referme d'abord une fenêtre expirée : l'état affiché
     * n'est jamais en retard sur l'heure de la base.
     */
    public static function summary(): ?array
    {
        self::closeIfExpired();
        $row = self::row();
        if ($row === null) {
            return null;
        }
        return [
            'state' => (string) $row['state'],
            'generation' => (int) $row['generation'],
            'sealed_at' => (string) $row['sealed_at'],
            'opened_at' => $row['opened_at'],
            'expires_at' => $row['expires_at'],
            'closed_at' => $row['closed_at'],
            'open_reason' => $row['open_reason'],
            'close_cause' => $row['close_cause'],
            'staff_status' => (string) $row['staff_status'],
            'live' => (int) $row['live'] === 1,
            'remaining' => (int) $row['remaining'],
            'codes_left' => (int) Db::val('SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE staff_id = ? AND used_at IS NULL', [(int) $row['staff_id']]),
            'anomalies' => self::anomalies($row),
        ];
    }

    /** Bandeau « compte de secours ouvert » (toutes les pages), ou null. Ne lève jamais d'exception. */
    public static function banner(): ?array
    {
        try {
            $r = Db::one("SELECT expires_at, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), expires_at) AS remaining
                          FROM hq_breakglass WHERE id = 1 AND state = 'open' AND expires_at > UTC_TIMESTAMP()");
        } catch (Throwable $ex) {
            Logger::error('breakglass_banner', ['err' => $ex->getMessage()]);
            return null;
        }
        return $r === null ? null : [
            'expires_at' => substr((string) $r['expires_at'], 0, 16),
            'remaining_min' => (int) ceil(max(0, (int) $r['remaining']) / 60),
        ];
    }

    /** @return list<array> dernières alertes, la plus récente d'abord */
    public static function recentAlerts(int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        return Db::all('SELECT id, level, kind, message, created_at, mail_state FROM hq_alerts ORDER BY id DESC LIMIT ' . $limit);
    }

    // --- Connexion (appelée par StaffAuth::attempt pour le seul grade `emergency`)

    /**
     * Second facteur du compte de secours : uniquement un code de secours, uniquement fenêtre ouverte.
     * La consommation du code et le re-scellé se font dans la même transaction, sous le verrou du scellé.
     * @return array{status:string, staff:array, reason?:string, backup?:bool, breakglass?:bool}
     */
    public static function login(array $staff, string $input): array
    {
        self::closeIfExpired();
        $code = strtoupper((string) preg_replace('/[\s-]+/', '', $input));
        if (preg_match('/^[A-Z2-7]{16}$/', $code) !== 1) {
            // Toujours refusé (un code TOTP à 6 chiffres n'existe pas pour ce compte), sans dire pourquoi à l'écran
            return ['status' => 'fail', 'reason' => self::isOpenFor((int) $staff['id']) ? 'bad_code' : 'bg_closed', 'staff' => $staff];
        }
        try {
            return Db::tx(function () use ($staff, $code): array {
                $b = Db::one(
                    "SELECT staff_id, (state = 'open' AND expires_at > UTC_TIMESTAMP()) AS live FROM hq_breakglass WHERE id = 1 FOR UPDATE"
                );
                $active = Db::val("SELECT 1 FROM hq_staff WHERE id = ? AND status = 'active' FOR UPDATE", [(int) $staff['id']]);
                if ($b === null || (int) $b['staff_id'] !== (int) $staff['id'] || (int) $b['live'] !== 1 || !$active) {
                    return ['status' => 'fail', 'reason' => 'bg_closed', 'staff' => $staff];
                }
                $n = Db::exec(
                    'UPDATE hq_mfa_backup_codes SET used_at = UTC_TIMESTAMP() WHERE staff_id = ? AND code_hash = ? AND used_at IS NULL',
                    [(int) $staff['id'], HqTotp::backupHash((int) $staff['id'], $code)]
                );
                if ($n !== 1) {
                    return ['status' => 'fail', 'reason' => 'bad_code', 'staff' => $staff];
                }
                self::reseal();
                return ['status' => 'ok', 'staff' => $staff, 'backup' => true, 'breakglass' => true];
            });
        } catch (Throwable $ex) {
            Logger::error('breakglass_login', ['err' => $ex->getMessage()]);
            return ['status' => 'fail', 'reason' => 'bg_error', 'staff' => $staff];
        }
    }

    // --- Commande SSH

    /**
     * Crée le compte et le premier scellé. @return array{username:string, password:string, codes:list<string>, generation:int}
     * @throws HqException bg_exists
     */
    public static function create(): array
    {
        if (Db::val('SELECT 1 FROM hq_breakglass WHERE id = 1') || Db::val('SELECT 1 FROM hq_staff WHERE username = ? OR email = ?', [self::USERNAME, self::EMAIL])) {
            throw new HqException('bg_exists');
        }
        [$password, $codes] = [self::newPassword(), self::newCodes()];
        $hash = StaffAuth::hashPassword($password);

        Db::tx(function () use ($hash, $codes): void {
            $n = Db::exec(
                "INSERT INTO hq_staff (username, email, password_hash, role_id, status, disabled_at)
                 SELECT ?, ?, ?, id, 'disabled', UTC_TIMESTAMP() FROM hq_roles WHERE slug = ?",
                [self::USERNAME, self::EMAIL, $hash, self::ROLE]
            );
            if ($n !== 1) {
                throw new RuntimeException('breakglass_role_missing');
            }
            $id = (int) Db::pdo()->lastInsertId();
            self::insertCodes($id, $codes);
            Db::exec(
                "INSERT INTO hq_breakglass (id, staff_id, state, generation, sealed_at, seal_mac)
                 VALUES (1, ?, 'sealed', 1, UTC_TIMESTAMP(), REPEAT('0', 64))",
                [$id]
            );
            self::reseal();
            Audit::record('breakglass.create', 'ok', self::CONSOLE + [
                'target_type' => 'staff', 'target_id' => (string) $id, 'details' => ['generation' => 1, 'backup_codes' => self::CODES],
            ]);
            self::alert('bg_create', 'Compte de secours cree et scelle (generation 1). Enveloppe a ranger hors ligne.', $id);
        });
        return ['username' => self::USERNAME, 'password' => $password, 'codes' => $codes, 'generation' => 1];
    }

    /**
     * Ouvre la fenêtre. @return array{expires_at:string, generation:int}
     * @throws HqException bg_minutes | bg_reason | bg_missing | bg_already_open | bg_rotation_required | bg_tampered
     */
    public static function open(int $minutes, string $reasonRaw): array
    {
        if ($minutes < self::MIN_MINUTES || $minutes > self::MAX_MINUTES) {
            throw new HqException('bg_minutes');
        }
        $reason = Audit::clean($reasonRaw, 255);
        if ($reason === null || mb_strlen($reason) < self::MIN_REASON) {
            throw new HqException('bg_reason');
        }
        // Les refus pour altération sont journalisés et signalés HORS de la transaction (qui est annulée).
        $tampered = null;
        $out = Db::tx(function () use ($minutes, $reason, &$tampered): ?array {
            if (!Db::val('SELECT 1 FROM hq_breakglass WHERE id = 1 FOR UPDATE')) {
                throw new HqException('bg_missing');
            }
            $row = (array) self::row();
            if ($row['state'] === 'open') {
                throw new HqException('bg_already_open');
            }
            if ($row['state'] === 'used') {
                throw new HqException('bg_rotation_required');
            }
            $anomalies = self::anomalies($row);
            if ($anomalies !== []) {
                $tampered = ['staff_id' => (int) $row['staff_id'], 'anomalies' => $anomalies];
                return null;
            }
            $n = Db::exec(
                "UPDATE hq_breakglass SET state = 'open', opened_at = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP() + INTERVAL ? MINUTE,
                        open_reason = ? WHERE id = 1 AND state = 'sealed'",
                [$minutes, $reason]
            );
            $m = Db::exec(
                "UPDATE hq_staff SET status = 'active', disabled_at = NULL, sess_version = sess_version + 1 WHERE id = ? AND status = 'disabled'",
                [(int) $row['staff_id']]
            );
            if ($n !== 1 || $m !== 1) {
                throw new RuntimeException('breakglass_open_state');
            }
            $after = self::reseal();
            Audit::record('breakglass.open', 'ok', self::CONSOLE + [
                'target_type' => 'staff', 'target_id' => (string) $row['staff_id'],
                'details' => ['minutes' => $minutes, 'reason' => $reason, 'expires_at' => $after['expires_at'], 'generation' => (int) $after['generation']],
            ]);
            self::alert('bg_open', 'Compte de secours OUVERT pour ' . $minutes . ' min (fermeture automatique a '
                . substr((string) $after['expires_at'], 0, 16) . ' UTC). Motif : ' . $reason, (int) $row['staff_id']);
            return ['expires_at' => (string) $after['expires_at'], 'generation' => (int) $after['generation']];
        });
        if ($tampered !== null) {
            self::reportTamper('open', $tampered['staff_id'], $tampered['anomalies']);
            throw new HqException('bg_tampered');
        }
        return (array) $out;
    }

    /**
     * Fermeture manuelle (commande SSH). @throws HqException bg_missing | bg_not_open
     */
    public static function close(): void
    {
        if (!self::closeWith('manual', self::CONSOLE)) {
            throw new HqException(self::row() === null ? 'bg_missing' : 'bg_not_open');
        }
    }

    /**
     * Referme une fenêtre expirée (appelé à chaque requête du HQ et à chaque connexion : aucune tâche planifiée n'est
     * nécessaire). Ne lève jamais d'exception : en cas d'échec, StaffAuth refuse quand même le compte de secours.
     */
    public static function closeIfExpired(): bool
    {
        try {
            if (!Db::val("SELECT 1 FROM hq_breakglass WHERE id = 1 AND state = 'open' AND expires_at <= UTC_TIMESTAMP()")) {
                return false;
            }
            return self::closeWith('expired', self::SYSTEM);
        } catch (Throwable $ex) {
            Logger::error('breakglass_expire', ['err' => $ex->getMessage()]);
            return false;
        }
    }

    /**
     * Nouveau mot de passe et nouveaux codes ; l'ancien scellé est remplacé (génération + 1). Répare aussi un scellé
     * altéré (l'anomalie constatée est journalisée et signalée). Refusée pendant une fenêtre ouverte.
     * @return array{username:string, password:string, codes:list<string>, generation:int, anomalies:list<string>}
     * @throws HqException bg_missing | bg_is_open
     */
    public static function rotate(): array
    {
        self::closeIfExpired();
        [$password, $codes] = [self::newPassword(), self::newCodes()];
        $hash = StaffAuth::hashPassword($password);
        $found = [];
        $generation = Db::tx(function () use ($hash, $codes, &$found): int {
            if (!Db::val('SELECT 1 FROM hq_breakglass WHERE id = 1 FOR UPDATE')) {
                throw new HqException('bg_missing');
            }
            $row = (array) self::row();
            if ($row['state'] === 'open') {
                throw new HqException('bg_is_open');
            }
            $found = self::anomalies($row);
            $id = (int) $row['staff_id'];
            $revoked = Db::exec('UPDATE hq_mfa_backup_codes SET used_at = UTC_TIMESTAMP() WHERE staff_id = ? AND used_at IS NULL', [$id]);
            self::insertCodes($id, $codes);
            Db::exec("UPDATE hq_mfa_totp SET confirmed_at = NULL, secret_enc = 'revoked' WHERE staff_id = ?", [$id]);
            Db::exec(
                "UPDATE hq_staff SET password_hash = ?, status = 'disabled', disabled_at = COALESCE(disabled_at, UTC_TIMESTAMP()),
                        sess_version = sess_version + 1, role_id = (SELECT id FROM hq_roles WHERE slug = ?) WHERE id = ?",
                [$hash, self::ROLE, $id]
            );
            Db::exec(
                "UPDATE hq_breakglass SET state = 'sealed', generation = generation + 1, sealed_at = UTC_TIMESTAMP(), opened_at = NULL,
                        expires_at = NULL, closed_at = NULL, open_reason = NULL, close_cause = NULL WHERE id = 1"
            );
            $after = self::reseal();
            Audit::record('breakglass.rotate', 'ok', self::CONSOLE + [
                'target_type' => 'staff', 'target_id' => (string) $id,
                'details' => ['generation' => (int) $after['generation'], 'previous_state' => $row['state'],
                    'backup_codes_revoked' => $revoked, 'backup_codes' => self::CODES, 'anomalies' => $found],
            ]);
            self::alert('bg_rotate', 'Compte de secours re-scelle (generation ' . (int) $after['generation'] . ', etat precedent : '
                . $row['state'] . '). Detruire l ancienne enveloppe.', $id);
            if ($found !== []) {
                self::alert('bg_seal_invalid', 'Scelle du compte de secours altere avant rotation : ' . implode(', ', $found)
                    . '. La rotation a retabli un etat connu.', $id);
            }
            return (int) $after['generation'];
        });
        return ['username' => self::USERNAME, 'password' => $password, 'codes' => $codes, 'generation' => $generation, 'anomalies' => $found];
    }

    /** Dépose une alerte (niveau fixé par le type ; message nettoyé, une seule ligne). */
    public static function alert(string $kind, string $message, ?int $staffId = null): void
    {
        $level = self::KINDS[$kind] ?? throw new RuntimeException('alert_kind');
        Db::exec(
            'INSERT INTO hq_alerts (level, kind, message, staff_id) VALUES (?, ?, ?, ?)',
            [$level, $kind, Audit::clean($message, 500) ?? '-', $staffId]
        );
    }

    // --- Interne

    /** Fermeture (manuelle ou par expiration) : sous verrou, idempotente entre les deux VM. */
    private static function closeWith(string $cause, array $actor): bool
    {
        return Db::tx(function () use ($cause, $actor): bool {
            if (!Db::val('SELECT 1 FROM hq_breakglass WHERE id = 1 FOR UPDATE')) {
                return false;
            }
            $row = (array) self::row();
            if ($row['state'] !== 'open' || ($cause === 'expired' && (int) $row['live'] === 1)) {
                return false;
            }
            if ((int) $row['live'] !== 1) {
                $cause = 'expired'; // fermeture manuelle d'une fenetre deja echue : c'est le delai qui l'a fermee
            }
            // Fermer est toujours permis. Une altération constatée est signalée AVANT de re-sceller (jamais blanchie).
            $anomalies = self::anomalies($row);
            $id = (int) $row['staff_id'];
            Db::exec("UPDATE hq_breakglass SET state = 'used', closed_at = UTC_TIMESTAMP(), close_cause = ? WHERE id = 1 AND state = 'open'", [$cause]);
            Db::exec("UPDATE hq_staff SET status = 'disabled', disabled_at = UTC_TIMESTAMP(), sess_version = sess_version + 1 WHERE id = ?", [$id]);
            $used = (int) Db::val(
                'SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE staff_id = ? AND used_at IS NOT NULL AND used_at >= ?',
                [$id, (string) $row['opened_at']]
            );
            $after = self::reseal();
            Audit::record('breakglass.close', 'ok', $actor + [
                'target_type' => 'staff', 'target_id' => (string) $id,
                'details' => ['cause' => $cause, 'generation' => (int) $after['generation'], 'codes_used' => $used, 'anomalies' => $anomalies],
            ]);
            self::alert('bg_close', 'Compte de secours referme (' . ($cause === 'expired' ? 'delai ecoule' : 'commande SSH') . ', '
                . $used . ' code(s) consomme(s)). Rotation necessaire avant une nouvelle ouverture.', $id);
            if ($anomalies !== []) {
                self::alert('bg_seal_invalid', 'Scelle du compte de secours altere pendant la fenetre : ' . implode(', ', $anomalies) . '.', $id);
            }
            return true;
        });
    }

    /** Refus d'ouverture pour altération : journal (refus) et alerte critique, hors de toute transaction annulée. */
    private static function reportTamper(string $op, int $staffId, array $anomalies): void
    {
        Audit::record('breakglass.' . $op, 'denied', self::CONSOLE + [
            'target_type' => 'staff', 'target_id' => (string) $staffId, 'details' => ['reason' => 'tampered', 'anomalies' => $anomalies],
        ], false);
        try {
            self::alert('bg_seal_invalid', 'Ouverture du compte de secours REFUSEE : scelle altere (' . implode(', ', $anomalies)
                . '). Verifier la base, puis lancer une rotation.', $staffId);
        } catch (Throwable $ex) {
            Logger::error('breakglass_alert', ['err' => $ex->getMessage()]);
        }
    }

    /** Recalcule et enregistre le scellé de l'état actuel (à appeler sous le verrou, dans la transaction). */
    private static function reseal(): array
    {
        $row = self::row() ?? throw new RuntimeException('breakglass_missing');
        $mac = self::mac($row);
        Db::exec('UPDATE hq_breakglass SET seal_mac = ? WHERE id = 1', [$mac]);
        $row['seal_mac'] = $mac;
        return $row;
    }

    /** HMAC de l'état, du compte et de ses codes (empreintes + utilisé ou non). */
    private static function mac(array $row): string
    {
        $codes = Db::col(
            "SELECT CONCAT(code_hash, ':', IF(used_at IS NULL, '0', '1')) FROM hq_mfa_backup_codes WHERE staff_id = ? ORDER BY code_hash",
            [(int) $row['staff_id']]
        );
        $opt = static fn (mixed $v): ?string => $v === null ? null : (string) $v;
        $payload = json_encode([
            'void-hq-breakglass-v1', (int) $row['id'], (int) $row['staff_id'], (string) $row['state'], (int) $row['generation'],
            (string) $row['sealed_at'], $opt($row['opened_at']), $opt($row['expires_at']), $opt($row['closed_at']),
            $opt($row['open_reason']), $opt($row['close_cause']),
            (string) $row['username'], (int) $row['role_id'], (string) $row['password_hash'], hash('sha256', implode(',', $codes)),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return hash_hmac('sha256', $payload, self::key());
    }

    /** Clé du scellé : dérivée de HQ_AUDIT_KEY, distincte de la clé qui signe le journal. */
    private static function key(): string
    {
        $hex = cfg('HQ_AUDIT_KEY', '');
        if (!is_string($hex) || preg_match('/^[a-f0-9]{64}$/', $hex) !== 1) {
            throw new RuntimeException('audit_key_missing');
        }
        return hash_hmac('sha256', 'void-hq-breakglass-seal-key-v1', (string) hex2bin($hex), true);
    }

    /** Mot de passe de 24 caractères base32 (120 bits) en 6 groupes : XXXX-XXXX-XXXX-XXXX-XXXX-XXXX. */
    private static function newPassword(): string
    {
        do {
            $password = rtrim(chunk_split(HqTotp::b32encode(random_bytes(15)), 4, '-'), '-');
        } while (StaffAuth::passwordError($password, self::USERNAME, self::EMAIL) !== null);
        return $password;
    }

    /** @return list<string> 10 codes de 16 caractères base32 (80 bits), sans tiret */
    private static function newCodes(): array
    {
        $codes = [];
        while (count($codes) < self::CODES) {
            $codes[HqTotp::b32encode(random_bytes(10))] = true;
        }
        return array_keys($codes);
    }

    private static function insertCodes(int $staffId, array $codes): void
    {
        foreach ($codes as $raw) {
            Db::insert('hq_mfa_backup_codes', ['staff_id' => $staffId, 'code_hash' => HqTotp::backupHash($staffId, $raw)]);
        }
    }
}
