<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;
use App\Game\AdjustmentRules;

/**
 * Ajustements de métal par le staff (H5), en classe C : le HQ ne touche JAMAIS au registre (il n'a pas la clé).
 * Il crée une demande ; un AUTRE compte l'approuve ; le jeu l'applique (App\Game\AdjustmentApplier) en revérifiant tout.
 *   - Motif obligatoire, montant entier non nul, 100 au maximum en valeur absolue (AdjustmentRules).
 *   - Une seule demande ouverte (en attente ou approuvée) par joueur à la fois, garantie par un verrou nommé partagé entre les VM.
 *   - Valable 24 h. À l'approbation : demandeur toujours actif, joueur toujours actif, demandeur ≠ approbateur.
 */
final class AdjustmentRequests
{
    /** Montant saisi -> entier valide, ou null. Aucun espace intérieur, aucune décimale, 4 chiffres au plus. */
    public static function parseDelta(string $raw): ?int
    {
        $raw = trim($raw);
        if (preg_match('/^[+-]?[0-9]{1,4}$/', $raw) !== 1) {
            return null;
        }
        $n = (int) $raw;
        return AdjustmentRules::amountError($n) === null ? $n : null;
    }

    /** @return int identifiant de la demande @throws HqException */
    public static function request(array $actor, int $playerId, string $deltaRaw, string $reasonRaw): int
    {
        $delta = self::parseDelta($deltaRaw);
        if ($delta === null) {
            throw new HqException('delta_invalid');
        }
        $reason = StaffRules::cleanReason($reasonRaw);
        if ($reason === null) {
            throw new HqException('reason_invalid');
        }

        $lock = 'vs_adj_' . $playerId;
        if ((int) Db::val('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) {
            throw new HqException('busy');
        }
        $id = 0;
        try {
            Db::tx(function () use ($actor, $playerId, $delta, $reason, &$id): void {
                $player = Db::one(
                    'SELECT u.id, u.username, u.status FROM users u JOIN wallets w ON w.user_id = u.id WHERE u.id = ?',
                    [$playerId]
                );
                if ($player === null || $player['status'] !== 'active') {
                    throw new HqException('player_invalid');
                }
                if (Db::val("SELECT 1 FROM hq_adjustments WHERE user_id = ? AND status IN ('pending', 'approved') LIMIT 1", [$playerId])) {
                    throw new HqException('adjust_open');
                }
                Db::exec(
                    'INSERT INTO hq_adjustments (user_id, delta, reason, requested_by, expires_at)
                     VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . AdjustmentRules::REQUEST_TTL . ' SECOND)',
                    [$playerId, $delta, $reason, (int) $actor['id']]
                );
                $id = (int) Db::pdo()->lastInsertId();

                Audit::record('economy.adjust.request', 'ok', [
                    'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                    'target_type' => 'adjustment', 'target_id' => (string) $id,
                    'details' => ['player' => $player['username'], 'delta' => $delta, 'reason' => $reason],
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
                'SELECT id, user_id, delta, status, requested_by, (expires_at > UTC_TIMESTAMP()) AS live
                 FROM hq_adjustments WHERE id = ? FOR UPDATE',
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
                'target_type' => 'adjustment', 'target_id' => (string) $id,
            ];
            $details = ['player' => $player['username'], 'delta' => (int) $q['delta'], 'requested_by' => (int) $q['requested_by']];

            if ($decision === 'reject') {
                Db::exec(
                    "UPDATE hq_adjustments SET status = 'rejected', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'",
                    [(int) $actor['id'], $id]
                );
                Audit::record('economy.adjust.reject', 'ok', $ctx + ['details' => $details]);
                return;
            }

            if (!Db::val("SELECT 1 FROM hq_staff WHERE id = ? AND status = 'active'", [(int) $q['requested_by']])) {
                throw new HqException('requester_inactive');
            }
            $n = Db::exec(
                "UPDATE hq_adjustments SET status = 'approved', decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'",
                [(int) $actor['id'], $id]
            );
            if ($n !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('economy.adjust.approve', 'ok', $ctx + ['details' => $details]);
        });
    }

    /** Le demandeur retire sa propre demande, tant qu'elle est en attente. */
    public static function cancel(array $actor, int $id): void
    {
        Db::tx(function () use ($actor, $id): void {
            $n = Db::exec(
                "UPDATE hq_adjustments SET status = 'cancelled', decided_by = ?, decided_at = UTC_TIMESTAMP()
                 WHERE id = ? AND requested_by = ? AND status = 'pending'",
                [(int) $actor['id'], $id, (int) $actor['id']]
            );
            if ($n !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('economy.adjust.cancel', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'adjustment', 'target_id' => (string) $id,
            ]);
        });
    }
}
