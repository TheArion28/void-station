<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;

/**
 * CITADEL : stock de métal de la guilde et dons (lot 0.2-2, cahier V1.5 3.3 et 4.3).
 *
 * Un don passe par Station::run('guild_donate') : sous le verrou de la station, l'extraction due est inscrite d'abord, puis,
 * dans la MÊME transaction : verrou de la guilde, contrôle de l'appartenance, plafond journalier (24 h glissantes, toutes guildes
 * confondues : changer de guilde ne remet pas le compteur à zéro), capacité du stock de la guilde, débit du joueur et crédit de
 * la guilde avec la même clé. Tout ou rien.
 * Le client choisit le montant de SON don et un identifiant de requête ; le serveur décide du plafond, de la capacité et du solde.
 * Rejouer le même identifiant ne donne pas deux fois (même clé dans les deux registres).
 * Aucun transfert de la guilde vers un joueur dans ce lot : le métal donné reste à la guilde, même si le joueur la quitte.
 */
final class GuildBank
{
    /** @return array{amount:int, replayed:bool, guild_id:int} */
    public static function donateLocked(int $uid, int $amount, string $donationId, int $now): array
    {
        $key = 'gdon:' . $uid . ':' . $donationId;
        // Rejeu (double clic, nouvel essai réseau) : le résultat déjà inscrit, sans aucun nouveau contrôle ni écriture
        $dup = Db::one("SELECT delta, ref_id FROM ledger_entries WHERE user_id = ? AND idem_key = ?", [$uid, $key]);
        if ($dup !== null) {
            if ((int) $dup['delta'] !== -$amount) {
                throw new LedgerException('idempotency_conflict');
            }
            return ['amount' => $amount, 'replayed' => true, 'guild_id' => (int) $dup['ref_id']];
        }
        $gid = Db::val('SELECT guild_id FROM guild_members WHERE user_id = ?', [$uid]);
        if ($gid === null || $gid === false) {
            throw new GameException('not_in_guild');
        }
        $gid = (int) $gid;
        // Ordre des verrous : station (déjà pris), guilde, membre, portefeuille du joueur, stock de la guilde
        $st = Db::val("SELECT status FROM guilds WHERE id = ? AND status IN ('active', 'frozen', 'dissolving') FOR UPDATE", [$gid]);
        if ($st === null || $st === false) {
            throw new GameException('not_in_guild');
        }
        if ($st === 'frozen') {
            throw new GameException('guild_frozen'); // 0.2-4 : gelée par la modération
        }
        if ($st === 'dissolving') {
            throw new GameException('guild_dissolving'); // 0.2-5 : partage du stock en cours
        }
        if (!Db::val('SELECT 1 FROM guild_members WHERE user_id = ? AND guild_id = ? FOR UPDATE', [$uid, $gid])) {
            throw new GameException('not_in_guild'); // exclu ou parti entre-temps
        }
        Db::val('SELECT metal FROM wallets WHERE user_id = ? FOR UPDATE', [$uid]); // les dons simultanés du joueur passent un par un
        $s = Guild::settings();
        $given = self::givenToday($uid);
        if ($given + $amount > $s['guild_donation_daily_cap']) {
            throw new GameException('donation_cap');
        }
        GuildLedger::open($gid);
        // Lève guild_storage_full (stock plein) ; puis le débit du joueur lève insufficient_funds : tout est annulé
        GuildLedger::applyLocked($gid, $amount, 'donation', $key, $uid, self::capacity($gid));
        Ledger::apply($uid, -$amount, 'guild_donation', $key, 'guild', (string) $gid, 'player', $uid);
        Journal::fact($uid, 'guild_donation', $key, $now, [$amount, $gid]);
        return ['amount' => $amount, 'replayed' => false, 'guild_id' => $gid];
    }

    /** Capacité du stock : réglage général + stock agrandi débloqué par la guilde (0.2-3). */
    public static function capacity(int $gid): int
    {
        $bonus = (int) Db::val("SELECT COALESCE(SUM(value), 0) FROM guild_unlocks WHERE guild_id = ? AND unlock_code = 'storage_bonus'", [$gid]);
        return Guild::settings()['guild_metal_cap'] + $bonus;
    }

    /** Métal donné par le joueur sur les dernières 24 h (registre du joueur, toutes guildes confondues). */
    public static function givenToday(int $uid): int
    {
        return (int) Db::val(
            "SELECT COALESCE(-SUM(delta), 0) FROM ledger_entries
             WHERE user_id = ? AND reason = 'guild_donation' AND created_at > UTC_TIMESTAMP(6) - INTERVAL 1 DAY",
            [$uid]
        );
    }

    /** Vue de la CITADEL pour un membre : stock, plafond, ce que le joueur peut encore donner, contributions. */
    public static function view(int $uid, int $gid): array
    {
        $s = Guild::settings();
        $given = self::givenToday($uid);
        $members = [];
        foreach (Db::all(
            "SELECT u.username, COALESCE(SUM(e.delta), 0) AS total
             FROM guild_members m JOIN users u ON u.id = m.user_id
             LEFT JOIN guild_ledger_entries e ON e.guild_id = m.guild_id AND e.actor_id = m.user_id AND e.reason = 'donation'
             WHERE m.guild_id = ? GROUP BY m.user_id, u.username ORDER BY total DESC, u.username LIMIT 100",
            [$gid]
        ) as $r) {
            $members[] = ['username' => (string) $r['username'], 'total' => (int) $r['total']];
        }
        $recent = [];
        foreach (Db::all(
            "SELECT u.username, e.delta, UNIX_TIMESTAMP(e.created_at) AS at FROM guild_ledger_entries e LEFT JOIN users u ON u.id = e.actor_id
             WHERE e.guild_id = ? AND e.reason = 'donation' ORDER BY e.seq DESC LIMIT 10",
            [$gid]
        ) as $r) {
            $recent[] = ['username' => $r['username'], 'amount' => (int) $r['delta'], 'at' => (int) $r['at']];
        }
        return [
            'metal' => GuildLedger::balance($gid),
            'capacity' => self::capacity($gid),
            'daily_cap' => $s['guild_donation_daily_cap'],
            'given_today' => $given,
            'can_give' => max(0, $s['guild_donation_daily_cap'] - $given),
            'contributions' => $members,
            'recent' => $recent,
        ];
    }
}
