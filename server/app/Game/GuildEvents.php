<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use App\Core\Logger;
use PDOException;
use Throwable;

/**
 * Premier événement de guilde : la restauration du réacteur de la CITADEL (lot 0.2-3, cahier V1.5 7.2).
 *
 * - Ouverture AUTOMATIQUE par le cron (décision du 19/12) : guilde active depuis au moins `guild_reactor_min_age_days`, sans
 *   événement ouvert, jamais réussi, dernier échec clos depuis au moins `guild_reactor_retry_hours`, et au moins un membre actif.
 * - Objectif FIGÉ à l'ouverture : membres actifs des 7 jours précédents (active_snapshot), effective = max(1, min(actifs, 20)),
 *   métal = base + pas x (effective - 1), analyses = min(effective, 3). Une entrée, un départ ou une exclusion ensuite ne change
 *   rien (les colonnes ne sont pas modifiables en base).
 * - Membre actif : membre de la guilde à l'ouverture, compte actif, au moins une action de sa propre initiative dans les 7 jours :
 *   calibration, don, réparation du relais (fait ou débit), fondation, action de gestion de guilde, analyse. Une connexion, une
 *   extraction inscrite automatiquement ou une notification ne comptent pas.
 * - Étapes : le métal est réuni dans le stock de la guilde (dons), les analyses sont faites (une par membre), puis un fondateur ou
 *   un officier lance l'installation, qui CONSOMME le métal (registre signé de la guilde, motif reactor_install) et débloque
 *   l'emblème collectif et le stock agrandi. Échec à l'échéance : rien n'est pris ; un nouvel essai s'ouvre plus tard.
 * Verrous : la guilde d'abord (FOR UPDATE), puis l'événement, puis le stock de la guilde (même ordre que les dons).
 */
final class GuildEvents
{
    /** Membres actifs de la guilde sur les 7 jours qui précèdent maintenant (appelé à l'ouverture, guilde verrouillée). */
    public static function activeCount(int $gid): int
    {
        return (int) Db::val(
            "SELECT COUNT(*) FROM guild_members m JOIN users u ON u.id = m.user_id AND u.status = 'active'
             WHERE m.guild_id = ? AND (
                  EXISTS (SELECT 1 FROM game_events e WHERE e.user_id = m.user_id
                           AND e.type IN ('calibration', 'guild_donation', 'relay_repaired') AND e.occurred_at > UTC_TIMESTAMP() - INTERVAL 7 DAY)
               OR EXISTS (SELECT 1 FROM ledger_entries l WHERE l.user_id = m.user_id
                           AND l.reason IN ('repair_relay', 'guild_create') AND l.created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY)
               OR EXISTS (SELECT 1 FROM guild_log g WHERE g.actor_id = m.user_id
                           AND g.action NOT IN ('left', 'event_opened', 'event_failed', 'event_succeeded') AND g.created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY)
               OR EXISTS (SELECT 1 FROM guild_event_analyses a WHERE a.user_id = m.user_id AND a.created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY))",
            [$gid]
        );
    }

    /** Cron : ouvre les événements dus (50 guildes au plus par passage). @return int événements ouverts */
    public static function openDue(): int
    {
        $s = Guild::settings();
        $ids = Db::col(
            "SELECT g.id FROM guilds g
             WHERE g.status = 'active' AND g.created_at <= UTC_TIMESTAMP() - INTERVAL ? DAY
               AND NOT EXISTS (SELECT 1 FROM guild_events e WHERE e.guild_id = g.id AND e.kind = 'reactor' AND (e.status <> 'failed'
                     OR e.closed_at > UTC_TIMESTAMP() - INTERVAL ? HOUR))
             ORDER BY g.id LIMIT 50",
            [$s['guild_reactor_min_age_days'], $s['guild_reactor_retry_hours']]
        );
        $n = 0;
        foreach ($ids as $gid) {
            try {
                if (self::openOne((int) $gid, 'auto') !== null) {
                    $n++;
                }
            } catch (Throwable $ex) {
                Logger::error('guild_event_open_failed', ['guild' => (int) $gid, 'err' => $ex->getMessage()]);
            }
        }
        return $n;
    }

    /** Ouvre l'événement d'une guilde si elle y a droit. @return int|null numéro de l'événement, null si rien n'est ouvert */
    public static function openOne(int $gid, string $origin): ?int
    {
        return self::tx(function () use ($gid, $origin): ?int {
            $s = Guild::settings();
            $g = Db::one(
                "SELECT id FROM guilds WHERE id = ? AND status = 'active' AND created_at <= UTC_TIMESTAMP() - INTERVAL ? DAY FOR UPDATE",
                [$gid, $s['guild_reactor_min_age_days']]
            );
            if ($g === null) {
                return null;
            }
            $blocking = Db::val(
                "SELECT COUNT(*) FROM guild_events WHERE guild_id = ? AND kind = 'reactor'
                   AND (status <> 'failed' OR closed_at > UTC_TIMESTAMP() - INTERVAL ? HOUR)",
                [$gid, $s['guild_reactor_retry_hours']]
            );
            if ((int) $blocking > 0) {
                return null;
            }
            $active = self::activeCount($gid);
            if ($active < 1) {
                return null; // guilde sans activité : pas d'événement (elle n'est pas détruite pour autant)
            }
            $t = GuildRules::reactorTargets($active, $s['guild_reactor_base'], $s['guild_reactor_step']);
            try {
                Db::exec(
                    'INSERT INTO guild_events (guild_id, kind, origin, opened_at, expires_at, active_snapshot, effective_members, metal_target, analyses_target, formula)
                     VALUES (?, \'reactor\', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? DAY, ?, ?, ?, ?, ?)',
                    [$gid, $origin, $s['guild_reactor_days'], min($active, 65535), $t['effective'], $t['metal'], $t['analyses'], GuildRules::REACTOR_FORMULA]
                );
            } catch (PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                    return null; // déjà ouvert par un autre passage
                }
                throw $ex;
            }
            $eid = (int) Db::pdo()->lastInsertId();
            Db::exec("INSERT INTO guild_log (guild_id, action, actor_id, target_id, detail) VALUES (?, 'event_opened', NULL, NULL, ?)", [$gid, 'reactor:' . $t['metal']]);
            self::notifyMembers($gid, 'guild_event_opened', 'gev:' . $eid . ':open', $eid);
            return $eid;
        });
    }

    /** Cron : passe en échec les événements échus (rien n'est pris). @return int événements clos */
    public static function closeExpired(): int
    {
        $n = 0;
        foreach (Db::all('SELECT id, guild_id FROM guild_events WHERE is_open = 1 AND expires_at <= UTC_TIMESTAMP() LIMIT 50') as $e) {
            try {
                $closed = self::tx(function () use ($e): bool {
                    Db::val('SELECT id FROM guilds WHERE id = ? FOR UPDATE', [(int) $e['guild_id']]);
                    $ok = Db::exec(
                        "UPDATE guild_events SET status = 'failed', is_open = NULL, closed_at = UTC_TIMESTAMP()
                         WHERE id = ? AND is_open = 1 AND expires_at <= UTC_TIMESTAMP()",
                        [(int) $e['id']]
                    );
                    if ($ok !== 1) {
                        return false;
                    }
                    Db::exec("INSERT INTO guild_log (guild_id, action, detail) VALUES (?, 'event_failed', 'reactor')", [(int) $e['guild_id']]);
                    self::notifyMembers((int) $e['guild_id'], 'guild_event_failed', 'gev:' . $e['id'] . ':end', (int) $e['id']);
                    return true;
                });
                $n += $closed ? 1 : 0;
            } catch (Throwable $ex) {
                Logger::error('guild_event_close_failed', ['event' => (int) $e['id'], 'err' => $ex->getMessage()]);
            }
        }
        return $n;
    }

    /** Étape « recherche simplifiée » : une analyse par membre et par événement. */
    public static function analyze(int $uid): void
    {
        self::tx(function () use ($uid): void {
            [$gid] = self::lockMember($uid);
            $e = self::lockOpen($gid);
            try {
                Db::exec('INSERT INTO guild_event_analyses (event_id, user_id) VALUES (?, ?)', [(int) $e['id'], $uid]);
            } catch (PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                    throw new GameException('already_analyzed');
                }
                throw $ex;
            }
        });
    }

    /** Installation (fondateur ou officier) : consomme le métal figé, débloque l'emblème et le stock agrandi. */
    public static function install(int $uid): void
    {
        self::tx(function () use ($uid): void {
            [$gid, $role] = self::lockMember($uid);
            if (!GuildRules::can($role, 'install')) {
                throw new GameException('forbidden_role');
            }
            $e = self::lockOpen($gid);
            $eid = (int) $e['id'];
            $done = (int) Db::val('SELECT COUNT(*) FROM guild_event_analyses WHERE event_id = ?', [$eid]);
            if ($done < (int) $e['analyses_target']) {
                throw new GameException('analyses_missing');
            }
            $target = (int) $e['metal_target'];
            if (GuildLedger::balance($gid) < $target) {
                throw new GameException('guild_metal_missing');
            }
            GuildLedger::applyLocked($gid, -$target, 'reactor_install', 'greactor:' . $eid, $uid, GuildBank::capacity($gid));
            Db::exec(
                "UPDATE guild_events SET status = 'succeeded', is_open = NULL, closed_at = UTC_TIMESTAMP(), installed_by = ? WHERE id = ? AND is_open = 1",
                [$uid, $eid]
            );
            $bonus = Guild::settings()['guild_reactor_storage_bonus'];
            Db::exec("INSERT INTO guild_unlocks (guild_id, unlock_code, value, event_id) VALUES (?, 'emblem_reactor', 0, ?)", [$gid, $eid]);
            Db::exec("INSERT INTO guild_unlocks (guild_id, unlock_code, value, event_id) VALUES (?, 'storage_bonus', ?, ?)", [$gid, $bonus, $eid]);
            Db::exec("INSERT INTO guild_log (guild_id, action, actor_id, detail) VALUES (?, 'event_succeeded', ?, 'reactor')", [$gid, $uid]);
            self::notifyMembers($gid, 'guild_event_succeeded', 'gev:' . $eid . ':end', $eid);
        });
    }

    /** Vue de l'événement (ouvert, sinon le dernier terminé) pour un membre. */
    public static function view(int $uid, int $gid): ?array
    {
        $e = Db::one(
            "SELECT id, status, active_snapshot, effective_members, metal_target, analyses_target,
                    GREATEST(0, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), expires_at)) AS left_s, UNIX_TIMESTAMP(closed_at) AS closed
             FROM guild_events WHERE guild_id = ? AND kind = 'reactor' ORDER BY id DESC LIMIT 1",
            [$gid]
        );
        $unlocks = Db::col('SELECT unlock_code FROM guild_unlocks WHERE guild_id = ? ORDER BY unlock_code', [$gid]);
        if ($e === null) {
            return $unlocks === [] ? null : ['status' => null, 'unlocks' => $unlocks];
        }
        $eid = (int) $e['id'];
        return [
            'id' => $eid,
            'status' => (string) $e['status'],
            'active_snapshot' => (int) $e['active_snapshot'],
            'effective_members' => (int) $e['effective_members'],
            'metal_target' => (int) $e['metal_target'],
            'analyses_target' => (int) $e['analyses_target'],
            'analyses_done' => (int) Db::val('SELECT COUNT(*) FROM guild_event_analyses WHERE event_id = ?', [$eid]),
            'my_analysis' => (bool) Db::val('SELECT 1 FROM guild_event_analyses WHERE event_id = ? AND user_id = ?', [$eid, $uid]),
            'expires_in' => $e['status'] === 'open' ? (int) $e['left_s'] : 0,
            'closed_at' => $e['closed'] === null ? null : (int) $e['closed'],
            'unlocks' => $unlocks,
        ];
    }

    // ---------------------------------------------------------------- interne

    /** @return array{0:int,1:string} guilde verrouillée puis ligne du membre */
    private static function lockMember(int $uid): array
    {
        $gid = Db::val('SELECT guild_id FROM guild_members WHERE user_id = ?', [$uid]);
        if ($gid === null || $gid === false) {
            throw new GameException('not_in_guild');
        }
        $st = Db::val("SELECT status FROM guilds WHERE id = ? AND status IN ('active', 'frozen', 'dissolving') FOR UPDATE", [(int) $gid]);
        if ($st === null || $st === false) {
            throw new GameException('not_in_guild');
        }
        if ($st === 'dissolving') {
            throw new GameException('guild_dissolving'); // 0.2-5
        }
        if ($st === 'frozen') {
            throw new GameException('guild_frozen'); // 0.2-4 : gelée par la modération
        }
        $role = Db::val('SELECT role FROM guild_members WHERE user_id = ? AND guild_id = ? FOR UPDATE', [$uid, (int) $gid]);
        if ($role === null || $role === false) {
            throw new GameException('not_in_guild');
        }
        return [(int) $gid, (string) $role];
    }

    /** L'événement ouvert et non échu de la guilde, verrouillé. */
    private static function lockOpen(int $gid): array
    {
        $e = Db::one(
            "SELECT id, metal_target, analyses_target, expires_at > UTC_TIMESTAMP() AS live FROM guild_events
             WHERE guild_id = ? AND is_open = 1 FOR UPDATE",
            [$gid]
        );
        if ($e === null) {
            throw new GameException('no_guild_event');
        }
        if ((int) $e['live'] !== 1) {
            throw new GameException('guild_event_expired');
        }
        return $e;
    }

    private static function notifyMembers(int $gid, string $kind, string $key, int $eid): void
    {
        $at = (int) Db::val('SELECT UNIX_TIMESTAMP()');
        foreach (Db::col('SELECT user_id FROM guild_members WHERE guild_id = ?', [$gid]) as $u) {
            Journal::notify((int) $u, $kind, $key, $at, [$gid, $eid]);
        }
    }

    private static function tx(callable $fn): mixed
    {
        $pdo = Db::pdo();
        for ($try = 1; ; $try++) {
            try {
                $pdo->beginTransaction();
                $r = $fn();
                $pdo->commit();
                return $r;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // 0.2-6 : 1020 (« record has changed since last read », MariaDB 11.6+ avec innodb_snapshot_isolation) se rejoue comme un interblocage
                if ($try < 5 && $ex instanceof PDOException && in_array((int) ($ex->errorInfo[1] ?? 0), [1213, 1205, 1020], true)) {
                    usleep(random_int(20000, 80000) * $try);
                    continue;
                }
                throw $ex;
            }
        }
    }
}
