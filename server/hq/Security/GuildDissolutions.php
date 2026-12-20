<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/**
 * Dissolution d'une guilde par la modération (lot 0.2-5), classe C : un compte DEMANDE (ressaisie, motif), un AUTRE compte
 * approuve (ressaisie). Une seule demande en attente par guilde, valable 24 h.
 * À l'approbation, le HQ ne fait QUE passer la guilde en « dissolving » (droit UPDATE (status) de 020) et écrire « dissolving »
 * à son historique, avec l'état d'avant (« active » ou « frozen ») : le partage du stock, les registres et les membres sont
 * l'affaire du cron du jeu (App\Game\GuildLife::dissolveDue), sous ses propres droits. Une guilde gelée ne partage rien.
 * Si la guilde n'est plus active ni gelée (dissoute entre-temps par son dernier membre), la demande est périmée.
 */
final class GuildDissolutions
{
    public const TTL_HOURS = 24;

    /** @return int identifiant de la demande @throws HqException */
    public static function request(array $actor, int $gid, string $reasonRaw): int
    {
        $reason = StaffRules::cleanReason($reasonRaw);
        if ($reason === null) {
            throw new HqException('reason_invalid');
        }
        $id = 0;
        Db::tx(function () use ($actor, $gid, $reason, &$id): void {
            $g = Db::one("SELECT id, name, status FROM guilds WHERE id = ? AND status IN ('active', 'frozen') FOR UPDATE", [$gid]);
            if ($g === null) {
                throw new HqException('guild_invalid');
            }
            // Une demande échue encore marquée « en attente » ne bloque pas : elle est close d'abord
            Db::exec(
                "UPDATE hq_dissolve_requests SET status = 'cancelled', is_pending = NULL, decided_at = UTC_TIMESTAMP()
                 WHERE guild_id = ? AND is_pending = 1 AND expires_at <= UTC_TIMESTAMP()",
                [$gid]
            );
            try {
                Db::exec(
                    'INSERT INTO hq_dissolve_requests (guild_id, reason, requested_by, expires_at)
                     VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::TTL_HOURS . ' HOUR)',
                    [$gid, $reason, (int) $actor['id']]
                );
            } catch (\PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                    throw new HqException('dissolve_pending');
                }
                throw $ex;
            }
            $id = (int) Db::pdo()->lastInsertId();
            Audit::record('guild.dissolve.request', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'guild', 'target_id' => (string) $gid,
                'details' => ['request' => $id, 'name' => (string) $g['name'], 'status' => (string) $g['status'], 'reason' => $reason],
            ]);
        });
        return $id;
    }

    /** @param string $decision approve | reject @throws HqException */
    public static function decide(array $actor, int $id, string $decision): void
    {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new HqException('request_invalid');
        }
        $stale = false;
        Db::tx(function () use ($actor, $id, $decision, &$stale): void {
            $q = Db::one(
                'SELECT id, guild_id, status, requested_by, (expires_at > UTC_TIMESTAMP()) AS live FROM hq_dissolve_requests WHERE id = ?',
                [$id]
            );
            if ($q === null || $q['status'] !== 'pending') {
                throw new HqException('request_invalid');
            }
            if ((int) $q['live'] !== 1) {
                throw new HqException('expired');
            }
            if ((int) $q['requested_by'] === (int) $actor['id']) {
                throw new HqException('same_person');
            }
            $gid = (int) $q['guild_id'];
            $ctx = ['staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'guild', 'target_id' => (string) $gid];
            $close = fn (string $status): int => Db::exec(
                'UPDATE hq_dissolve_requests SET status = ?, is_pending = NULL, decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = \'pending\'',
                [$status, (int) $actor['id'], $id]
            );
            if ($decision === 'reject') {
                if ($close('rejected') !== 1) {
                    throw new HqException('request_invalid');
                }
                Audit::record('guild.dissolve.reject', 'ok', $ctx + ['details' => ['request' => $id]]);
                return;
            }
            if (!Db::val("SELECT 1 FROM hq_staff WHERE id = ? AND status = 'active'", [(int) $q['requested_by']])) {
                throw new HqException('requester_inactive');
            }
            $g = Db::one("SELECT name, status FROM guilds WHERE id = ? AND status IN ('active', 'frozen') FOR UPDATE", [$gid]);
            if ($g === null) {
                // Dissoute entre-temps (dernier membre parti) : rien n'est écrit, la demande est périmée
                if ($close('stale') !== 1) {
                    throw new HqException('request_invalid');
                }
                Audit::record('guild.dissolve.stale', 'ok', $ctx + ['details' => ['request' => $id]]);
                $stale = true;
                return;
            }
            Db::exec("UPDATE guilds SET status = 'dissolving' WHERE id = ? AND status IN ('active', 'frozen')", [$gid]);
            Db::exec("INSERT INTO guild_log (guild_id, action, detail) VALUES (?, 'dissolving', ?)", [$gid, (string) $g['status']]);
            if ($close('approved') !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('guild.dissolve.approve', 'ok', $ctx + ['details' => [
                'request' => $id, 'name' => (string) $g['name'], 'was' => (string) $g['status'],
                'requested_by' => (int) $q['requested_by'], 'share' => $g['status'] === 'frozen' ? 'none' : 'members',
            ]]);
        });
        if ($stale) {
            throw new HqException('dissolve_stale');
        }
    }

    public static function cancel(array $actor, int $id): void
    {
        Db::tx(function () use ($actor, $id): void {
            $n = Db::exec(
                "UPDATE hq_dissolve_requests SET status = 'cancelled', is_pending = NULL, decided_by = ?, decided_at = UTC_TIMESTAMP()
                 WHERE id = ? AND requested_by = ? AND status = 'pending'",
                [(int) $actor['id'], $id, (int) $actor['id']]
            );
            if ($n !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('guild.dissolve.cancel', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'dissolve_request', 'target_id' => (string) $id,
            ]);
        });
    }
}
