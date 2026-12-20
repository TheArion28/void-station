<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Db;
use App\Core\Req;
use Hq\Flash;
use Hq\Labels;
use Hq\Security\Audit;
use Hq\Security\FaultRequests;
use Hq\Security\HqException;
use Hq\Security\Rbac;
use Hq\Security\StaffAuth;
use Hq\Security\StepUp;
use Hq\View;

/**
 * Pannes de réacteur : consultation, demande, décision. Même séquence que l'économie et le personnel : jeton CSRF (Router) ->
 * permission -> ressaisie du mot de passe ET du code -> règles métier -> audit. Le HQ demande, un autre compte approuve,
 * le jeu active.
 */
final class FaultController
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

    private static function ctx(): array
    {
        $a = self::actor();
        return ['staff_id' => StaffAuth::id(), 'actor' => $a['username'] ?? null, 'role' => $a['role_slug'] ?? null];
    }

    private static function stepupFailed(HqException $ex): bool
    {
        return in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true);
    }

    private static function findPlayer(int $id): ?array
    {
        return Db::one(
            'SELECT u.id, u.username, u.status FROM users u JOIN stations s ON s.user_id = u.id WHERE u.id = ?',
            [$id]
        );
    }

    public function index(): string
    {
        $me = self::actor();
        $open = Db::all(
            "SELECT f.id, f.duration_min, f.reason, f.status, f.requested_by, f.expires_at,
                    UNIX_TIMESTAMP(f.fault_until) - UNIX_TIMESTAMP() AS left_s, f.fault_from IS NOT NULL AS started,
                    u.username AS player, r.username AS requester
             FROM station_faults f JOIN users u ON u.id = f.user_id JOIN hq_staff r ON r.id = f.requested_by
             WHERE f.status = 'pending' OR (f.status = 'approved' AND (f.fault_until IS NULL OR f.fault_until > UTC_TIMESTAMP()))
             ORDER BY f.id DESC"
        );
        foreach ($open as &$o) {
            $o['mine'] = (int) $o['requested_by'] === (int) $me['id'];
        }
        unset($o);

        $history = Db::all(
            "SELECT f.id, f.duration_min, f.reason, f.status, f.result_code, u.username AS player, r.username AS requester, d.username AS decider
             FROM station_faults f JOIN users u ON u.id = f.user_id JOIN hq_staff r ON r.id = f.requested_by
             LEFT JOIN hq_staff d ON d.id = f.decided_by
             WHERE f.status NOT IN ('pending', 'approved') OR (f.status = 'approved' AND f.fault_until <= UTC_TIMESTAMP())
             ORDER BY f.id DESC LIMIT 30"
        );

        return View::render('faults', [
            'staff' => $me, 'open' => $open, 'history' => $history,
            'canRequest' => Rbac::can('hq.station.fault.request'),
            'canApprove' => Rbac::can('hq.station.fault.approve'),
        ]);
    }

    public function form(string $id = ''): string
    {
        $me = self::actor();
        $p = self::findPlayer((int) $id);
        if ($p === null || $p['status'] !== 'active') {
            Flash::set(Labels::error('player_invalid'));
            redirect('/pannes');
        }
        if (Db::val("SELECT 1 FROM station_faults WHERE user_id = ? AND status IN ('pending', 'approved') LIMIT 1", [(int) $p['id']])) {
            Flash::set(Labels::error('fault_open'));
            redirect('/pannes');
        }
        return View::render('fault_form', ['staff' => $me, 'p' => $p, 'error' => null, 'minutes' => '90', 'reason' => '']);
    }

    public function request(string $id = ''): string
    {
        $me = self::actor();
        $p = self::findPlayer((int) $id);
        if ($p === null) {
            Flash::set(Labels::error('player_invalid'));
            redirect('/pannes');
        }
        $minutes = self::str('minutes');
        $reason = self::str('reason');
        $page = static fn (string $error, int $status) => View::render('fault_form', [
            'staff' => $me, 'p' => $p, 'error' => $error, 'minutes' => $minutes, 'reason' => $reason,
        ], $status);

        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            FaultRequests::request($me, (int) $p['id'], $minutes, $reason);
        } catch (HqException $ex) {
            Audit::record('station.fault.request', 'denied', self::ctx() + [
                'target_type' => 'player', 'target_id' => (string) (int) $p['id'], 'details' => ['reason' => $ex->errorCode],
            ], false);
            return $page(Labels::error($ex->errorCode), self::stepupFailed($ex) ? 403 : 422);
        }
        Flash::set('Demande déposée. Un autre compte autorisé doit l’approuver ; le jeu l’active ensuite en moins d’une minute.');
        redirect('/pannes');
    }

    public function cancel(string $id = ''): void
    {
        try {
            FaultRequests::cancel(self::actor(), (int) $id);
            Flash::set('Demande retirée.');
        } catch (HqException $ex) {
            Audit::record('station.fault.cancel', 'denied', self::ctx() + [
                'target_type' => 'fault', 'target_id' => (string) (int) $id, 'details' => ['reason' => $ex->errorCode],
            ], false);
            Flash::set(Labels::error($ex->errorCode));
        }
        redirect('/pannes');
    }

    private static function pending(int $id): ?array
    {
        return Db::one(
            "SELECT f.id, f.user_id, f.duration_min, f.reason, f.requested_by, f.expires_at, u.username AS player, r.username AS requester
             FROM station_faults f JOIN users u ON u.id = f.user_id JOIN hq_staff r ON r.id = f.requested_by
             WHERE f.id = ? AND f.status = 'pending' AND f.expires_at > UTC_TIMESTAMP()",
            [$id]
        );
    }

    public function decisionForm(string $id = ''): string
    {
        $me = self::actor();
        $q = self::pending((int) $id);
        if ($q === null || (int) $q['requested_by'] === (int) $me['id']) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/pannes');
        }
        return View::render('fault_decision', ['staff' => $me, 'q' => $q, 'error' => null]);
    }

    public function decide(string $id = ''): string
    {
        $me = self::actor();
        $q = self::pending((int) $id);
        if ($q === null) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/pannes');
        }
        // 0.2-4 : décision explicite. Un champ vide ou inconnu ne vaut jamais approbation.
        $decision = self::str('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return View::render('fault_decision', ['staff' => $me, 'q' => $q, 'error' => Labels::error('decision_missing')], 422);
        }
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            FaultRequests::decide($me, (int) $id, $decision);
        } catch (HqException $ex) {
            if (self::stepupFailed($ex)) {
                return View::render('fault_decision', ['staff' => $me, 'q' => $q, 'error' => Labels::error($ex->errorCode)], 403);
            }
            Audit::record('station.fault.' . $decision, 'denied', self::ctx() + [
                'target_type' => 'fault', 'target_id' => (string) (int) $id, 'details' => ['reason' => $ex->errorCode],
            ], false);
            Flash::set(Labels::error($ex->errorCode));
            redirect('/pannes');
        }
        Flash::set($decision === 'approve'
            ? 'Panne approuvée. Le jeu l’active dans la minute qui suit ; l’état apparaît dans la liste.'
            : 'Demande refusée.');
        redirect('/pannes');
    }
}
