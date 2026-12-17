<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/**
 * Invitations de comptes du personnel (B2).
 * - Le code (160 bits) n'est affiché qu'une fois, à l'invitant. En base : son empreinte SHA-256 uniquement.
 * - Il se SAISIT sur /invitation (jamais dans une adresse) : il n'apparaît donc dans aucun journal d'accès Apache.
 * - Usage unique, atomique : un seul appel concurrent peut l'utiliser.
 * - À l'acceptation, l'invitant doit être toujours actif ET surclasser toujours le grade invité (anti-escalade rejouée).
 */
final class Invitations
{
    public const TTL = 86400;

    private const VALID = "SELECT i.id, i.username, i.email, i.role_id, i.invited_by, r.slug AS role_slug, r.name AS role_name
        FROM hq_invitations i
        JOIN hq_roles r ON r.id = i.role_id
        JOIN hq_staff s ON s.id = i.invited_by AND s.status = 'active'
        JOIN hq_roles ir ON ir.id = s.role_id AND ir.weight > r.weight
        WHERE i.used_at IS NULL AND i.revoked_at IS NULL AND i.expires_at > UTC_TIMESTAMP() AND r.slug <> '" . Breakglass::ROLE . "'";

    /** @return string code en clair (32 caractères base32), à montrer UNE seule fois */
    public static function create(array $actor, string $username, string $email, int $roleId): string
    {
        $error = StaffRules::usernameError($username) ?? StaffRules::emailError($email);
        if ($error !== null) {
            throw new HqException($error);
        }

        $raw = HqTotp::b32encode(random_bytes(20));
        $hash = StaffRules::codeHash($raw);

        Db::tx(function () use ($actor, $username, $email, $roleId, $hash): void {
            $weight = StaffRepo::weightOf((int) $actor['id']);
            $role = Db::one('SELECT id, slug, weight FROM hq_roles WHERE id = ?', [$roleId]);
            if ($role !== null && $role['slug'] === Breakglass::ROLE) {
                throw new HqException('bg_protected');
            }
            if ($weight === null || $role === null || !StaffRules::outranks($weight, (int) $role['weight'])) {
                throw new HqException('role_invalid');
            }
            if (Db::val('SELECT 1 FROM hq_staff WHERE username = ? OR email = ?', [$username, $email])) {
                throw new HqException('taken');
            }
            if (Db::val(
                'SELECT 1 FROM hq_invitations WHERE (username = ? OR email = ?) AND used_at IS NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()',
                [$username, $email]
            )) {
                throw new HqException('invitation_pending');
            }

            Db::exec(
                'INSERT INTO hq_invitations (username, email, role_id, code_hash, invited_by, expires_at)
                 VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::TTL . ' SECOND)',
                [$username, $email, $roleId, $hash, (int) $actor['id']]
            );
            $id = (int) Db::pdo()->lastInsertId();

            Audit::record('staff.invite.create', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'invitation', 'target_id' => (string) $id,
                'details' => ['username' => $username, 'role' => $role['slug'], 'ttl_hours' => self::TTL / 3600],
            ]);
        });

        return $raw;
    }

    /** Invitation encore valable pour ce code (normalisé), ou null. */
    public static function findByCode(string $normalizedCode): ?array
    {
        return Db::one(self::VALID . ' AND i.code_hash = ?', [StaffRules::codeHash($normalizedCode)]);
    }

    public static function findById(int $id): ?array
    {
        return Db::one(self::VALID . ' AND i.id = ?', [$id]);
    }

    /**
     * Crée le compte. $passwordHash est calculé AVANT (Argon2id est lent : on ne garde pas de transaction ouverte).
     * @return array{id:int, username:string, role_slug:string}
     * @throws HqException invitation_invalid
     */
    public static function accept(int $invitationId, string $passwordHash): array
    {
        $out = [];
        Db::tx(function () use ($invitationId, $passwordHash, &$out): void {
            $n = Db::exec(
                'UPDATE hq_invitations SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()',
                [$invitationId]
            );
            if ($n !== 1) {
                throw new HqException('invitation_invalid');
            }
            // used_at est déjà posé dans cette transaction : on relit l'invitation sans le filtre « non utilisée »
            $inv = Db::one(
                "SELECT i.id, i.username, i.email, i.role_id, i.invited_by, r.slug AS role_slug
                 FROM hq_invitations i
                 JOIN hq_roles r ON r.id = i.role_id
                 JOIN hq_staff s ON s.id = i.invited_by AND s.status = 'active'
                 JOIN hq_roles ir ON ir.id = s.role_id AND ir.weight > r.weight
                 WHERE i.id = ?",
                [$invitationId]
            );
            if ($inv === null) {
                throw new HqException('invitation_invalid');
            }
            Db::exec(
                "INSERT INTO hq_staff (username, email, password_hash, role_id, status, created_by) VALUES (?, ?, ?, ?, 'pending_mfa', ?)",
                [$inv['username'], $inv['email'], $passwordHash, (int) $inv['role_id'], (int) $inv['invited_by']]
            );
            $staffId = (int) Db::pdo()->lastInsertId();

            Audit::record('staff.invite.accept', 'ok', [
                'staff_id' => $staffId, 'actor' => $inv['username'], 'role' => $inv['role_slug'],
                'target_type' => 'invitation', 'target_id' => (string) $invitationId,
                'details' => ['invited_by' => (int) $inv['invited_by']],
            ]);
            $out = ['id' => $staffId, 'username' => (string) $inv['username'], 'role_slug' => (string) $inv['role_slug']];
        });
        return $out;
    }

    /** Révocation : par l'invitant, ou par un compte qui surclasse le grade invité. */
    public static function revoke(array $actor, int $id): void
    {
        Db::tx(function () use ($actor, $id): void {
            $inv = Db::one(
                'SELECT i.id, i.username, i.invited_by, r.weight FROM hq_invitations i JOIN hq_roles r ON r.id = i.role_id
                 WHERE i.id = ? AND i.used_at IS NULL AND i.revoked_at IS NULL FOR UPDATE',
                [$id]
            );
            $weight = StaffRepo::weightOf((int) $actor['id']);
            if ($inv === null || $weight === null) {
                throw new HqException('invitation_invalid');
            }
            if ((int) $inv['invited_by'] !== (int) $actor['id'] && !StaffRules::outranks($weight, (int) $inv['weight'])) {
                throw new HqException('rank_forbidden');
            }
            Db::exec('UPDATE hq_invitations SET revoked_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
            Audit::record('staff.invite.revoke', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'invitation', 'target_id' => (string) $id, 'details' => ['username' => $inv['username']],
            ]);
        });
    }
}
