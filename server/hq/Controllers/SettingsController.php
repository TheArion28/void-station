<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Db;
use App\Core\Req;
use Hq\Flash;
use Hq\Labels;
use Hq\Security\Audit;
use Hq\Security\HqException;
use Hq\Security\Rbac;
use Hq\Security\StaffAuth;
use Hq\Security\StepUp;
use Hq\Security\TunableRequests;
use Hq\View;

/**
 * Réglages du jeu (lot 0.2-4), classe C : consulter (A), demander un changement (ressaisie, motif), puis un AUTRE compte
 * approuve (ressaisie). Même séquence que les pannes et l'économie : jeton CSRF (Router) -> permission -> ressaisie -> règles -> audit.
 */
final class SettingsController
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

    private static function ctx(string $type, string $id): array
    {
        $a = self::actor();
        return ['staff_id' => StaffAuth::id(), 'actor' => $a['username'] ?? null, 'role' => $a['role_slug'] ?? null,
            'target_type' => $type, 'target_id' => $id];
    }

    private static function page(array $over = [], int $status = 200): string
    {
        $me = self::actor();
        $rows = Db::all('SELECT name, int_value, min_value, max_value, updated_at, updated_by FROM game_tunables ORDER BY name');
        $pending = Db::all(
            "SELECT q.id, q.name, q.old_value, q.new_value, q.reason, q.requested_by, q.expires_at, r.username AS requester
             FROM hq_tunable_requests q JOIN hq_staff r ON r.id = q.requested_by
             WHERE q.status = 'pending' AND q.expires_at > UTC_TIMESTAMP() ORDER BY q.id DESC"
        );
        foreach ($pending as &$p) {
            $p['mine'] = (int) $p['requested_by'] === (int) $me['id'];
        }
        unset($p);
        $history = Db::all(
            "SELECT q.id, q.name, q.old_value, q.new_value, q.status, q.decided_at, r.username AS requester, d.username AS decider
             FROM hq_tunable_requests q JOIN hq_staff r ON r.id = q.requested_by LEFT JOIN hq_staff d ON d.id = q.decided_by
             WHERE q.status <> 'pending' ORDER BY q.id DESC LIMIT 30"
        );
        return View::render('settings', array_merge([
            'staff' => $me, 'rows' => $rows, 'pending' => $pending, 'history' => $history,
            'canRequest' => Rbac::can('hq.settings.request'), 'canApprove' => Rbac::can('hq.settings.approve'),
            'error' => null, 'form' => null, 'value' => '', 'reason' => '',
        ], $over), $status);
    }

    public function index(): string
    {
        $form = self::str('reglage');
        $exists = $form !== '' && Db::val('SELECT 1 FROM game_tunables WHERE name = ?', [$form]);
        return self::page(['form' => $exists ? $form : null]);
    }

    /** POST /reglages/{name} */
    public function request(string $name = ''): string
    {
        $value = self::str('value');
        $reason = self::str('reason');
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            TunableRequests::request(self::actor(), $name, $value, $reason);
        } catch (HqException $ex) {
            $stepup = in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true);
            if (!$stepup) {
                Audit::record('settings.request', 'denied', self::ctx('setting', $name) + ['details' => ['reason' => $ex->errorCode]], false);
            }
            $known = (bool) Db::val('SELECT 1 FROM game_tunables WHERE name = ?', [$name]);
            return self::page(['form' => $known ? $name : null, 'error' => Labels::error($ex->errorCode), 'value' => $value, 'reason' => $reason], $stepup ? 403 : 422);
        }
        Flash::set('Demande déposée. Un autre compte autorisé doit l’approuver ; le réglage change à l’approbation.');
        redirect('/reglages');
    }

    public function cancel(string $id = ''): void
    {
        try {
            TunableRequests::cancel(self::actor(), (int) $id);
            Flash::set('Demande retirée.');
        } catch (HqException $ex) {
            Audit::record('settings.cancel', 'denied', self::ctx('setting_request', (string) (int) $id) + ['details' => ['reason' => $ex->errorCode]], false);
            Flash::set(Labels::error($ex->errorCode));
        }
        redirect('/reglages');
    }

    private static function pendingOne(int $id): ?array
    {
        return Db::one(
            "SELECT q.id, q.name, q.old_value, q.new_value, q.reason, q.requested_by, q.expires_at, r.username AS requester,
                    t.int_value AS current_value, t.min_value, t.max_value
             FROM hq_tunable_requests q JOIN hq_staff r ON r.id = q.requested_by JOIN game_tunables t ON t.name = q.name
             WHERE q.id = ? AND q.status = 'pending' AND q.expires_at > UTC_TIMESTAMP()",
            [$id]
        );
    }

    public function decisionForm(string $id = ''): string
    {
        $q = self::pendingOne((int) $id);
        if ($q === null || (int) $q['requested_by'] === (int) self::actor()['id']) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/reglages');
        }
        return View::render('setting_decision', ['staff' => self::actor(), 'q' => $q, 'error' => null]);
    }

    public function decide(string $id = ''): string
    {
        $q = self::pendingOne((int) $id);
        if ($q === null) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/reglages');
        }
        // 0.2-4 : décision explicite. Un champ vide ou inconnu ne vaut jamais approbation.
        $decision = self::str('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return View::render('setting_decision', ['staff' => self::actor(), 'q' => $q, 'error' => Labels::error('decision_missing')], 422);
        }
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            TunableRequests::decide(self::actor(), (int) $id, $decision);
        } catch (HqException $ex) {
            if (in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true)) {
                return View::render('setting_decision', ['staff' => self::actor(), 'q' => $q, 'error' => Labels::error($ex->errorCode)], 403);
            }
            if ($ex->errorCode !== 'setting_stale') {
                Audit::record('settings.' . $decision, 'denied', self::ctx('setting_request', (string) (int) $id) + ['details' => ['reason' => $ex->errorCode]], false);
            }
            Flash::set(Labels::error($ex->errorCode));
            redirect('/reglages');
        }
        Flash::set($decision === 'approve' ? 'Réglage changé. Le jeu l’applique dès sa prochaine action.' : 'Demande refusée.');
        redirect('/reglages');
    }
}
