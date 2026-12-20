<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Db;
use App\Core\Req;
use Hq\Flash;
use Hq\Labels;
use Hq\Security\Audit;
use Hq\Security\GuildModeration;
use Hq\Security\HqException;
use Hq\Security\Rbac;
use Hq\Security\StaffAuth;
use Hq\Security\StepUp;
use Hq\View;

/**
 * Guildes (lot 0.2-4) : consultation (classe A) et modération (classe B : jeton CSRF -> permission -> ressaisie du mot de passe
 * ET du code -> règles -> audit signé). Le HQ ne touche ni aux membres, ni au stock, ni au registre de la guilde.
 */
final class GuildsController
{
    private static function str(string $key): string
    {
        $v = Req::input($key, '');
        return is_string($v) ? $v : '';
    }

    private static function actor(): array
    {
        return (array) StaffAuth::current();
    }

    private static function ctx(int $gid): array
    {
        $a = self::actor();
        return ['staff_id' => StaffAuth::id(), 'actor' => $a['username'] ?? null, 'role' => $a['role_slug'] ?? null,
            'target_type' => 'guild', 'target_id' => (string) $gid];
    }

    public function index(): string
    {
        $q = trim(self::str('q'));
        $where = '';
        $args = [];
        if ($q !== '') {
            $where = 'WHERE g.name LIKE ?';
            $args[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 24)) . '%';
        }
        $rows = Db::all(
            "SELECT g.id, g.name, g.status, g.join_mode, g.created_at, u.username AS creator,
                    (SELECT COUNT(*) FROM guild_members m WHERE m.guild_id = g.id) AS members,
                    COALESCE((SELECT w.metal FROM guild_wallets w WHERE w.guild_id = g.id), 0) AS metal,
                    (SELECT e.status FROM guild_events e WHERE e.guild_id = g.id ORDER BY e.id DESC LIMIT 1) AS event
             FROM guilds g JOIN users u ON u.id = g.created_by $where
             ORDER BY FIELD(g.status, 'frozen', 'active', 'dissolved'), g.id DESC LIMIT 100",
            $args
        );
        return View::render('guilds', ['staff' => self::actor(), 'rows' => $rows, 'q' => $q]);
    }

    private static function guild(int $id): ?array
    {
        return Db::one(
            'SELECT g.id, g.name, g.status, g.join_mode, g.created_at, g.create_cost, g.dissolved_at, u.username AS creator,
                    COALESCE((SELECT w.metal FROM guild_wallets w WHERE w.guild_id = g.id), 0) AS metal
             FROM guilds g JOIN users u ON u.id = g.created_by WHERE g.id = ?',
            [$id]
        );
    }

    /** @return array variables de la fiche d'une guilde */
    private static function sheet(array $g, array $over = []): array
    {
        $gid = (int) $g['id'];
        return array_merge([
            'staff' => self::actor(), 'g' => $g,
            'members' => Db::all(
                "SELECT u.username, u.status, m.role, m.joined_at FROM guild_members m JOIN users u ON u.id = m.user_id
                 WHERE m.guild_id = ? ORDER BY FIELD(m.role, 'founder', 'officer', 'member'), m.joined_at",
                [$gid]
            ),
            'events' => Db::all(
                'SELECT id, status, opened_at, expires_at, closed_at, active_snapshot, effective_members, metal_target, analyses_target
                 FROM guild_events WHERE guild_id = ? ORDER BY id DESC LIMIT 10',
                [$gid]
            ),
            'unlocks' => Db::col('SELECT unlock_code FROM guild_unlocks WHERE guild_id = ? ORDER BY unlock_code', [$gid]),
            'log' => Db::all(
                'SELECT l.action, a.username AS actor, t.username AS target, l.detail, l.created_at FROM guild_log l
                 LEFT JOIN users a ON a.id = l.actor_id LEFT JOIN users t ON t.id = l.target_id
                 WHERE l.guild_id = ? ORDER BY l.id DESC LIMIT 40',
                [$gid]
            ),
            'canModerate' => Rbac::can('hq.guild.moderate'),
            'error' => null, 'form' => '', 'name' => '', 'reason' => '',
        ], $over);
    }

    public function show(string $id = ''): string
    {
        $g = self::guild((int) $id);
        if ($g === null) {
            Flash::set(Labels::error('guild_invalid'));
            redirect('/guildes');
        }
        $form = self::str('action');
        return View::render('guild', self::sheet($g, ['form' => in_array($form, ['rename', 'freeze', 'unfreeze'], true) ? $form : '']));
    }

    public function rename(string $id = ''): string
    {
        return $this->moderate($id, 'rename');
    }

    public function freeze(string $id = ''): string
    {
        return $this->moderate($id, 'freeze');
    }

    public function unfreeze(string $id = ''): string
    {
        return $this->moderate($id, 'unfreeze');
    }

    /** POST /guildes/{id}/renommer | /geler | /degeler */
    private function moderate(string $id, string $action): string
    {
        $g = self::guild((int) $id);
        if ($g === null || !in_array($action, ['rename', 'freeze', 'unfreeze'], true)) {
            Flash::set(Labels::error('guild_invalid'));
            redirect('/guildes');
        }
        $gid = (int) $g['id'];
        $name = self::str('name');
        $reason = self::str('reason');
        $audit = ['rename' => 'guild.rename', 'freeze' => 'guild.freeze', 'unfreeze' => 'guild.unfreeze'][$action];
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            if ($action === 'rename') {
                GuildModeration::rename(self::actor(), $gid, $name, $reason);
            } else {
                GuildModeration::setFrozen(self::actor(), $gid, $action === 'freeze', $reason);
            }
        } catch (HqException $ex) {
            $stepup = in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true);
            if (!$stepup) {
                Audit::record($audit, 'denied', self::ctx($gid) + ['details' => ['reason' => $ex->errorCode]], false);
            }
            // La fiche est réaffichée avec l'erreur et les champs saisis (jamais le mot de passe ni le code)
            return View::render('guild', self::sheet($g, [
                'error' => Labels::error($ex->errorCode), 'form' => $action, 'name' => $name, 'reason' => $reason,
            ]), $stepup ? 403 : 422);
        }
        Flash::set(['rename' => 'Guilde renommée. Ses membres le voient dans l’historique.', 'freeze' => 'Guilde gelée : plus aucune action n’y est possible, sauf la quitter.',
            'unfreeze' => 'Guilde dégelée.'][$action]);
        redirect('/guildes/' . $gid);
    }
}
