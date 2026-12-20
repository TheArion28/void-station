<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/**
 * Changement d'un réglage du jeu (game_tunables), classe C : un compte DEMANDE (ressaisie, motif), un AUTRE compte approuve
 * (ressaisie). À l'approbation, le HQ écrit la nouvelle valeur SEULEMENT si le réglage vaut encore l'ancienne valeur enregistrée
 * dans la demande (sinon la demande est périmée et rien n'est écrit). Les bornes sont celles de la ligne (min_value, max_value),
 * vérifiées ici ET par la contrainte CHECK de la base. Une seule demande en attente par réglage. Valable 24 h.
 * Le jeu lit les réglages à chaque action : un changement s'applique tout de suite aux actions suivantes, jamais aux objectifs
 * déjà figés (événements ouverts) ni aux débits déjà inscrits.
 */
final class TunableRequests
{
    public const TTL_HOURS = 24;

    /** Valeur saisie -> entier, ou null. */
    public static function parseValue(string $raw): ?int
    {
        $raw = trim($raw);
        return preg_match('/^-?[0-9]{1,9}$/', $raw) === 1 ? (int) $raw : null;
    }

    /** @return int identifiant de la demande @throws HqException */
    public static function request(array $actor, string $name, string $valueRaw, string $reasonRaw): int
    {
        $value = self::parseValue($valueRaw);
        if ($value === null) {
            throw new HqException('setting_value_invalid');
        }
        $reason = StaffRules::cleanReason($reasonRaw);
        if ($reason === null) {
            throw new HqException('reason_invalid');
        }
        $id = 0;
        Db::tx(function () use ($actor, $name, $value, $reason, &$id): void {
            $t = Db::one('SELECT name, int_value, min_value, max_value FROM game_tunables WHERE name = ?', [$name]);
            if ($t === null) {
                throw new HqException('setting_invalid');
            }
            if ($value < (int) $t['min_value'] || $value > (int) $t['max_value']) {
                throw new HqException('setting_out_of_range');
            }
            if ($value === (int) $t['int_value']) {
                throw new HqException('setting_same_value');
            }
            // Une demande échue encore marquée « en attente » ne bloque pas : elle est close d'abord
            Db::exec(
                "UPDATE hq_tunable_requests SET status = 'cancelled', is_pending = NULL, decided_at = UTC_TIMESTAMP()
                 WHERE name = ? AND is_pending = 1 AND expires_at <= UTC_TIMESTAMP()",
                [$name]
            );
            try {
                Db::exec(
                    'INSERT INTO hq_tunable_requests (name, old_value, new_value, reason, requested_by, expires_at)
                     VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::TTL_HOURS . ' HOUR)',
                    [$name, (int) $t['int_value'], $value, $reason, (int) $actor['id']]
                );
            } catch (\PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                    throw new HqException('setting_pending');
                }
                throw $ex;
            }
            $id = (int) Db::pdo()->lastInsertId();
            Audit::record('settings.request', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'setting', 'target_id' => $name,
                'details' => ['request' => $id, 'old' => (int) $t['int_value'], 'new' => $value, 'reason' => $reason],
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
                'SELECT id, name, old_value, new_value, status, requested_by, (expires_at > UTC_TIMESTAMP()) AS live FROM hq_tunable_requests WHERE id = ?',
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
            $ctx = ['staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'setting', 'target_id' => (string) $q['name']];
            $details = ['request' => $id, 'old' => (int) $q['old_value'], 'new' => (int) $q['new_value'], 'requested_by' => (int) $q['requested_by']];
            $close = fn (string $status): int => Db::exec(
                'UPDATE hq_tunable_requests SET status = ?, is_pending = NULL, decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ? AND status = \'pending\'',
                [$status, (int) $actor['id'], $id]
            );
            if ($decision === 'reject') {
                if ($close('rejected') !== 1) {
                    throw new HqException('request_invalid');
                }
                Audit::record('settings.reject', 'ok', $ctx + ['details' => $details]);
                return;
            }
            if (!Db::val("SELECT 1 FROM hq_staff WHERE id = ? AND status = 'active'", [(int) $q['requested_by']])) {
                throw new HqException('requester_inactive');
            }
            $n = Db::exec(
                'UPDATE game_tunables SET int_value = ?, updated_at = UTC_TIMESTAMP(), updated_by = ?
                 WHERE name = ? AND int_value = ? AND ? BETWEEN min_value AND max_value',
                [(int) $q['new_value'], 'hq:' . $actor['username'], (string) $q['name'], (int) $q['old_value'], (int) $q['new_value']]
            );
            if ($n !== 1) {
                // Le réglage a changé depuis la demande (ou sort des bornes) : rien n'est écrit, la demande est périmée
                if ($close('stale') !== 1) {
                    throw new HqException('request_invalid');
                }
                Audit::record('settings.stale', 'ok', $ctx + ['details' => $details]);
                $stale = true;
                return;
            }
            if ($close('approved') !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('settings.approve', 'ok', $ctx + ['details' => $details]);
        });
        if ($stale) {
            throw new HqException('setting_stale');
        }
    }

    public static function cancel(array $actor, int $id): void
    {
        Db::tx(function () use ($actor, $id): void {
            $n = Db::exec(
                "UPDATE hq_tunable_requests SET status = 'cancelled', is_pending = NULL, decided_by = ?, decided_at = UTC_TIMESTAMP()
                 WHERE id = ? AND requested_by = ? AND status = 'pending'",
                [(int) $actor['id'], $id, (int) $actor['id']]
            );
            if ($n !== 1) {
                throw new HqException('request_invalid');
            }
            Audit::record('settings.cancel', 'ok', [
                'staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
                'target_type' => 'setting_request', 'target_id' => (string) $id,
            ]);
        });
    }
}
