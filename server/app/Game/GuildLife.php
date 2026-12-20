<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use App\Core\Logger;
use PDOException;
use Throwable;

/**
 * Cycle de vie des guildes (lot 0.2-5, décisions du 20/12) :
 * - succession : un fondateur absent depuis guild_succession_days jours (14) est remplacé par l'officier le plus ancien encore
 *   présent, sinon par le membre le plus ancien encore présent ; l'ancien fondateur devient officier. Personne de présent : rien.
 * - dissolution : par le dernier membre (le fondateur seul qui part) ou par la modération (le HQ met la guilde « dissolving »,
 *   le cron termine ici). Le stock est partagé en parts égales arrondies vers le bas entre les membres présents depuis au moins
 *   guild_share_min_days jours (7) ; chaque part n'est versée que dans la place libre du stock du joueur ; le reste est perdu.
 *   Une guilde gelée (ou gelée au moment où le HQ a approuvé sa dissolution) ne partage rien.
 * Verrous : la guilde d'abord, puis son stock, puis les membres, puis les portefeuilles des joueurs (ordre des numéros).
 * Les extractions en attente des membres sont inscrites AVANT (Station::settle, transactions séparées) : une part n'écrase
 * jamais du métal qu'un joueur avait déjà extrait.
 */
final class GuildLife
{
    /** Cron : remplace les fondateurs absents (50 guildes au plus par passage). @return int successions faites */
    public static function succeedDue(): int
    {
        $days = Guild::settings()['guild_succession_days'];
        $ids = Db::col(
            "SELECT g.id FROM guilds g JOIN guild_members m ON m.guild_id = g.id AND m.role = 'founder' JOIN users u ON u.id = m.user_id
             WHERE g.status = 'active' AND (u.status <> 'active'
                OR COALESCE(u.last_seen_at, u.last_login_at, u.created_at) < UTC_TIMESTAMP() - INTERVAL ? DAY)
             ORDER BY g.id LIMIT 50",
            [$days]
        );
        $n = 0;
        foreach ($ids as $gid) {
            try {
                $n += self::succeedOne((int) $gid) !== null ? 1 : 0;
            } catch (Throwable $ex) {
                Logger::error('guild_succession_failed', ['guild' => (int) $gid, 'err' => $ex->getMessage()]);
            }
        }
        return $n;
    }

    /** Succession d'une guilde si son fondateur est absent. @return int|null le nouveau fondateur, null si rien n'est fait */
    public static function succeedOne(int $gid): ?int
    {
        return self::tx(function () use ($gid): ?int {
            $days = Guild::settings()['guild_succession_days'];
            if (!Db::val("SELECT id FROM guilds WHERE id = ? AND status = 'active' FOR UPDATE", [$gid])) {
                return null; // gelée, en dissolution ou dissoute : la modération décide, pas le cron
            }
            $f = Db::one(
                "SELECT m.user_id, (u.status <> 'active' OR COALESCE(u.last_seen_at, u.last_login_at, u.created_at)
                        < UTC_TIMESTAMP() - INTERVAL ? DAY) AS gone
                 FROM guild_members m JOIN users u ON u.id = m.user_id WHERE m.guild_id = ? AND m.role = 'founder' FOR UPDATE",
                [$days, $gid]
            );
            if ($f === null || (int) $f['gone'] !== 1) {
                return null; // revenu entre-temps
            }
            $next = Db::val(
                "SELECT m.user_id FROM guild_members m JOIN users u ON u.id = m.user_id AND u.status = 'active'
                 WHERE m.guild_id = ? AND m.role <> 'founder'
                   AND COALESCE(u.last_seen_at, u.last_login_at) >= UTC_TIMESTAMP() - INTERVAL ? DAY
                 ORDER BY FIELD(m.role, 'officer', 'member'), m.joined_at, m.user_id LIMIT 1 FOR UPDATE",
                [$gid, $days]
            );
            if ($next === null || $next === false) {
                return null; // personne de présent : la guilde attend
            }
            $old = (int) $f['user_id'];
            $new = (int) $next;
            // Dans cet ordre : un seul fondateur à tout instant (index unique)
            Db::exec("UPDATE guild_members SET role = 'officer' WHERE user_id = ? AND guild_id = ?", [$old, $gid]);
            Db::exec("UPDATE guild_members SET role = 'founder' WHERE user_id = ? AND guild_id = ?", [$new, $gid]);
            Db::exec(
                "INSERT INTO guild_log (guild_id, action, actor_id, target_id, detail) VALUES (?, 'founder_succeeded', NULL, ?, 'auto')",
                [$gid, $new]
            );
            $at = (int) Db::val('SELECT UNIX_TIMESTAMP()');
            Journal::notify($new, 'guild_founder_succeeded', 'gsuc:' . $gid . ':' . $new . ':' . $at, $at, [$gid]);
            Journal::notify($old, 'guild_founder_replaced', 'gsuc:' . $gid . ':' . $old . ':' . $at, $at, [$gid]);
            return $new;
        });
    }

    /** Cron : termine les dissolutions approuvées par le HQ (20 guildes au plus par passage). @return int guildes dissoutes */
    public static function dissolveDue(): int
    {
        $n = 0;
        foreach (Db::col("SELECT id FROM guilds WHERE status = 'dissolving' ORDER BY id LIMIT 20") as $gid) {
            try {
                self::settleMembers((int) $gid);
                $done = self::tx(function () use ($gid): bool {
                    if (Db::val('SELECT status FROM guilds WHERE id = ? FOR UPDATE', [(int) $gid]) !== 'dissolving') {
                        return false;
                    }
                    // État de la guilde quand le HQ a approuvé, écrit avec le passage en « dissolving » (historique en ajout seul)
                    $before = Db::val(
                        "SELECT detail FROM guild_log WHERE guild_id = ? AND action = 'dissolving' ORDER BY id DESC LIMIT 1",
                        [(int) $gid]
                    );
                    self::dissolveLocked((int) $gid, 'hq', null, $before !== 'frozen');
                    return true;
                });
                $n += $done ? 1 : 0;
            } catch (Throwable $ex) {
                Logger::error('guild_dissolve_failed', ['guild' => (int) $gid, 'err' => $ex->getMessage()]);
            }
        }
        return $n;
    }

    /** Inscrit l'extraction en attente de chaque membre (transactions séparées, AVANT la dissolution). */
    public static function settleMembers(int $gid): void
    {
        foreach (Db::col('SELECT user_id FROM guild_members WHERE guild_id = ? ORDER BY user_id', [$gid]) as $uid) {
            try {
                Station::settle((int) $uid);
            } catch (Throwable $ex) {
                // Compte suspendu, par exemple : sa part reste calculée sur son solde inscrit
                Logger::error('guild_dissolve_settle_failed', ['guild' => $gid, 'user' => (int) $uid, 'err' => $ex->getMessage()]);
            }
        }
    }

    /**
     * Dissout la guilde $gid, déjà verrouillée (transaction ouverte) : partage du stock, registres, membres, demandes, événement,
     * historique, notifications. $origin : 'player' (dernier membre) ou 'hq' (modération). $share faux : rien n'est partagé.
     * @return array{stock:int, eligible:int, share:int, paid:int, lost:int}
     */
    public static function dissolveLocked(int $gid, string $origin, ?int $actor, bool $share): array
    {
        if (!Db::pdo()->inTransaction()) {
            throw new LedgerException('no_transaction');
        }
        $s = Guild::settings();
        $stock = (int) (Db::val('SELECT metal FROM guild_wallets WHERE guild_id = ? FOR UPDATE', [$gid]) ?? 0);
        $members = Db::all(
            'SELECT user_id, joined_at <= UTC_TIMESTAMP() - INTERVAL ? DAY AS senior FROM guild_members WHERE guild_id = ? ORDER BY user_id FOR UPDATE',
            [$s['guild_share_min_days'], $gid]
        );
        $eligible = $share ? array_values(array_filter($members, static fn (array $m): bool => (int) $m['senior'] === 1)) : [];
        $parts = GuildRules::shares($stock, count($eligible));
        $key = GuildRules::dissolveKey($gid);
        if ($stock > 0) {
            // Le stock de la guilde est vidé en une écriture (clé « gdis:<guilde>:guild ») ; chaque part est inscrite au registre
            // du joueur (clé « gdis:<guilde>:<joueur> »)
            GuildLedger::applyLocked($gid, -$stock, 'dissolution', $key, $actor, PHP_INT_MAX);
        }
        $at = (int) Db::val('SELECT UNIX_TIMESTAMP()');
        $paid = 0;
        $lost = $parts['remainder'];
        $got = [];
        foreach ($eligible as $m) {
            $uid = (int) $m['user_id'];
            $bal = Db::val('SELECT metal FROM wallets WHERE user_id = ? FOR UPDATE', [$uid]);
            $fit = $bal === null || $bal === false ? ['credit' => 0, 'lost' => $parts['share']] : GuildRules::fit($parts['share'], (int) $bal, Ledger::capacity($uid)); // 0.2-7 : capacité de CE joueur
            if ($fit['credit'] > 0) {
                $pkey = GuildRules::shareKey($gid, $uid);
                Ledger::apply($uid, $fit['credit'], 'guild_dissolve_share', $pkey, 'guild', (string) $gid, 'system');
                Journal::fact($uid, 'guild_share', $pkey, $at, [$fit['credit'], $gid]);
            }
            $paid += $fit['credit'];
            $lost += $fit['lost'];
            $got[$uid] = $fit;
        }
        foreach ($members as $m) {
            $uid = (int) $m['user_id'];
            $f = $got[$uid] ?? ['credit' => 0, 'lost' => 0];
            Journal::notify($uid, 'guild_dissolved', GuildRules::shareKey($gid, $uid), $at, [$gid, $f['credit'], $f['lost']]);
        }
        Db::exec('DELETE FROM guild_members WHERE guild_id = ?', [$gid]);
        Db::exec("UPDATE guilds SET status = 'dissolved', name_key = NULL, dissolved_at = UTC_TIMESTAMP() WHERE id = ?", [$gid]);
        Db::exec(
            "UPDATE guild_requests SET status = 'cancelled', is_pending = NULL, decided_at = UTC_TIMESTAMP(), decided_by = ?
             WHERE guild_id = ? AND is_pending = 1",
            [$actor, $gid]
        );
        Db::exec("UPDATE guild_events SET status = 'failed', is_open = NULL, closed_at = UTC_TIMESTAMP() WHERE guild_id = ? AND is_open = 1", [$gid]);
        Db::exec(
            "INSERT INTO guild_log (guild_id, action, actor_id, target_id, detail) VALUES (?, 'dissolved', ?, NULL, ?)",
            [$gid, $actor, $share ? $origin : $origin . '_noshare']
        );
        return ['stock' => $stock, 'eligible' => count($eligible), 'share' => $parts['share'], 'paid' => $paid, 'lost' => $lost];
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
