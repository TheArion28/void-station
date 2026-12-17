<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/**
 * Changement de grade en classe C (B6) : DEUX comptes distincts.
 * - Le demandeur surclasse le compte visé ET le nouveau grade. Un seul changement en attente par compte. Expire à 24 h.
 * - L'approbateur est un AUTRE compte, avec la permission d'approbation, qui surclasse lui aussi le compte visé et le nouveau grade.
 * - À l'approbation, tout est revérifié : demande valable, demandeur toujours actif, compte visé toujours actif et
 *   TOUJOURS dans le grade qu'il avait à la demande (sinon la demande est périmée).
 * - L'approbation incrémente la version de session du compte visé : ses sessions se ferment.
 */
final class RoleChanges
{
    public const TTL = 86400;

    /** @return int identifiant de la demande */
    public static function request(array $actor, int $targetId, int $toRoleId, string $reasonRaw): int
    {
        $reason = StaffRules::cleanReason($reasonRaw);
        if ($reason === null) {
            throw new HqException('reason_invalid');
        }
        $id = 0;
        Db::tx(function () use ($actor, $targetId, $toRoleId, $reason, &$id): void {
            $weight = StaffRepo::weightOf((int) $actor['id']);
            $target = Db::one(
                'SELECT s.id, s.username, s.status, s.role_id, r.slug AS role_slug, r.weight
                 FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE s.id = ? FOR UPDATE',
                [$targetId]
            );
            $to = Db::one('SELECT id, slug, weight FROM hq_roles WHERE id = ?', [$toRoleId]);
            // Compte de secours : ni depuis ni vers ce grade. Testé AVANT « compte actif » (le compte scellé est désactivé).
            if (($target !== null && Breakglass::protects((int) $target['id'], (string) $target['role_slug']))
                || ($to !== null && $to['slug'] === Breakglass::ROLE)) {
                throw new HqException('bg_protected');
            }
            if ($weight === null || $target === null || $to === null || $target['status'] !== 'active') {
                throw new HqException('target_invalid');
            }
            if ((int) $target['id'] === (int) $actor['id']) {
                throw new HqException('self_forbidden');
            }
            if (!StaffRules::outranks($weight, (int) $target['weight']) || !StaffRules::outranks($weight, (int) $to['weight'])) {
                throw new HqException('rank_forbidden');
            }
            if ((int) $target['role_id'] === (int) $to['id']) {
                throw new HqException('same_role');
            }
            if (Db::val("SELECT 1 FROM hq_change_requests WHERE target_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()", [$targetId])) {
                throw new HqException('request_pending');
            }
            Db::exec(
                'INSERT INTO hq_change_requests (target_id, from_role_id, to_role_id, requested_by, reason, expires_at)
                 VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::TTL . ' SECOND)',
                [$targetId, (int) $target['role_id'], (int) $to['id'], (int) $actor['id'], $reason]
            );
            $id = (int) Db::pdo()->lastInsertId();

            Audit::record('staff.role.request', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'staff', 'target_id' => (string) $targetId,
                'details' => ['request' => $id, 'username' => $target['username'], 'from' => $target['role_slug'], 'to' => $to['slug'], 'reason' => $reason],
            ]);
        });
        return $id;
    }

    /** @param string $decision approve | reject */
    public static function decide(array $actor, int $requestId, string $decision): void
    {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new HqException('request_invalid');
        }
        Db::tx(function () use ($actor, $requestId, $decision): void {
            $weight = StaffRepo::weightOf((int) $actor['id']);
            $q = Db::one(
                'SELECT id, target_id, from_role_id, to_role_id, requested_by, status, (expires_at > UTC_TIMESTAMP()) AS live
                 FROM hq_change_requests WHERE id = ? FOR UPDATE',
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
            $new = Db::one('SELECT id, slug, weight FROM hq_roles WHERE id = ?', [(int) $q['to_role_id']]);
            if ($weight === null || $t === null || $new === null) {
                throw new HqException('request_invalid');
            }
            if ((int) $q['requested_by'] === (int) $actor['id']) {
                throw new HqException('same_person');
            }
            if (!StaffRules::outranks($weight, (int) $t['weight']) || !StaffRules::outranks($weight, (int) $new['weight'])) {
                throw new HqException('rank_forbidden');
            }
            $ctx = [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'staff', 'target_id' => (string) $t['id'],
            ];

            if ($decision === 'reject') {
                Db::exec("UPDATE hq_change_requests SET status = 'rejected', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'", [(int) $actor['id'], $requestId]);
                Audit::record('staff.role.reject', 'ok', $ctx + ['details' => ['request' => $requestId, 'username' => $t['username']]]);
                return;
            }

            if (Breakglass::protects((int) $t['id'], (string) $t['role_slug']) || $new['slug'] === Breakglass::ROLE) {
                throw new HqException('bg_protected');
            }
            if (!Db::val("SELECT 1 FROM hq_staff WHERE id = ? AND status = 'active'", [(int) $q['requested_by']])) {
                throw new HqException('requester_inactive');
            }
            if ($t['status'] !== 'active') {
                throw new HqException('target_inactive');
            }
            if ((int) $t['role_id'] !== (int) $q['from_role_id']) {
                throw new HqException('stale');
            }
            $n = Db::exec(
                'UPDATE hq_staff SET role_id = ?, sess_version = sess_version + 1 WHERE id = ? AND role_id = ?',
                [(int) $new['id'], (int) $t['id'], (int) $q['from_role_id']]
            );
            if ($n !== 1) {
                throw new HqException('stale');
            }
            $m = Db::exec("UPDATE hq_change_requests SET status = 'approved', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'", [(int) $actor['id'], $requestId]);
            if ($m !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('staff.role.approve', 'ok', $ctx + ['details' => [
                'request' => $requestId, 'username' => $t['username'], 'from' => $t['role_slug'], 'to' => $new['slug'],
                'requested_by' => (int) $q['requested_by'],
            ]]);
        });
    }

    /** Le demandeur retire sa propre demande. */
    public static function cancel(array $actor, int $requestId): void
    {
        Db::tx(function () use ($actor, $requestId): void {
            $n = Db::exec(
                "UPDATE hq_change_requests SET status = 'cancelled', decided_by = ?, decided_at = UTC_TIMESTAMP()
                 WHERE id = ? AND requested_by = ? AND status = 'pending'",
                [(int) $actor['id'], $requestId, (int) $actor['id']]
            );
            if ($n !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('staff.role.cancel', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'change_request', 'target_id' => (string) $requestId,
            ]);
        });
    }
}
