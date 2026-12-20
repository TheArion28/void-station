<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;
use App\Game\GuildRules;
use PDOException;

/**
 * Modération des guildes (lot 0.2-4), classe B : permission hq.guild.moderate, ressaisie du mot de passe et du code (StepUp,
 * vérifiée par le contrôleur AVANT l'appel), motif obligatoire, audit signé dans la même transaction (strict : un audit qui échoue
 * annule l'action).
 * - Renommer : le nouveau nom suit les règles du jeu (GuildRules::validName) et reste unique sur sa forme normalisée.
 * - Geler : plus aucune action de jeu dans la guilde (rejoindre, inviter, donner, analyser, installer…), sauf quitter ; aucun
 *   nouvel événement. Rien n'est effacé ni pris. Dégeler rend la guilde à son état.
 * L'historique de la guilde reçoit une ligne sans acteur (« la modération ») : les membres voient ce qui s'est passé, sans le nom
 * du membre du personnel. Une guilde dissoute n'est jamais touchée (garde aussi en base : déclencheur guilds_guard_update).
 */
final class GuildModeration
{
    /** @return array{name:string, status:string} @throws HqException */
    private static function load(int $gid): array
    {
        $g = Db::one('SELECT name, status FROM guilds WHERE id = ?', [$gid]);
        if ($g === null || !in_array($g['status'], ['active', 'frozen'], true)) { // 0.2-5 : ni dissoute, ni en dissolution
            throw new HqException('guild_invalid');
        }
        return $g;
    }

    private static function ctx(array $actor, int $gid): array
    {
        return ['staff_id' => (int) $actor['id'], 'actor' => $actor['username'], 'role' => $actor['role_slug'],
            'target_type' => 'guild', 'target_id' => (string) $gid];
    }

    /** @throws HqException */
    public static function rename(array $actor, int $gid, string $nameRaw, string $reasonRaw): void
    {
        $name = trim($nameRaw);
        if (!GuildRules::validName($name)) {
            throw new HqException('guild_name_invalid');
        }
        $reason = StaffRules::cleanReason($reasonRaw);
        if ($reason === null) {
            throw new HqException('reason_invalid');
        }
        Db::tx(function () use ($actor, $gid, $name, $reason): void {
            $g = self::load($gid);
            if ($g['name'] === $name) {
                throw new HqException('guild_same_name');
            }
            try {
                $n = Db::exec("UPDATE guilds SET name = ?, name_key = ? WHERE id = ? AND status IN ('active', 'frozen')", [$name, GuildRules::key($name), $gid]);
            } catch (PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                    throw new HqException('guild_name_taken');
                }
                throw $ex;
            }
            if ($n !== 1) {
                throw new HqException('guild_invalid');
            }
            Db::exec("INSERT INTO guild_log (guild_id, action, detail) VALUES (?, 'renamed', 'hq')", [$gid]);
            Audit::record('guild.rename', 'ok', self::ctx($actor, $gid) + ['details' => ['old' => $g['name'], 'new' => $name, 'reason' => $reason]]);
        });
    }

    /** @param bool $freeze vrai : geler ; faux : dégeler @throws HqException */
    public static function setFrozen(array $actor, int $gid, bool $freeze, string $reasonRaw): void
    {
        $reason = StaffRules::cleanReason($reasonRaw);
        if ($reason === null) {
            throw new HqException('reason_invalid');
        }
        Db::tx(function () use ($actor, $gid, $freeze, $reason): void {
            $g = self::load($gid);
            $from = $freeze ? 'active' : 'frozen';
            $to = $freeze ? 'frozen' : 'active';
            if ($g['status'] !== $from) {
                throw new HqException($freeze ? 'guild_already_frozen' : 'guild_not_frozen');
            }
            $n = Db::exec('UPDATE guilds SET status = ? WHERE id = ? AND status = ?', [$to, $gid, $from]);
            if ($n !== 1) {
                throw new HqException('guild_invalid');
            }
            Db::exec('INSERT INTO guild_log (guild_id, action, detail) VALUES (?, ?, \'hq\')', [$gid, $freeze ? 'frozen' : 'unfrozen']);
            Audit::record($freeze ? 'guild.freeze' : 'guild.unfreeze', 'ok', self::ctx($actor, $gid) + ['details' => ['guild' => $g['name'], 'reason' => $reason]]);
        });
    }
}
