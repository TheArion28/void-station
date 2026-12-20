<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use PDOException;
use Throwable;

/**
 * Guildes, lot 0.2-1 (cahier V1.5 3.3 et 3.4). L'identité du joueur vient TOUJOURS de la session (paramètre $uid) ; le client
 * n'envoie qu'un nom, un mode, un pseudo ou des identifiants. Le serveur décide du coût, de la limite et des droits.
 *
 * Verrous, dans cet ordre unique : la ligne de la guilde (FOR UPDATE), puis les lignes de membres, puis les demandes.
 * Toute entrée dans une guilde verrouille la guilde avant de compter ses membres : deux entrées simultanées ne dépassent
 * jamais la limite. Une guilde par joueur : clé primaire de guild_members (une seconde entrée échoue en base, 1062).
 *
 * La création passe par Station::run('guild_create') : sous le verrou de la station, extraction réglée, relais vérifié,
 * débit du registre signé dans la MÊME transaction (un solde insuffisant annule tout, la guilde n'existe pas).
 * Aucun texte libre n'est renvoyé par le serveur, sauf le nom de la guilde et les pseudos des joueurs.
 */
final class Guild
{
    /** @return array<string,int> tous les réglages des guildes (GuildRules::DEFAULTS), bornés */
    public static function settings(): array
    {
        $rows = [];
        $names = array_keys(GuildRules::DEFAULTS);
        $marks = implode(', ', array_fill(0, count($names), '?'));
        foreach (Db::all("SELECT name, int_value FROM game_tunables WHERE name IN ($marks)", $names) as $r) {
            $rows[(string) $r['name']] = (int) $r['int_value'];
        }
        $out = [];
        foreach (array_keys(GuildRules::DEFAULTS) as $name) {
            $out[$name] = GuildRules::setting($name, $rows[$name] ?? null);
        }
        return $out;
    }

    /**
     * Création, appelée par Station::locked (transaction ouverte, station verrouillée, relais déjà vérifié).
     * @return array{id:int, cost:int}
     */
    public static function createLocked(int $uid, string $name, string $mode): array
    {
        if (Db::val('SELECT 1 FROM guild_members WHERE user_id = ? FOR UPDATE', [$uid])) {
            throw new GameException('already_in_guild');
        }
        $cost = self::settings()['guild_create_cost'];
        try {
            Db::exec(
                'INSERT INTO guilds (name, name_key, join_mode, created_by, create_cost) VALUES (?, ?, ?, ?, ?)',
                [$name, GuildRules::key($name), $mode, $uid, $cost]
            );
        } catch (PDOException $ex) {
            if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                throw new GameException('guild_name_taken');
            }
            throw $ex;
        }
        $gid = (int) Db::pdo()->lastInsertId();
        self::insertMember($uid, $gid, 'founder');
        GuildLedger::open($gid); // 0.2-2 : le stock de la CITADEL existe dès la fondation
        self::log($gid, 'created', $uid, null, $mode);
        self::closeOtherPending($uid, null);
        if ($cost > 0) {
            // Lève insufficient_funds : toute la transaction est annulée (pas de guilde, pas de débit)
            Ledger::apply($uid, -$cost, 'guild_create', 'guild_create:' . $gid, 'guild', (string) $gid, 'player', $uid);
        }
        return ['id' => $gid, 'cost' => $cost];
    }

    /** Ce que voit le joueur : sa guilde (ou null), ses invitations reçues, ses demandes envoyées, les réglages. */
    public static function view(int $uid): array
    {
        $s = self::settings();
        $out = [
            'guild' => null,
            'invites' => self::pendingFor($uid, 'invite'),
            'requests' => self::pendingFor($uid, 'request'),
            'settings' => ['create_cost' => $s['guild_create_cost'], 'max_members' => $s['guild_max_members']],
            // 0.2-2 : stock et dons, pour un membre seulement (null hors guilde)
            'citadel' => null,
            // 0.2-3 : événement de guilde en cours ou dernier terminé (null hors guilde ou s'il n'y en a jamais eu)
            'event' => null,
        ];
        $m = Db::one(
            "SELECT g.id, g.name, g.join_mode, g.status, g.emblem_symbol, g.emblem_color, m.role FROM guild_members m
             JOIN guilds g ON g.id = m.guild_id WHERE m.user_id = ? AND g.status IN ('active', 'frozen', 'dissolving')",
            [$uid]
        );
        if ($m === null) {
            return $out;
        }
        $gid = (int) $m['id'];
        $role = (string) $m['role'];
        $members = [];
        foreach (Db::all(
            "SELECT m.user_id, u.username, m.role, UNIX_TIMESTAMP(m.joined_at) AS at FROM guild_members m JOIN users u ON u.id = m.user_id
             WHERE m.guild_id = ? ORDER BY FIELD(m.role, 'founder', 'officer', 'member'), m.joined_at, m.user_id",
            [$gid]
        ) as $r) {
            $members[] = ['id' => (int) $r['user_id'], 'username' => (string) $r['username'], 'role' => (string) $r['role'], 'joined_at' => (int) $r['at']];
        }
        $pending = [];
        if (GuildRules::can($role, 'answer')) {
            foreach (Db::all(
                "SELECT r.id, r.kind, u.username, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), r.expires_at) AS left_s
                 FROM guild_requests r JOIN users u ON u.id = r.user_id
                 WHERE r.guild_id = ? AND r.is_pending = 1 AND r.expires_at > UTC_TIMESTAMP() ORDER BY r.id DESC LIMIT 50",
                [$gid]
            ) as $r) {
                $pending[] = ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'username' => (string) $r['username'], 'expires_in' => max(0, (int) $r['left_s'])];
            }
        }
        $log = [];
        foreach (Db::all(
            'SELECT l.action, a.username AS actor, t.username AS target, l.detail, UNIX_TIMESTAMP(l.created_at) AS at
             FROM guild_log l LEFT JOIN users a ON a.id = l.actor_id LEFT JOIN users t ON t.id = l.target_id
             WHERE l.guild_id = ? ORDER BY l.id DESC LIMIT 20',
            [$gid]
        ) as $r) {
            $log[] = ['action' => (string) $r['action'], 'actor' => $r['actor'], 'target' => $r['target'], 'detail' => $r['detail'], 'at' => (int) $r['at']];
        }
        // 0.2-5 : emblème collectif (débloqué par le réacteur) ; une guilde gelée ou en dissolution n'offre aucune action
        $unlocked = (bool) Db::val("SELECT 1 FROM guild_unlocks WHERE guild_id = ? AND unlock_code = 'emblem_reactor'", [$gid]);
        $idle = $m['status'] !== 'active';
        $out['citadel'] = GuildBank::view($uid, $gid);
        $out['event'] = GuildEvents::view($uid, $gid);
        $out['guild'] = [
            'id' => $gid, 'name' => (string) $m['name'], 'mode' => (string) $m['join_mode'], 'role' => $role,
            // 0.2-4 : guilde gelée par la modération : plus aucune action permise (quitter reste possible)
            'frozen' => $m['status'] === 'frozen',
            // 0.2-5 : dissolution approuvée par la modération, en cours (le cron la termine sous une minute)
            'dissolving' => $m['status'] === 'dissolving',
            'emblem' => $m['emblem_symbol'] === null ? null : ['symbol' => (int) $m['emblem_symbol'], 'color' => (int) $m['emblem_color']],
            'emblem_unlocked' => $unlocked,
            'members' => $members, 'max_members' => $s['guild_max_members'], 'pending' => $pending, 'log' => $log,
            'can' => $idle ? [] : array_values(array_filter(
                ['invite', 'answer', 'cancel', 'kick_member', 'kick_officer', 'set_role', 'transfer', 'set_mode', 'install', 'set_emblem'],
                static fn (string $a): bool => GuildRules::can($role, $a) && ($a !== 'set_emblem' || $unlocked)
            )),
        ];
        return $out;
    }

    /** Guildes actives (20 au plus), par début de nom (forme normalisée) ; les plus peuplées d'abord. */
    public static function search(string $q): array
    {
        $key = GuildRules::key($q);
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $key) . '%';
        $out = [];
        foreach (Db::all(
            "SELECT g.id, g.name, g.join_mode, COUNT(m.user_id) AS n FROM guilds g LEFT JOIN guild_members m ON m.guild_id = g.id
             WHERE g.status = 'active' AND g.name_key LIKE ? GROUP BY g.id ORDER BY n DESC, g.id LIMIT 20",
            [$like]
        ) as $r) {
            $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'mode' => (string) $r['join_mode'], 'members' => (int) $r['n']];
        }
        return ['guilds' => $out, 'max_members' => self::settings()['guild_max_members']];
    }

    /** Entrer dans une guilde ouverte. */
    public static function join(int $uid, int $gid): void
    {
        self::tx(function () use ($uid, $gid): void {
            $g = self::lockGuild($gid);
            if (!GuildRules::canJoinDirectly((string) $g['join_mode'])) {
                throw new GameException('join_closed');
            }
            self::admit($uid, $gid, 'joined', $uid, 'open');
        });
    }

    /** Demander à entrer (guilde « sur demande »). Les fondateurs et officiers sont notifiés. */
    public static function request(int $uid, int $gid): int
    {
        return self::tx(function () use ($uid, $gid): int {
            $g = self::lockGuild($gid);
            if (!GuildRules::acceptsRequests((string) $g['join_mode'])) {
                throw new GameException('join_closed');
            }
            if (Db::val('SELECT 1 FROM guild_members WHERE user_id = ?', [$uid])) {
                throw new GameException('already_in_guild');
            }
            $out = (int) Db::val(
                "SELECT COUNT(*) FROM guild_requests WHERE user_id = ? AND kind = 'request' AND is_pending = 1 AND expires_at > UTC_TIMESTAMP()",
                [$uid]
            );
            if ($out >= GuildRules::MAX_OUTGOING_REQUESTS) {
                throw new GameException('too_many_requests');
            }
            $rid = self::insertRequest($gid, $uid, 'request', $uid, 'already_requested');
            self::log($gid, 'requested', $uid, $uid, null);
            foreach (Db::col("SELECT user_id FROM guild_members WHERE guild_id = ? AND role IN ('founder', 'officer')", [$gid]) as $staff) {
                Journal::notify((int) $staff, 'guild_request', 'greq:' . $rid, self::now(), [$gid]);
            }
            return $rid;
        });
    }

    /** Inviter un joueur par son pseudo (fondateur ou officier). Le joueur invité est notifié. */
    public static function invite(int $uid, string $username): int
    {
        return self::tx(function () use ($uid, $username): int {
            [$gid, $role] = self::lockMine($uid);
            if (!GuildRules::can($role, 'invite')) {
                throw new GameException('forbidden_role');
            }
            $target = Db::val("SELECT id FROM users WHERE username = ? AND status = 'active'", [$username]);
            if ($target === null || $target === false) {
                throw new GameException('unknown_player');
            }
            $target = (int) $target;
            if ($target === $uid) {
                throw new GameException('cannot_target_self');
            }
            if (Db::val('SELECT 1 FROM guild_members WHERE user_id = ?', [$target])) {
                throw new GameException('player_in_guild');
            }
            $n = (int) Db::val(
                "SELECT COUNT(*) FROM guild_requests WHERE guild_id = ? AND kind = 'invite' AND is_pending = 1 AND expires_at > UTC_TIMESTAMP()",
                [$gid]
            );
            if ($n >= GuildRules::MAX_PENDING_INVITES) {
                throw new GameException('too_many_invites');
            }
            $rid = self::insertRequest($gid, $target, 'invite', $uid, 'already_invited');
            self::log($gid, 'invited', $uid, $target, null);
            Journal::notify($target, 'guild_invite', 'ginv:' . $rid, self::now(), [$gid]);
            return $rid;
        });
    }

    /** Répondre : une invitation (par le joueur invité) ou une demande (par un fondateur ou un officier de la guilde). */
    public static function answer(int $uid, int $rid, bool $accept): void
    {
        // Une demande échue est marquée « expirée » et ENREGISTRÉE, puis le refus est signalé (lever dans la transaction l'annulerait)
        $expired = self::tx(function () use ($uid, $rid, $accept): bool {
            $gid = Db::val('SELECT guild_id FROM guild_requests WHERE id = ?', [$rid]);
            if ($gid === null || $gid === false) {
                throw new GameException('request_not_found');
            }
            $gid = (int) $gid;
            self::lockGuild($gid);
            $r = Db::one(
                'SELECT id, user_id, kind, status, expires_at > UTC_TIMESTAMP() AS live FROM guild_requests WHERE id = ? FOR UPDATE',
                [$rid]
            );
            if ($r === null || $r['status'] !== 'pending') {
                throw new GameException('request_not_found');
            }
            $target = (int) $r['user_id'];
            if ($r['kind'] === 'invite') {
                if ($target !== $uid) {
                    throw new GameException('request_not_found'); // l'invitation d'un autre : on ne confirme pas qu'elle existe
                }
            } else {
                $role = Db::val('SELECT role FROM guild_members WHERE user_id = ? AND guild_id = ?', [$uid, $gid]);
                if ($role === null || $role === false) {
                    throw new GameException('request_not_found');
                }
                if (!GuildRules::can((string) $role, 'answer')) {
                    throw new GameException('forbidden_role');
                }
            }
            if ((int) $r['live'] !== 1) {
                self::decide($rid, 'expired', null);
                return true;
            }
            if (!$accept) {
                self::decide($rid, 'declined', $uid);
                self::log($gid, 'declined', $uid, $target, $r['kind']);
                return false;
            }
            self::admit($target, $gid, 'accepted', $uid, (string) $r['kind'], $rid);
            if ($r['kind'] === 'request') {
                Journal::notify($target, 'guild_accepted', 'gacc:' . $rid, self::now(), [$gid]);
            }
            return false;
        });
        if ($expired) {
            throw new GameException('request_expired');
        }
    }

    /** Annuler : une invitation (fondateur ou officier de la guilde) ou sa propre demande. */
    public static function cancel(int $uid, int $rid): void
    {
        self::tx(function () use ($uid, $rid): void {
            $gid = Db::val('SELECT guild_id FROM guild_requests WHERE id = ?', [$rid]);
            if ($gid === null || $gid === false) {
                throw new GameException('request_not_found');
            }
            $gid = (int) $gid;
            self::lockGuild($gid);
            $r = Db::one("SELECT user_id, kind FROM guild_requests WHERE id = ? AND status = 'pending' FOR UPDATE", [$rid]);
            if ($r === null) {
                throw new GameException('request_not_found');
            }
            if ($r['kind'] === 'request') {
                if ((int) $r['user_id'] !== $uid) {
                    throw new GameException('request_not_found');
                }
            } else {
                $role = Db::val('SELECT role FROM guild_members WHERE user_id = ? AND guild_id = ?', [$uid, $gid]);
                if ($role === null || $role === false) {
                    throw new GameException('request_not_found');
                }
                if (!GuildRules::can((string) $role, 'cancel')) {
                    throw new GameException('forbidden_role');
                }
            }
            self::decide($rid, 'cancelled', $uid);
            self::log($gid, 'cancelled', $uid, (int) $r['user_id'], (string) $r['kind']);
        });
    }

    /**
     * Quitter. Le fondateur ne part que seul : la guilde est alors dissoute et son stock partagé (0.2-5, GuildLife) ; sinon il
     * transmet d'abord son rôle à un officier. @return array|null le partage si la guilde est dissoute, sinon null
     */
    public static function leave(int $uid): ?array
    {
        // 0.2-5 : extraction en attente inscrite AVANT (transaction séparée), pour qu'une part ne prenne pas sa place
        if (Db::val("SELECT 1 FROM guild_members WHERE user_id = ? AND role = 'founder'", [$uid])) {
            Station::settle($uid);
        }
        return self::tx(function () use ($uid): ?array {
            [$gid, $role] = self::lockMine($uid, true); // quitter reste possible dans une guilde gelée
            if ($role === 'founder') {
                $n = (int) Db::val('SELECT COUNT(*) FROM guild_members WHERE guild_id = ?', [$gid]);
                if ($n > 1) {
                    throw new GameException('founder_must_transfer');
                }
                $frozen = Db::val('SELECT status FROM guilds WHERE id = ?', [$gid]) === 'frozen';
                return GuildLife::dissolveLocked($gid, 'player', $uid, !$frozen); // gelée : rien n'est partagé
            }
            Db::exec('DELETE FROM guild_members WHERE user_id = ?', [$uid]);
            self::log($gid, 'left', $uid, null, null);
            return null;
        });
    }

    /** 0.2-5 : choisir l'emblème collectif dans le catalogue (fondateur, après la restauration du réacteur). */
    public static function setEmblem(int $uid, mixed $symbol, mixed $color): void
    {
        if (!GuildRules::validEmblem($symbol, $color)) {
            throw new GameException('invalid_value');
        }
        self::tx(function () use ($uid, $symbol, $color): void {
            [$gid, $role] = self::lockMine($uid);
            if (!GuildRules::can($role, 'set_emblem')) {
                throw new GameException('forbidden_role');
            }
            if (!Db::val("SELECT 1 FROM guild_unlocks WHERE guild_id = ? AND unlock_code = 'emblem_reactor'", [$gid])) {
                throw new GameException('emblem_locked');
            }
            $cur = Db::one('SELECT emblem_symbol, emblem_color FROM guilds WHERE id = ?', [$gid]);
            if ($cur !== null && (int) $cur['emblem_symbol'] === $symbol && (int) $cur['emblem_color'] === $color) {
                return; // déjà choisi (double clic) : rien à écrire
            }
            Db::exec('UPDATE guilds SET emblem_symbol = ?, emblem_color = ? WHERE id = ?', [$symbol, $color, $gid]);
            self::log($gid, 'emblem_set', $uid, null, $symbol . ':' . $color);
        });
    }

    /** Exclure un membre (fondateur : officier ou membre ; officier : membre seulement). Le joueur exclu est notifié. */
    public static function kick(int $uid, int $target): void
    {
        self::tx(function () use ($uid, $target): void {
            [$gid, $role] = self::lockMine($uid);
            if ($target === $uid) {
                throw new GameException('cannot_target_self');
            }
            $t = Db::val('SELECT role FROM guild_members WHERE user_id = ? AND guild_id = ? FOR UPDATE', [$target, $gid]);
            if ($t === null || $t === false) {
                throw new GameException('not_a_member');
            }
            if (!GuildRules::canKick($role, (string) $t)) {
                throw new GameException('forbidden_role');
            }
            Db::exec('DELETE FROM guild_members WHERE user_id = ? AND guild_id = ?', [$target, $gid]);
            self::log($gid, 'kicked', $uid, $target, (string) $t);
            $now = self::now();
            Journal::notify($target, 'guild_kicked', 'gkick:' . $gid . ':' . $target . ':' . $now, $now, [$gid]);
        });
    }

    /** Nommer officier ou rétrograder membre (fondateur seulement). */
    public static function setRole(int $uid, int $target, string $newRole): void
    {
        if (!in_array($newRole, ['officer', 'member'], true)) {
            throw new GameException('invalid_value');
        }
        self::tx(function () use ($uid, $target, $newRole): void {
            [$gid, $role] = self::lockMine($uid);
            if (!GuildRules::can($role, 'set_role')) {
                throw new GameException('forbidden_role');
            }
            if ($target === $uid) {
                throw new GameException('cannot_target_self');
            }
            $t = Db::val('SELECT role FROM guild_members WHERE user_id = ? AND guild_id = ? FOR UPDATE', [$target, $gid]);
            if ($t === null || $t === false) {
                throw new GameException('not_a_member');
            }
            if ($t === $newRole) {
                return; // déjà fait (double clic) : rien à écrire
            }
            Db::exec('UPDATE guild_members SET role = ? WHERE user_id = ? AND guild_id = ?', [$newRole, $target, $gid]);
            self::log($gid, 'role_changed', $uid, $target, $newRole);
        });
    }

    /** Transmettre le rôle de fondateur à un officier (le fondateur devient officier). */
    public static function transfer(int $uid, int $target): void
    {
        self::tx(function () use ($uid, $target): void {
            [$gid, $role] = self::lockMine($uid);
            if (!GuildRules::can($role, 'transfer')) {
                throw new GameException('forbidden_role');
            }
            if ($target === $uid) {
                throw new GameException('cannot_target_self');
            }
            $t = Db::val('SELECT role FROM guild_members WHERE user_id = ? AND guild_id = ? FOR UPDATE', [$target, $gid]);
            if ($t === null || $t === false) {
                throw new GameException('not_a_member');
            }
            if ($t !== 'officer') {
                throw new GameException('target_not_officer');
            }
            // Dans cet ordre : un seul fondateur à tout instant (index unique)
            Db::exec("UPDATE guild_members SET role = 'officer' WHERE user_id = ?", [$uid]);
            Db::exec("UPDATE guild_members SET role = 'founder' WHERE user_id = ?", [$target]);
            self::log($gid, 'founder_transferred', $uid, $target, null);
        });
    }

    /** Choisir le mode d'entrée (fondateur). Quitter le mode « sur demande » annule les demandes en attente. */
    public static function setMode(int $uid, string $mode): void
    {
        if (!GuildRules::validMode($mode)) {
            throw new GameException('invalid_value');
        }
        self::tx(function () use ($uid, $mode): void {
            [$gid, $role] = self::lockMine($uid);
            if (!GuildRules::can($role, 'set_mode')) {
                throw new GameException('forbidden_role');
            }
            $cur = (string) Db::val('SELECT join_mode FROM guilds WHERE id = ?', [$gid]);
            if ($cur === $mode) {
                return;
            }
            Db::exec('UPDATE guilds SET join_mode = ? WHERE id = ?', [$mode, $gid]);
            if (!GuildRules::acceptsRequests($mode)) {
                foreach (Db::col("SELECT id FROM guild_requests WHERE guild_id = ? AND kind = 'request' AND is_pending = 1", [$gid]) as $rid) {
                    self::decide((int) $rid, 'cancelled', $uid);
                }
            }
            self::log($gid, 'mode_changed', $uid, null, $mode);
        });
    }

    /** Cron : passe en « expirée » les demandes et invitations échues (200 au plus par passage). */
    public static function expire(): int
    {
        return Db::exec(
            "UPDATE guild_requests SET status = 'expired', is_pending = NULL, decided_at = UTC_TIMESTAMP()
             WHERE is_pending = 1 AND expires_at <= UTC_TIMESTAMP() LIMIT 200"
        );
    }

    // ---------------------------------------------------------------- interne

    /** Fait entrer $target dans la guilde verrouillée $gid (limite, une guilde par joueur, demandes closes, historique). */
    private static function admit(int $target, int $gid, string $action, int $actor, string $detail, ?int $rid = null): void
    {
        if (Db::val('SELECT 1 FROM guild_members WHERE user_id = ? FOR UPDATE', [$target])) {
            throw new GameException($target === $actor ? 'already_in_guild' : 'player_in_guild');
        }
        $n = (int) Db::val('SELECT COUNT(*) FROM guild_members WHERE guild_id = ?', [$gid]);
        if ($n >= self::settings()['guild_max_members']) {
            throw new GameException('guild_full');
        }
        self::insertMember($target, $gid, 'member');
        if ($rid !== null) {
            self::decide($rid, 'accepted', $actor);
        }
        self::closeOtherPending($target, $rid);
        self::log($gid, $action, $actor, $target, $detail);
    }

    private static function insertMember(int $uid, int $gid, string $role): void
    {
        try {
            Db::exec('INSERT INTO guild_members (user_id, guild_id, role) VALUES (?, ?, ?)', [$uid, $gid, $role]);
        } catch (PDOException $ex) {
            if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                throw new GameException('already_in_guild');
            }
            throw $ex;
        }
    }

    /** Le joueur est entré dans une guilde : ses autres invitations et demandes en attente sont annulées. */
    private static function closeOtherPending(int $uid, ?int $except): void
    {
        foreach (Db::col('SELECT id FROM guild_requests WHERE user_id = ? AND is_pending = 1', [$uid]) as $rid) {
            if ((int) $rid !== $except) {
                self::decide((int) $rid, 'cancelled', $uid);
            }
        }
    }

    private static function insertRequest(int $gid, int $target, string $kind, int $by, string $dupCode): int
    {
        // Une demande échue mais pas encore balayée par le cron bloquerait la clé unique : elle est close d'abord
        Db::exec(
            "UPDATE guild_requests SET status = 'expired', is_pending = NULL, decided_at = UTC_TIMESTAMP()
             WHERE guild_id = ? AND user_id = ? AND is_pending = 1 AND expires_at <= UTC_TIMESTAMP()",
            [$gid, $target]
        );
        try {
            Db::exec(
                'INSERT INTO guild_requests (guild_id, user_id, kind, created_by, expires_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL '
                . GuildRules::REQUEST_DAYS . ' DAY)',
                [$gid, $target, $kind, $by]
            );
        } catch (PDOException $ex) {
            if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                throw new GameException($dupCode);
            }
            throw $ex;
        }
        return (int) Db::pdo()->lastInsertId();
    }

    private static function decide(int $rid, string $status, ?int $by): void
    {
        Db::exec(
            'UPDATE guild_requests SET status = ?, is_pending = NULL, decided_at = UTC_TIMESTAMP(), decided_by = ? WHERE id = ? AND is_pending = 1',
            [$status, $by, $rid]
        );
    }

    private static function log(int $gid, string $action, ?int $actor, ?int $target, ?string $detail): void
    {
        Db::exec('INSERT INTO guild_log (guild_id, action, actor_id, target_id, detail) VALUES (?, ?, ?, ?, ?)', [$gid, $action, $actor, $target, $detail]);
    }

    /**
     * Verrouille une guilde active. Une guilde gelée par la modération (0.2-4) refuse toute action (`guild_frozen`), sauf quand
     * $allowFrozen est vrai (quitter la guilde reste toujours possible). @return array{id:int|string, join_mode:string}
     */
    private static function lockGuild(int $gid, bool $allowFrozen = false): array
    {
        $g = Db::one("SELECT id, join_mode, status FROM guilds WHERE id = ? AND status IN ('active', 'frozen', 'dissolving') FOR UPDATE", [$gid]);
        if ($g === null) {
            throw new GameException('guild_not_found');
        }
        if ($g['status'] === 'dissolving') {
            throw new GameException('guild_dissolving'); // 0.2-5 : même quitter attend la fin du partage (une minute au plus)
        }
        if ($g['status'] === 'frozen' && !$allowFrozen) {
            throw new GameException('guild_frozen');
        }
        return $g;
    }

    /**
     * Guilde du joueur, verrouillée (la guilde d'abord, puis la ligne du membre ; relu après le verrou : un départ concurrent
     * est vu). @return array{0:int,1:string}
     */
    private static function lockMine(int $uid, bool $allowFrozen = false): array
    {
        $gid = Db::val('SELECT guild_id FROM guild_members WHERE user_id = ?', [$uid]);
        if ($gid === null || $gid === false) {
            throw new GameException('not_in_guild');
        }
        self::lockGuild((int) $gid, $allowFrozen);
        $role = Db::val('SELECT role FROM guild_members WHERE user_id = ? AND guild_id = ? FOR UPDATE', [$uid, (int) $gid]);
        if ($role === null || $role === false) {
            throw new GameException('not_in_guild');
        }
        return [(int) $gid, (string) $role];
    }

    /** @return list<array> invitations reçues (invite) ou demandes envoyées (request) en attente */
    private static function pendingFor(int $uid, string $kind): array
    {
        $out = [];
        foreach (Db::all(
            "SELECT r.id, g.id AS gid, g.name, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), r.expires_at) AS left_s,
                    (SELECT COUNT(*) FROM guild_members m WHERE m.guild_id = g.id) AS n
             FROM guild_requests r JOIN guilds g ON g.id = r.guild_id
             WHERE r.user_id = ? AND r.kind = ? AND r.is_pending = 1 AND r.expires_at > UTC_TIMESTAMP() AND g.status = 'active'
             ORDER BY r.id DESC LIMIT 20",
            [$uid, $kind]
        ) as $r) {
            $out[] = ['id' => (int) $r['id'], 'guild_id' => (int) $r['gid'], 'guild_name' => (string) $r['name'], 'members' => (int) $r['n'], 'expires_in' => max(0, (int) $r['left_s'])];
        }
        return $out;
    }

    /** Le temps vient de MariaDB, jamais de l'horloge de PHP. */
    private static function now(): int
    {
        return (int) Db::val('SELECT UNIX_TIMESTAMP()');
    }

    /** Transaction avec reprise sur interblocage (comme Station::run). */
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
