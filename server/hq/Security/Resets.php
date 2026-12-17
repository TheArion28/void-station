<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/**
 * Réinitialisation d'un membre du personnel (DEC-056), en classe C : DEUX comptes distincts.
 * - Le demandeur surclasse le compte visé (jamais soi-même). Le fondateur n'est donc jamais réinitialisable ici.
 * - Un AUTRE compte (ni le demandeur, ni la cible), avec la permission d'approbation, qui surclasse lui aussi la cible,
 *   approuve sous 24 h. Tout est revérifié à l'approbation : demandeur actif, cible non désactivée et dans le même grade.
 * - À l'approbation, dans une seule transaction : mot de passe effacé, compte repassé « en attente du second facteur »,
 *   2FA invalidé (confirmed_at = NULL), codes de secours marqués utilisés, sessions fermées (sess_version + 1).
 *   Rien n'est supprimé : le HQ n'a aucun droit DELETE sur ces tables.
 * - Un code à usage unique (160 bits, 24 h) est affiché UNE fois à l'approbateur. En base : son empreinte seulement.
 * - La personne saisit ce code sur /reinitialisation, choisit un nouveau mot de passe, puis réenregistre son 2FA.
 */
final class Resets
{
    public const TTL = 86400;
    public const CODE_TTL = 86400;

    public static function codeHash(string $normalizedCode): string
    {
        return hash('sha256', 'hq-reset-v1|' . $normalizedCode);
    }

    private static function ctx(array $actor, int $targetId): array
    {
        return [
            'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
            'target_type' => 'staff', 'target_id' => (string) $targetId,
        ];
    }

    /** @return int identifiant de la demande */
    public static function request(array $actor, int $targetId, string $reasonRaw): int
    {
        $reason = StaffRules::cleanReason($reasonRaw);
        if ($reason === null) {
            throw new HqException('reason_invalid');
        }
        $id = 0;
        Db::tx(function () use ($actor, $targetId, $reason, &$id): void {
            $weight = StaffRepo::weightOf((int) $actor['id']);
            $t = Db::one(
                'SELECT s.id, s.username, s.status, s.role_id, r.slug AS role_slug, r.weight
                 FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE s.id = ? FOR UPDATE',
                [$targetId]
            );
            // Compte de secours : testé AVANT « compte désactivé » (le compte scellé est désactivé en permanence)
            if ($t !== null && Breakglass::protects((int) $t['id'], (string) $t['role_slug'])) {
                throw new HqException('bg_protected');
            }
            if ($weight === null || $t === null || $t['status'] === 'disabled') {
                throw new HqException('target_invalid');
            }
            if ((int) $t['id'] === (int) $actor['id']) {
                throw new HqException('self_forbidden');
            }
            if (!StaffRules::outranks($weight, (int) $t['weight'])) {
                throw new HqException('rank_forbidden');
            }
            if (Db::val("SELECT 1 FROM hq_resets WHERE target_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()", [$targetId])) {
                throw new HqException('reset_pending');
            }
            Db::exec(
                'INSERT INTO hq_resets (target_id, target_role_id, requested_by, reason, expires_at)
                 VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::TTL . ' SECOND)',
                [$targetId, (int) $t['role_id'], (int) $actor['id'], $reason]
            );
            $id = (int) Db::pdo()->lastInsertId();
            Audit::record('staff.reset.request', 'ok', self::ctx($actor, $targetId) + [
                'details' => ['request' => $id, 'username' => $t['username'], 'role' => $t['role_slug'], 'reason' => $reason],
            ]);
        });
        return $id;
    }

    /**
     * @param string $decision approve | reject
     * @return string|null code en clair (32 caractères base32) si approuvé, à montrer UNE seule fois ; null si refusé
     */
    public static function decide(array $actor, int $requestId, string $decision): ?string
    {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new HqException('request_invalid');
        }
        $raw = HqTotp::b32encode(random_bytes(20));
        $out = null;
        Db::tx(function () use ($actor, $requestId, $decision, $raw, &$out): void {
            $weight = StaffRepo::weightOf((int) $actor['id']);
            $q = Db::one(
                'SELECT id, target_id, target_role_id, requested_by, status, (expires_at > UTC_TIMESTAMP()) AS live
                 FROM hq_resets WHERE id = ? FOR UPDATE',
                [$requestId]
            );
            if ($q === null || $q['status'] !== 'pending') {
                throw new HqException('request_invalid');
            }
            if ((int) $q['live'] !== 1) {
                throw new HqException('expired');
            }
            $t = Db::one(
                'SELECT s.id, s.username, s.status, s.role_id, r.slug AS role_slug, r.weight
                 FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE s.id = ? FOR UPDATE',
                [(int) $q['target_id']]
            );
            if ($weight === null || $t === null) {
                throw new HqException('request_invalid');
            }
            if ((int) $q['requested_by'] === (int) $actor['id']) {
                throw new HqException('same_person');
            }
            if ((int) $t['id'] === (int) $actor['id']) {
                throw new HqException('self_forbidden');
            }
            if (!StaffRules::outranks($weight, (int) $t['weight'])) {
                throw new HqException('rank_forbidden');
            }
            $ctx = self::ctx($actor, (int) $t['id']);

            if ($decision === 'reject') {
                Db::exec("UPDATE hq_resets SET status = 'rejected', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'", [(int) $actor['id'], $requestId]);
                Audit::record('staff.reset.reject', 'ok', $ctx + ['details' => ['request' => $requestId, 'username' => $t['username']]]);
                return;
            }

            if (Breakglass::protects((int) $t['id'], (string) $t['role_slug'])) {
                throw new HqException('bg_protected');
            }
            $reqWeight = StaffRepo::weightOf((int) $q['requested_by']);
            if ($reqWeight === null) {
                throw new HqException('requester_inactive');
            }
            if (!StaffRules::outranks($reqWeight, (int) $t['weight'])) {
                throw new HqException('stale');
            }
            if ($t['status'] === 'disabled') {
                throw new HqException('target_inactive');
            }
            if ((int) $t['role_id'] !== (int) $q['target_role_id']) {
                throw new HqException('stale');
            }

            // 1. Compte : plus de mot de passe, retour à l'enrôlement, sessions fermées
            $n = Db::exec(
                "UPDATE hq_staff SET password_hash = NULL, status = 'pending_mfa', sess_version = sess_version + 1
                 WHERE id = ? AND role_id = ? AND status <> 'disabled'",
                [(int) $t['id'], (int) $q['target_role_id']]
            );
            if ($n !== 1) {
                throw new HqException('stale');
            }
            // 2. Ancien 2FA invalidé (jamais supprimé) ; 3. codes de secours restants marqués utilisés
            Db::exec("UPDATE hq_mfa_totp SET confirmed_at = NULL, secret_enc = 'revoked' WHERE staff_id = ?", [(int) $t['id']]);
            $backups = Db::exec('UPDATE hq_mfa_backup_codes SET used_at = UTC_TIMESTAMP() WHERE staff_id = ? AND used_at IS NULL', [(int) $t['id']]);
            // 4. Demande approuvée, empreinte du code (24 h)
            $m = Db::exec(
                "UPDATE hq_resets SET status = 'approved', decided_by = ?, decided_at = UTC_TIMESTAMP(),
                        code_hash = ?, code_expires_at = UTC_TIMESTAMP() + INTERVAL " . self::CODE_TTL . " SECOND
                 WHERE id = ? AND status = 'pending'",
                [(int) $actor['id'], self::codeHash($raw), $requestId]
            );
            if ($m !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('staff.reset.approve', 'ok', $ctx + ['details' => [
                'request' => $requestId, 'username' => $t['username'], 'role' => $t['role_slug'],
                'requested_by' => (int) $q['requested_by'], 'backup_codes_revoked' => $backups, 'code_ttl_hours' => self::CODE_TTL / 3600,
            ]]);
            $out = $raw;
        });
        return $out;
    }

    /** Le demandeur retire sa propre demande. */
    public static function cancel(array $actor, int $requestId): void
    {
        Db::tx(function () use ($actor, $requestId): void {
            $n = Db::exec(
                "UPDATE hq_resets SET status = 'cancelled', decided_by = ?, decided_at = UTC_TIMESTAMP()
                 WHERE id = ? AND requested_by = ? AND status = 'pending'",
                [(int) $actor['id'], $requestId, (int) $actor['id']]
            );
            if ($n !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('staff.reset.cancel', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'reset_request', 'target_id' => (string) $requestId,
            ]);
        });
    }

    private const VALID = "SELECT x.id, x.target_id, s.username, s.email, r.slug AS role_slug, r.name AS role_name
        FROM hq_resets x
        JOIN hq_staff s ON s.id = x.target_id AND s.status = 'pending_mfa' AND s.password_hash IS NULL AND s.role_id = x.target_role_id
        JOIN hq_roles r ON r.id = s.role_id
        WHERE x.status = 'approved' AND x.used_at IS NULL AND x.code_expires_at > UTC_TIMESTAMP()";

    /** Réinitialisation encore utilisable pour ce code (normalisé), ou null. */
    public static function findByCode(string $normalizedCode): ?array
    {
        return Db::one(self::VALID . ' AND x.code_hash = ?', [self::codeHash($normalizedCode)]);
    }

    public static function findById(int $id): ?array
    {
        return Db::one(self::VALID . ' AND x.id = ?', [$id]);
    }

    /**
     * Consomme le code et enregistre le nouveau mot de passe (haché AVANT l'appel : Argon2id est lent).
     * @return array{id:int, username:string, role_slug:string}
     * @throws HqException reset_invalid
     */
    public static function complete(int $resetId, string $passwordHash): array
    {
        $out = [];
        Db::tx(function () use ($resetId, $passwordHash, &$out): void {
            $x = Db::one(self::VALID . ' AND x.id = ? FOR UPDATE', [$resetId]);
            if ($x === null) {
                throw new HqException('reset_invalid');
            }
            $n = Db::exec('UPDATE hq_resets SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL', [$resetId]);
            $m = Db::exec(
                "UPDATE hq_staff SET password_hash = ? WHERE id = ? AND status = 'pending_mfa' AND password_hash IS NULL",
                [$passwordHash, (int) $x['target_id']]
            );
            if ($n !== 1 || $m !== 1) {
                throw new HqException('reset_invalid');
            }
            Audit::record('staff.reset.complete', 'ok', [
                'staff_id' => (int) $x['target_id'], 'actor' => $x['username'], 'role' => $x['role_slug'],
                'target_type' => 'reset_request', 'target_id' => (string) $resetId,
            ]);
            $out = ['id' => (int) $x['target_id'], 'username' => (string) $x['username'], 'role_slug' => (string) $x['role_slug']];
        });
        return $out;
    }
}
