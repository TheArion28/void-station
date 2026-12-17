<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/** Actions de gestion d'un compte du personnel. */
final class StaffAdmin
{
    /**
     * Désactivation (classe B). La version de session est incrémentée : toutes les sessions du compte meurent
     * à sa prochaine requête. Impossible sur soi-même, et sur un grade égal ou supérieur (le fondateur est intouchable).
     * Le compte de secours ne se désactive pas ici (bg_protected) : il est désactivé en permanence hors fenêtre SSH.
     * @throws HqException bg_protected | target_invalid | self_forbidden | rank_forbidden | already_disabled
     */
    public static function disable(array $actor, int $targetId): void
    {
        Db::tx(function () use ($actor, $targetId): void {
            $weight = StaffRepo::weightOf((int) $actor['id']);
            $t = Db::one(
                'SELECT s.id, s.username, s.status, r.slug AS role_slug, r.weight
                 FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE s.id = ? FOR UPDATE',
                [$targetId]
            );
            if ($t !== null && Breakglass::protects((int) $t['id'], (string) $t['role_slug'])) {
                throw new HqException('bg_protected');
            }
            if ($weight === null || $t === null) {
                throw new HqException('target_invalid');
            }
            if ((int) $t['id'] === (int) $actor['id']) {
                throw new HqException('self_forbidden');
            }
            if (!StaffRules::outranks($weight, (int) $t['weight'])) {
                throw new HqException('rank_forbidden');
            }
            if ($t['status'] === 'disabled') {
                throw new HqException('already_disabled');
            }
            Db::exec(
                "UPDATE hq_staff SET status = 'disabled', disabled_at = UTC_TIMESTAMP(), sess_version = sess_version + 1 WHERE id = ?",
                [$targetId]
            );
            Audit::record('staff.disable', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'staff', 'target_id' => (string) $targetId,
                'details' => ['username' => $t['username'], 'role' => $t['role_slug'], 'from_status' => $t['status']],
            ]);
        });
    }
}
