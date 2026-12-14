<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;
use App\Game\EnergyModel;
use App\Game\FaultRules;

/**
 * Pannes de réacteur déclenchées par le staff, en classe C. Le HQ ne fait que DEMANDER : un AUTRE compte approuve, puis le JEU
 * active la panne en revérifiant tout (demandeur différent de l'approbateur, durée, fraîcheur, plafond de pannes simultanées).
 *   - Durée : un multiple de 10 minutes, de 10 à 180. Motif obligatoire. Valable 24 h.
 *   - Une seule panne ouverte (en attente, ou approuvée et pas terminée) par joueur à la fois, garantie par un verrou nommé
 *     partagé entre les VM.
 *   - Aucun verrou de ligne : le HQ n'a pas le droit de verrouiller en écriture cette table ; les transitions se font par
 *     UPDATE conditionnel sur le statut, dont on vérifie le nombre de lignes touchées.
 */
final class FaultRequests
{
    /** Durée saisie -> minutes valides, ou null. */
    public static function parseDuration(string $raw): ?int
    {
        $raw = trim($raw);
        if (preg_match('/^[0-9]{1,3}$/', $raw) !== 1) {
            return null;
        }
        $n = (int) $raw;
        return EnergyModel::validDuration($n) ? $n : null;
    }

    /** @return int identifiant de la demande @throws HqException */
    public static function request(array $actor, int $playerId, string $durationRaw, string $reasonRaw): int
    {
        $minutes = self::parseDuration($durationRaw);
        if ($minutes === null) {
            throw new HqException('duration_invalid');
        }
        $reason = StaffRules::cleanReason($reasonRaw);
        if ($reason === null) {
            throw new HqException('reason_invalid');
        }

        $lock = 'vs_fault_' . $playerId;
        if ((int) Db::val('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) {
            throw new HqException('busy');
        }
        $id = 0;
        try {
            Db::tx(function () use ($actor, $playerId, $minutes, $reason, &$id): void {
                $player = Db::one(
                    'SELECT u.id, u.username, u.status FROM users u JOIN stations s ON s.user_id = u.id WHERE u.id = ?',
                    [$playerId]
                );
                if ($player === null || $player['status'] !== 'active') {
                    throw new HqException('player_invalid');
                }
                if (Db::val("SELECT 1 FROM station_faults WHERE user_id = ? AND status IN ('pending', 'approved') LIMIT 1", [$playerId])) {
                    throw new HqException('fault_open');
                }
                Db::exec(
                    'INSERT INTO station_faults (user_id, duration_min, reason, requested_by, expires_at)
                     VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . FaultRules::REQUEST_TTL . ' SECOND)',
                    [$playerId, $minutes, $reason, (int) $actor['id']]
                );
                $id = (int) Db::pdo()->lastInsertId();

                Audit::record('station.fault.request', 'ok', [
                    'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                    'target_type' => 'fault', 'target_id' => (string) $id,
                    'details' => ['player' => $player['username'], 'minutes' => $minutes, 'reason' => $reason],
                ]);
            });
        } finally {
            Db::val('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        return $id;
    }

    /** @param string $decision approve | reject @throws HqException */
    public static function decide(array $actor, int $id, string $decision): void
    {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new HqException('request_invalid');
        }
        Db::tx(function () use ($actor, $id, $decision): void {
            $q = Db::one(
                'SELECT id, user_id, duration_min, status, requested_by, (expires_at > UTC_TIMESTAMP()) AS live FROM station_faults WHERE id = ?',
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
            $player = Db::one('SELECT username, status FROM users WHERE id = ?', [(int) $q['user_id']]);
            if ($player === null || $player['status'] !== 'active') {
                throw new HqException('player_invalid');
            }
            $ctx = [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'fault', 'target_id' => (string) $id,
            ];
            $details = ['player' => $player['username'], 'minutes' => (int) $q['duration_min'], 'requested_by' => (int) $q['requested_by']];

            if ($decision === 'reject') {
                $n = Db::exec("UPDATE station_faults SET status = 'rejected', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'", [(int) $actor['id'], $id]);
                if ($n !== 1) {
                    throw new HqException('request_invalid');
                }
                Audit::record('station.fault.reject', 'ok', $ctx + ['details' => $details]);
                return;
            }

            if (!Db::val("SELECT 1 FROM hq_staff WHERE id = ? AND status = 'active'", [(int) $q['requested_by']])) {
                throw new HqException('requester_inactive');
            }
            $n = Db::exec("UPDATE station_faults SET status = 'approved', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'", [(int) $actor['id'], $id]);
            if ($n !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('station.fault.approve', 'ok', $ctx + ['details' => $details]);
        });
    }

    /** Le demandeur retire sa propre demande, tant qu'elle est en attente. */
    public static function cancel(array $actor, int $id): void
    {
        Db::tx(function () use ($actor, $id): void {
            $n = Db::exec(
                "UPDATE station_faults SET status = 'cancelled', decided_by = ?, decided_at = UTC_TIMESTAMP()
                 WHERE id = ? AND requested_by = ? AND status = 'pending'",
                [(int) $actor['id'], $id, (int) $actor['id']]
            );
            if ($n !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('station.fault.cancel', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'fault', 'target_id' => (string) $id,
            ]);
        });
    }
}
