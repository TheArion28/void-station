<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Db;
use App\Core\Req;
use Hq\Flash;
use Hq\Labels;
use Hq\Security\Audit;
use Hq\Security\GuildDissolutions;
use Hq\Security\GuildModeration;
use Hq\Security\HqException;
use Hq\Security\Rbac;
use Hq\Security\StaffAuth;
use Hq\Security\StepUp;
use Hq\View;

/**
 * Guildes (lot 0.2-4) : consultation (classe A) et modération (classe B : jeton CSRF -> permission -> ressaisie du mot de passe
 * ET du code -> règles -> audit signé). Le HQ ne touche ni aux membres, ni au stock, ni au registre de la guilde.
 * 0.2-5 : dissolution en classe C (un compte demande, un AUTRE approuve) ; le partage du stock est fait par le cron du jeu.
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
             ORDER BY FIELD(g.status, 'dissolving', 'frozen', 'active', 'dissolved'), g.id DESC LIMIT 100",
            $args
        );
        return View::render('guilds', ['staff' => self::actor(), 'rows' => $rows, 'q' => $q]);
    }

    private static function guild(int $id): ?array
    {
        return Db::one(
            "SELECT g.id, g.name, g.status, g.join_mode, g.created_at, g.create_cost, g.dissolved_at, u.username AS creator,
                    g.emblem_symbol, g.emblem_color,
                    COALESCE((SELECT w.metal FROM guild_wallets w WHERE w.guild_id = g.id), 0) AS metal,
                    (SELECT COALESCE(f.last_seen_at, f.last_login_at) FROM guild_members fm JOIN users f ON f.id = fm.user_id
                      WHERE fm.guild_id = g.id AND fm.role = 'founder') AS founder_seen
             FROM guilds g JOIN users u ON u.id = g.created_by WHERE g.id = ?",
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
            // 0.2-5 : dissolution par la modération (classe C)
            'canDissolve' => Rbac::can('hq.guild.dissolve.request'),
            'canApprove' => Rbac::can('hq.guild.dissolve.approve'),
            'dissolveReq' => self::pendingDissolve($gid),
            'shareDays' => (int) (Db::val("SELECT int_value FROM game_tunables WHERE name = 'guild_share_min_days'") ?? 7),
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
        return View::render('guild', self::sheet($g, ['form' => in_array($form, ['rename', 'freeze', 'unfreeze', 'dissolve'], true) ? $form : '']));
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

    /** @return array|null la demande de dissolution en attente (et non échue) de la guilde */
    private static function pendingDissolve(int $gid): ?array
    {
        return Db::one(
            "SELECT r.id, r.reason, r.requested_by, r.created_at, r.expires_at, s.username AS requester FROM hq_dissolve_requests r
             JOIN hq_staff s ON s.id = r.requested_by WHERE r.guild_id = ? AND r.is_pending = 1 AND r.expires_at > UTC_TIMESTAMP()",
            [$gid]
        );
    }

    /** POST /guildes/{id}/dissoudre : demande de dissolution (ressaisie, motif). */
    public function dissolve(string $id = ''): string
    {
        $g = self::guild((int) $id);
        if ($g === null) {
            Flash::set(Labels::error('guild_invalid'));
            redirect('/guildes');
        }
        $gid = (int) $g['id'];
        $reason = self::str('reason');
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            GuildDissolutions::request(self::actor(), $gid, $reason);
        } catch (HqException $ex) {
            $stepup = in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true);
            if (!$stepup) {
                Audit::record('guild.dissolve.request', 'denied', self::ctx($gid) + ['details' => ['reason' => $ex->errorCode]], false);
            }
            return View::render('guild', self::sheet($g, ['error' => Labels::error($ex->errorCode), 'form' => 'dissolve', 'reason' => $reason]), $stepup ? 403 : 422);
        }
        Flash::set('Dissolution demandée. Un autre compte doit l’approuver dans les 24 heures.');
        redirect('/guildes/' . $gid);
    }

    /** @return array|null la demande en attente $id, avec sa guilde */
    private static function dissolveOne(int $id): ?array
    {
        return Db::one(
            "SELECT r.id, r.guild_id, r.reason, r.requested_by, r.created_at, r.expires_at, s.username AS requester,
                    g.name, g.status, COALESCE((SELECT w.metal FROM guild_wallets w WHERE w.guild_id = g.id), 0) AS metal,
                    (SELECT COUNT(*) FROM guild_members m WHERE m.guild_id = g.id) AS members
             FROM hq_dissolve_requests r JOIN hq_staff s ON s.id = r.requested_by JOIN guilds g ON g.id = r.guild_id
             WHERE r.id = ? AND r.is_pending = 1",
            [$id]
        );
    }

    public function dissolveDecisionForm(string $id = ''): string
    {
        $q = self::dissolveOne((int) $id);
        if ($q === null || (int) $q['requested_by'] === (int) self::actor()['id']) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/guildes');
        }
        return View::render('guild_dissolve_decision', ['staff' => self::actor(), 'q' => $q, 'error' => null]);
    }

    public function dissolveDecide(string $id = ''): string
    {
        $q = self::dissolveOne((int) $id);
        if ($q === null) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/guildes');
        }
        // Décision explicite : un champ vide ou inconnu ne vaut jamais approbation (DEC-163)
        $decision = self::str('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return View::render('guild_dissolve_decision', ['staff' => self::actor(), 'q' => $q, 'error' => Labels::error('decision_missing')], 422);
        }
        $gid = (int) $q['guild_id'];
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            GuildDissolutions::decide(self::actor(), (int) $id, $decision);
        } catch (HqException $ex) {
            if (in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true)) {
                return View::render('guild_dissolve_decision', ['staff' => self::actor(), 'q' => $q, 'error' => Labels::error($ex->errorCode)], 403);
            }
            if ($ex->errorCode !== 'dissolve_stale') {
                Audit::record('guild.dissolve.' . $decision, 'denied', self::ctx($gid) + ['details' => ['request' => (int) $id, 'reason' => $ex->errorCode]], false);
            }
            Flash::set(Labels::error($ex->errorCode));
            redirect('/guildes/' . $gid);
        }
        // 0.2-6 : la fiche affiche déjà l'état « dissolution approuvée » (bandeau) : le message ne le répète pas mot pour mot
        Flash::set($decision === 'approve'
            ? 'Votre approbation est enregistrée.'
            : 'Demande de dissolution refusée.');
        redirect('/guildes/' . $gid);
    }

    public function dissolveCancel(string $id = ''): void
    {
        $gid = (int) (Db::val('SELECT guild_id FROM hq_dissolve_requests WHERE id = ?', [(int) $id]) ?? 0);
        try {
            GuildDissolutions::cancel(self::actor(), (int) $id);
            Flash::set('Demande de dissolution retirée.');
        } catch (HqException $ex) {
            Audit::record('guild.dissolve.cancel', 'denied', self::ctx($gid) + ['details' => ['request' => (int) $id, 'reason' => $ex->errorCode]], false);
            Flash::set(Labels::error($ex->errorCode));
        }
        redirect($gid > 0 ? '/guildes/' . $gid : '/guildes');
    }
}
