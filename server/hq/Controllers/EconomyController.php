<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Db;
use App\Core\Req;
use App\Game\AdjustmentRules;
use Hq\Flash;
use Hq\Labels;
use Hq\Security\AdjustmentRequests;
use Hq\Security\Audit;
use Hq\Security\EconomyStats;
use Hq\Security\HqException;
use Hq\Security\Rbac;
use Hq\Security\StaffAuth;
use Hq\Security\StepUp;
use Hq\View;

/**
 * Économie : consultation des joueurs et du registre, ajustements de métal en classe C.
 * Même séquence que la gestion du personnel : jeton CSRF (Router) -> permission -> ressaisie du mot de passe ET du code
 * -> règles métier -> audit. Le HQ ne modifie jamais un solde : il demande, un autre compte approuve, le jeu applique.
 */
final class EconomyController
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

    private static function findPlayer(int $id): ?array
    {
        return Db::one(
            'SELECT u.id, u.username, u.status, u.created_at, u.last_login_at, w.metal, w.seq,
                    s.storage_level, s.storage_target, s.storage_ready_at
             FROM users u LEFT JOIN wallets w ON w.user_id = u.id LEFT JOIN stations s ON s.user_id = u.id WHERE u.id = ?',
            [$id]
        );
    }

    private static function stepupFailed(HqException $ex): bool
    {
        return in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true);
    }

    public function index(): string
    {
        $me = self::actor();

        $q = trim(self::str('q'));
        $qError = false;
        $results = [];
        if ($q !== '') {
            if (preg_match('/^[A-Za-z0-9_-]{1,24}$/', $q) === 1) {
                // « _ » et « % » sont des jokers de LIKE : on les échappe pour chercher le texte tel quel
                $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
                $results = Db::all(
                    'SELECT u.id, u.username, u.status, w.metal FROM users u LEFT JOIN wallets w ON w.user_id = u.id
                     WHERE u.username LIKE ? ORDER BY u.username LIMIT 20',
                    [$like]
                );
            } else {
                $qError = true;
            }
        }

        $open = Db::all(
            "SELECT a.id, a.delta, a.reason, a.status, a.requested_by, a.created_at, a.expires_at, u.username AS player, r.username AS requester
             FROM hq_adjustments a JOIN users u ON u.id = a.user_id JOIN hq_staff r ON r.id = a.requested_by
             WHERE a.status IN ('pending', 'approved') ORDER BY a.id DESC"
        );
        foreach ($open as &$o) {
            $o['mine'] = (int) $o['requested_by'] === (int) $me['id'];
        }
        unset($o);

        $history = Db::all(
            "SELECT a.id, a.delta, a.reason, a.status, a.result_code, a.created_at, a.applied_at, u.username AS player,
                    r.username AS requester, d.username AS decider
             FROM hq_adjustments a JOIN users u ON u.id = a.user_id JOIN hq_staff r ON r.id = a.requested_by
             LEFT JOIN hq_staff d ON d.id = a.decided_by
             WHERE a.status NOT IN ('pending', 'approved') ORDER BY a.id DESC LIMIT 30"
        );
        $runs = Db::all(
            'SELECT id, started_at, status, wallets_checked, entries_checked, anomalies, summary FROM reconciliation_runs ORDER BY id DESC LIMIT 5'
        );

        return View::render('economy', [
            'staff' => $me,
            'q' => $q, 'qError' => $qError, 'results' => $results,
            'open' => $open, 'history' => $history, 'runs' => $runs,
            'unbacked' => EconomyStats::unbacked(),
            'canRequest' => Rbac::can('hq.economy.adjust.request'),
            'canApprove' => Rbac::can('hq.economy.adjust.approve'),
            'max' => AdjustmentRules::MAX,
            'dailyMax' => AdjustmentRules::DAILY_MAX,
        ]);
    }

    public function player(string $id = ''): string
    {
        $me = self::actor();
        $p = self::findPlayer((int) $id);
        if ($p === null) {
            Flash::set(Labels::error('player_invalid'));
            redirect('/economie');
        }
        $entries = Db::all(
            "SELECT e.seq, e.delta, e.balance_after, e.reason, e.actor, e.created_at, s.username AS staff_name
             FROM ledger_entries e LEFT JOIN hq_staff s ON e.actor = 'staff' AND s.id = e.actor_id
             WHERE e.user_id = ? ORDER BY e.seq DESC LIMIT 20",
            [(int) $p['id']]
        );
        $openAdj = Db::one(
            "SELECT id, delta, status FROM hq_adjustments WHERE user_id = ? AND status IN ('pending', 'approved') ORDER BY id DESC LIMIT 1",
            [(int) $p['id']]
        );

        // Consulter les données d'un joueur est lui-même journalisé
        Audit::record('economy.player.view', 'ok', self::ctx() + ['target_type' => 'player', 'target_id' => (string) (int) $p['id']]);

        return View::render('player', [
            'staff' => $me, 'p' => $p, 'entries' => $entries, 'openAdj' => $openAdj,
            'canRequest' => Rbac::can('hq.economy.adjust.request'),
        ]);
    }

    // --- Demande d'ajustement (classe C)

    public function adjustForm(string $id = ''): string
    {
        $me = self::actor();
        $p = self::findPlayer((int) $id);
        if ($p === null || $p['status'] !== 'active' || $p['metal'] === null) {
            Flash::set(Labels::error('player_invalid'));
            redirect('/economie');
        }
        // Une seule demande ouverte par joueur : inutile d'afficher un formulaire qui serait refusé à l'envoi
        if (Db::val("SELECT 1 FROM hq_adjustments WHERE user_id = ? AND status IN ('pending', 'approved') LIMIT 1", [(int) $p['id']])) {
            Flash::set(Labels::error('adjust_open'));
            redirect('/economie');
        }
        return View::render('adjust_form', [
            'staff' => $me, 'p' => $p, 'error' => null, 'delta' => '', 'reason' => '',
            'max' => AdjustmentRules::MAX, 'dailyMax' => AdjustmentRules::DAILY_MAX,
        ]);
    }

    public function adjust(string $id = ''): string
    {
        $me = self::actor();
        $p = self::findPlayer((int) $id);
        if ($p === null) {
            Flash::set(Labels::error('player_invalid'));
            redirect('/economie');
        }
        $delta = self::str('delta');
        $reason = self::str('reason');
        $page = static fn (string $error, int $status) => View::render('adjust_form', [
            'staff' => $me, 'p' => $p, 'error' => $error, 'delta' => $delta, 'reason' => $reason,
            'max' => AdjustmentRules::MAX, 'dailyMax' => AdjustmentRules::DAILY_MAX,
        ], $status);

        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            AdjustmentRequests::request($me, (int) $p['id'], $delta, $reason);
        } catch (HqException $ex) {
            Audit::record('economy.adjust.request', 'denied', self::ctx() + [
                'target_type' => 'player', 'target_id' => (string) (int) $p['id'], 'details' => ['reason' => $ex->errorCode],
            ], false);
            return $page(Labels::error($ex->errorCode), self::stepupFailed($ex) ? 403 : 422);
        }
        Flash::set('Demande déposée. Un autre compte autorisé doit l’approuver, puis le jeu l’applique (moins d’une minute après l’approbation).');
        redirect('/economie');
    }

    public function cancel(string $id = ''): void
    {
        try {
            AdjustmentRequests::cancel(self::actor(), (int) $id);
            Flash::set('Demande retirée.');
        } catch (HqException $ex) {
            Audit::record('economy.adjust.cancel', 'denied', self::ctx() + [
                'target_type' => 'adjustment', 'target_id' => (string) (int) $id, 'details' => ['reason' => $ex->errorCode],
            ], false);
            Flash::set(Labels::error($ex->errorCode));
        }
        redirect('/economie');
    }

    // --- Décision (autre compte, classe C)

    private static function pending(int $id): ?array
    {
        return Db::one(
            "SELECT a.id, a.user_id, a.delta, a.reason, a.requested_by, a.expires_at, u.username AS player, r.username AS requester, w.metal
             FROM hq_adjustments a JOIN users u ON u.id = a.user_id JOIN hq_staff r ON r.id = a.requested_by
             LEFT JOIN wallets w ON w.user_id = a.user_id
             WHERE a.id = ? AND a.status = 'pending' AND a.expires_at > UTC_TIMESTAMP()",
            [$id]
        );
    }

    public function decisionForm(string $id = ''): string
    {
        $me = self::actor();
        $q = self::pending((int) $id);
        if ($q === null || (int) $q['requested_by'] === (int) $me['id']) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/economie');
        }
        return View::render('adjust_decision', ['staff' => $me, 'q' => $q, 'error' => null]);
    }

    public function decide(string $id = ''): string
    {
        $me = self::actor();
        $q = self::pending((int) $id);
        if ($q === null) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/economie');
        }
        // 0.2-4 : décision explicite. Un champ vide ou inconnu ne vaut jamais approbation.
        $decision = self::str('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return View::render('adjust_decision', ['staff' => $me, 'q' => $q, 'error' => Labels::error('decision_missing')], 422);
        }
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            AdjustmentRequests::decide($me, (int) $id, $decision);
        } catch (HqException $ex) {
            if (self::stepupFailed($ex)) {
                return View::render('adjust_decision', ['staff' => $me, 'q' => $q, 'error' => Labels::error($ex->errorCode)], 403);
            }
            Audit::record('economy.adjust.' . $decision, 'denied', self::ctx() + [
                'target_type' => 'adjustment', 'target_id' => (string) (int) $id, 'details' => ['reason' => $ex->errorCode],
            ], false);
            Flash::set(Labels::error($ex->errorCode));
            redirect('/economie');
        }
        Flash::set($decision === 'approve'
            ? 'Ajustement approuvé. Le jeu l’applique dans la minute qui suit ; le résultat apparaît dans l’historique.'
            : 'Demande refusée.');
        redirect('/economie');
    }
}
