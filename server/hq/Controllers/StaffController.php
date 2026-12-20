<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Db;
use App\Core\Req;
use Hq\Flash;
use Hq\Labels;
use Hq\Security\Audit;
use Hq\Security\Breakglass;
use Hq\Security\HqException;
use Hq\Security\Invitations;
use Hq\Security\Rbac;
use Hq\Security\Resets;
use Hq\Security\RoleChanges;
use Hq\Security\StaffAdmin;
use Hq\Security\StaffAuth;
use Hq\Security\StaffRepo;
use Hq\Security\StepUp;
use Hq\View;

/**
 * Gestion du personnel. Chaque action sensible (classes B et C) passe par la même séquence :
 *   1. formulaire de confirmation (GET), qui n'exécute rien ;
 *   2. POST : jeton CSRF (Router) -> permission -> ressaisie du mot de passe ET du code -> règles métier -> audit.
 * La permission et le grade sont relus en base à chaque étape : rien n'est mis en cache dans la session.
 */
final class StaffController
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

    /** Pose le message, journalise l'échec s'il s'agit d'un refus de règle, puis redirige. */
    private static function fail(string $action, HqException $ex, ?string $targetType = null, ?string $targetId = null): never
    {
        Audit::record($action, 'denied', self::ctx() + [
            'target_type' => $targetType, 'target_id' => $targetId, 'details' => ['reason' => $ex->errorCode],
        ], false);
        Flash::set(Labels::error($ex->errorCode));
        redirect('/personnel');
    }

    public function index(): string
    {
        $me = self::actor();
        $weight = (int) ($me['role_weight'] ?? 0);

        $staff = Db::all(
            'SELECT s.id, s.username, s.email, s.status, s.last_login_at, r.slug AS role_slug, r.name AS role_name, r.weight AS role_weight
             FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id ORDER BY r.weight DESC, s.username'
        );
        foreach ($staff as &$s) {
            $s['can_disable'] = $s['status'] !== 'disabled' && (int) $s['id'] !== (int) $me['id'] && $weight > (int) $s['role_weight'];
            $s['can_role'] = $s['status'] === 'active' && (int) $s['id'] !== (int) $me['id'] && $weight > (int) $s['role_weight'];
            $s['can_reset'] = $s['can_disable'];
            // Compte de secours : aucune action depuis le HQ, seulement par la commande SSH (DEC-055)
            $s['bg'] = $s['role_slug'] === Breakglass::ROLE;
            if ($s['bg']) {
                $s['can_disable'] = $s['can_role'] = $s['can_reset'] = false;
            }
        }
        unset($s);

        $invitations = Db::all(
            'SELECT i.id, i.username, i.email, i.expires_at, r.name AS role_name, s.username AS invited_by_name
             FROM hq_invitations i JOIN hq_roles r ON r.id = i.role_id JOIN hq_staff s ON s.id = i.invited_by
             WHERE i.used_at IS NULL AND i.revoked_at IS NULL AND i.expires_at > UTC_TIMESTAMP() ORDER BY i.id DESC'
        );
        $requests = Db::all(
            "SELECT q.id, q.reason, q.created_at, q.expires_at, q.requested_by, t.username AS target_name,
                    f.name AS from_name, n.name AS to_name, u.username AS requested_by_name
             FROM hq_change_requests q
             JOIN hq_staff t ON t.id = q.target_id JOIN hq_roles f ON f.id = q.from_role_id JOIN hq_roles n ON n.id = q.to_role_id
             JOIN hq_staff u ON u.id = q.requested_by
             WHERE q.status = 'pending' AND q.expires_at > UTC_TIMESTAMP() ORDER BY q.id DESC"
        );
        foreach ($requests as &$q) {
            $q['mine'] = (int) $q['requested_by'] === (int) $me['id'];
        }
        unset($q);
        $resets = Db::all(
            "SELECT x.id, x.reason, x.expires_at, x.requested_by, t.username AS target_name, u.username AS requested_by_name
             FROM hq_resets x JOIN hq_staff t ON t.id = x.target_id JOIN hq_staff u ON u.id = x.requested_by
             WHERE x.status = 'pending' AND x.expires_at > UTC_TIMESTAMP() ORDER BY x.id DESC"
        );
        foreach ($resets as &$x) {
            $x['mine'] = (int) $x['requested_by'] === (int) $me['id'];
        }
        unset($x);

        return View::render('staff', [
            'staff' => $me,
            'list' => $staff,
            'invitations' => $invitations,
            'requests' => $requests,
            'resets' => $resets,
            'canResetRequest' => Rbac::can('hq.staff.reset.request'),
            'canResetApprove' => Rbac::can('hq.staff.reset.approve'),
            'canInvite' => Rbac::can('hq.staff.invite'),
            'canRequest' => Rbac::can('hq.staff.role.request'),
            'canApprove' => Rbac::can('hq.staff.role.approve'),
            'canDisable' => Rbac::can('hq.staff.disable'),
        ]);
    }

    // --- Invitation (classe B)

    public function inviteForm(): string
    {
        $me = self::actor();
        return View::render('invite_form', [
            'staff' => $me,
            'roles' => StaffRepo::assignableRoles((int) $me['role_weight']),
            'error' => null,
            'old' => ['username' => '', 'email' => '', 'role' => 0],
        ]);
    }

    public function invite(): string
    {
        $me = self::actor();
        $username = trim(self::str('username'));
        $email = strtolower(trim(self::str('email')));
        $roleId = (int) self::str('role_id');
        $old = ['username' => $username, 'email' => $email, 'role' => $roleId];
        $page = static fn (string $error, int $status) => View::render('invite_form', [
            'staff' => $me, 'roles' => StaffRepo::assignableRoles((int) $me['role_weight']), 'error' => $error, 'old' => $old,
        ], $status);

        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            $code = Invitations::create($me, $username, $email, $roleId);
        } catch (HqException $ex) {
            Audit::record('staff.invite.create', 'denied', self::ctx() + ['details' => ['reason' => $ex->errorCode]], false);
            return $page(Labels::error($ex->errorCode), in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true) ? 403 : 422);
        }

        $role = Db::val('SELECT name FROM hq_roles WHERE id = ?', [$roleId]);
        return View::render('invite_created', [
            'staff' => $me, 'username' => $username, 'roleName' => (string) $role,
            'code' => \Hq\Security\StaffRules::groupCode($code),
            'hours' => (int) (Invitations::TTL / 3600),
        ]);
    }

    public function inviteRevoke(string $id = ''): void
    {
        $me = self::actor();
        try {
            Invitations::revoke($me, (int) $id);
            Flash::set('Invitation révoquée.');
        } catch (HqException $ex) {
            self::fail('staff.invite.revoke', $ex, 'invitation', (string) (int) $id);
        }
        redirect('/personnel');
    }

    // --- Désactivation (classe B)

    public function disableForm(string $id = ''): string
    {
        $me = self::actor();
        $target = StaffRepo::find((int) $id);
        if ($target !== null && Breakglass::protects((int) $target['id'], (string) $target['role_slug'])) {
            Flash::set(Labels::error('bg_protected'));
            redirect('/personnel');
        }
        if ($target === null || (int) $target['id'] === (int) $me['id'] || $target['status'] === 'disabled' || (int) $target['role_weight'] >= (int) $me['role_weight']) {
            Flash::set(Labels::error('target_invalid'));
            redirect('/personnel');
        }
        return View::render('disable_form', ['staff' => $me, 'target' => $target, 'error' => null]);
    }

    public function disable(string $id = ''): string
    {
        $me = self::actor();
        $target = StaffRepo::find((int) $id);
        if ($target === null) {
            Flash::set(Labels::error('target_invalid'));
            redirect('/personnel');
        }
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            StaffAdmin::disable($me, (int) $id);
        } catch (HqException $ex) {
            if (in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true)) {
                return View::render('disable_form', ['staff' => $me, 'target' => $target, 'error' => Labels::error($ex->errorCode)], 403);
            }
            self::fail('staff.disable', $ex, 'staff', (string) (int) $id);
        }
        Flash::set('Compte « ' . $target['username'] . ' » désactivé. Ses sessions sont fermées.');
        redirect('/personnel');
    }

    // --- Changement de grade (classe C)

    public function roleForm(string $id = ''): string
    {
        $me = self::actor();
        $target = StaffRepo::find((int) $id);
        if ($target !== null && Breakglass::protects((int) $target['id'], (string) $target['role_slug'])) {
            Flash::set(Labels::error('bg_protected'));
            redirect('/personnel');
        }
        if ($target === null || (int) $target['id'] === (int) $me['id'] || $target['status'] !== 'active' || (int) $target['role_weight'] >= (int) $me['role_weight']) {
            Flash::set(Labels::error('target_invalid'));
            redirect('/personnel');
        }
        return View::render('role_form', [
            'staff' => $me, 'target' => $target, 'error' => null, 'reason' => '',
            'roles' => StaffRepo::assignableRoles((int) $me['role_weight'], (int) $target['role_id']),
        ]);
    }

    public function roleRequest(string $id = ''): string
    {
        $me = self::actor();
        $target = StaffRepo::find((int) $id);
        if ($target === null) {
            Flash::set(Labels::error('target_invalid'));
            redirect('/personnel');
        }
        $reason = self::str('reason');
        $page = static fn (string $error, int $status) => View::render('role_form', [
            'staff' => $me, 'target' => $target, 'error' => $error, 'reason' => $reason,
            'roles' => StaffRepo::assignableRoles((int) $me['role_weight'], (int) $target['role_id']),
        ], $status);

        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            RoleChanges::request($me, (int) $id, (int) self::str('role_id'), $reason);
        } catch (HqException $ex) {
            Audit::record('staff.role.request', 'denied', self::ctx() + [
                'target_type' => 'staff', 'target_id' => (string) (int) $id, 'details' => ['reason' => $ex->errorCode],
            ], false);
            return $page(Labels::error($ex->errorCode), in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true) ? 403 : 422);
        }
        Flash::set('Demande déposée. Un autre compte autorisé doit l’approuver (valable 24 heures).');
        redirect('/personnel');
    }

    public function decisionForm(string $id = ''): string
    {
        $me = self::actor();
        $q = self::pendingRequest((int) $id);
        if ($q === null || (int) $q['requested_by'] === (int) $me['id']) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/personnel');
        }
        return View::render('decision_form', ['staff' => $me, 'q' => $q, 'error' => null]);
    }

    public function decide(string $id = ''): string
    {
        $me = self::actor();
        $q = self::pendingRequest((int) $id);
        if ($q === null) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/personnel');
        }
        // 0.2-4 : décision explicite. Un champ vide ou inconnu ne vaut jamais approbation.
        $decision = self::str('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return View::render('decision_form', ['staff' => $me, 'q' => $q, 'error' => Labels::error('decision_missing')], 422);
        }
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            RoleChanges::decide($me, (int) $id, $decision);
        } catch (HqException $ex) {
            if (in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true)) {
                return View::render('decision_form', ['staff' => $me, 'q' => $q, 'error' => Labels::error($ex->errorCode)], 403);
            }
            self::fail('staff.role.' . $decision, $ex, 'staff', (string) $q['target_id']);
        }
        Flash::set($decision === 'approve' ? 'Changement de grade approuvé. Les sessions du compte sont fermées.' : 'Demande refusée.');
        redirect('/personnel');
    }

    public function roleCancel(string $id = ''): void
    {
        try {
            RoleChanges::cancel(self::actor(), (int) $id);
            Flash::set('Demande retirée.');
        } catch (HqException $ex) {
            self::fail('staff.role.cancel', $ex, 'change_request', (string) (int) $id);
        }
        redirect('/personnel');
    }

    // --- Réinitialisation d'un membre (classe C, DEC-056)

    public function resetForm(string $id = ''): string
    {
        $me = self::actor();
        $target = StaffRepo::find((int) $id);
        if ($target !== null && Breakglass::protects((int) $target['id'], (string) $target['role_slug'])) {
            Flash::set(Labels::error('bg_protected'));
            redirect('/personnel');
        }
        if ($target === null || (int) $target['id'] === (int) $me['id'] || $target['status'] === 'disabled' || (int) $target['role_weight'] >= (int) $me['role_weight']) {
            Flash::set(Labels::error('target_invalid'));
            redirect('/personnel');
        }
        return View::render('reset_form', ['staff' => $me, 'target' => $target, 'error' => null, 'reason' => '']);
    }

    public function resetRequest(string $id = ''): string
    {
        $me = self::actor();
        $target = StaffRepo::find((int) $id);
        if ($target === null) {
            Flash::set(Labels::error('target_invalid'));
            redirect('/personnel');
        }
        $reason = self::str('reason');
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            Resets::request($me, (int) $id, $reason);
        } catch (HqException $ex) {
            Audit::record('staff.reset.request', 'denied', self::ctx() + [
                'target_type' => 'staff', 'target_id' => (string) (int) $id, 'details' => ['reason' => $ex->errorCode],
            ], false);
            return View::render('reset_form', [
                'staff' => $me, 'target' => $target, 'error' => Labels::error($ex->errorCode), 'reason' => $reason,
            ], in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true) ? 403 : 422);
        }
        Flash::set('Demande de réinitialisation déposée. Un autre compte autorisé doit l’approuver (valable 24 heures).');
        redirect('/personnel');
    }

    public function resetDecisionForm(string $id = ''): string
    {
        $me = self::actor();
        $x = self::pendingReset((int) $id);
        if ($x === null || (int) $x['requested_by'] === (int) $me['id']) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/personnel');
        }
        return View::render('reset_decision', ['staff' => $me, 'x' => $x, 'error' => null]);
    }

    public function resetDecide(string $id = ''): string
    {
        $me = self::actor();
        $x = self::pendingReset((int) $id);
        if ($x === null) {
            Flash::set(Labels::error('request_invalid'));
            redirect('/personnel');
        }
        // 0.2-4 : décision explicite. Un champ vide ou inconnu ne vaut jamais approbation.
        $decision = self::str('decision');
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return View::render('reset_decision', ['staff' => $me, 'x' => $x, 'error' => Labels::error('decision_missing')], 422);
        }
        try {
            StepUp::confirm(self::str('password'), self::str('code'));
            $code = Resets::decide($me, (int) $id, $decision);
        } catch (HqException $ex) {
            if (in_array($ex->errorCode, ['stepup_failed', 'stepup_locked'], true)) {
                return View::render('reset_decision', ['staff' => $me, 'x' => $x, 'error' => Labels::error($ex->errorCode)], 403);
            }
            self::fail('staff.reset.' . $decision, $ex, 'staff', (string) $x['target_id']);
        }
        if ($code === null) {
            Flash::set('Demande de réinitialisation refusée.');
            redirect('/personnel');
        }
        return View::render('reset_created', [
            'staff' => $me, 'username' => (string) $x['target_name'],
            'code' => \Hq\Security\StaffRules::groupCode($code), 'hours' => (int) (Resets::CODE_TTL / 3600),
        ]);
    }

    public function resetCancel(string $id = ''): void
    {
        try {
            Resets::cancel(self::actor(), (int) $id);
            Flash::set('Demande de réinitialisation retirée.');
        } catch (HqException $ex) {
            self::fail('staff.reset.cancel', $ex, 'reset_request', (string) (int) $id);
        }
        redirect('/personnel');
    }

    private static function pendingReset(int $id): ?array
    {
        return Db::one(
            "SELECT x.id, x.target_id, x.reason, x.requested_by, x.expires_at, t.username AS target_name, r.name AS role_name,
                    u.username AS requested_by_name
             FROM hq_resets x
             JOIN hq_staff t ON t.id = x.target_id JOIN hq_roles r ON r.id = t.role_id JOIN hq_staff u ON u.id = x.requested_by
             WHERE x.id = ? AND x.status = 'pending' AND x.expires_at > UTC_TIMESTAMP()",
            [$id]
        );
    }

    private static function pendingRequest(int $id): ?array
    {
        return Db::one(
            "SELECT q.id, q.target_id, q.reason, q.requested_by, q.expires_at, t.username AS target_name,
                    f.name AS from_name, n.name AS to_name, u.username AS requested_by_name
             FROM hq_change_requests q
             JOIN hq_staff t ON t.id = q.target_id JOIN hq_roles f ON f.id = q.from_role_id JOIN hq_roles n ON n.id = q.to_role_id
             JOIN hq_staff u ON u.id = q.requested_by
             WHERE q.id = ? AND q.status = 'pending' AND q.expires_at > UTC_TIMESTAMP()",
            [$id]
        );
    }
}
