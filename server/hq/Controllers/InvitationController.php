<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Req;
use App\Security\RateLimiter;
use App\Security\SecurityLog;
use Hq\Labels;
use Hq\Security\Audit;
use Hq\Security\HqException;
use Hq\Security\Invitations;
use Hq\Security\StaffAuth;
use Hq\Security\StaffRules;
use Hq\View;

/**
 * Acceptation d'une invitation (page publique, avant toute connexion).
 * Le code se SAISIT : il n'est jamais dans une adresse, donc jamais dans un journal d'accès, un historique ou un Referer.
 * Deux étapes : saisie du code, puis choix du mot de passe. L'invitation est mémorisée dans la session (identifiant seulement).
 * Réponse identique pour un code inconnu, expiré, utilisé ou révoqué. Plafonds par IP.
 */
final class InvitationController
{
    private static function str(string $key): string
    {
        $v = Req::input($key, '');
        return is_string($v) ? $v : '';
    }

    public function codeForm(): string
    {
        return View::render('invitation_code', ['error' => null]);
    }

    public function code(): string
    {
        $perIp = 'hq:invite-ip:' . bin2hex(ip_bin());
        if (RateLimiter::tooMany($perIp, 8, 900)) {
            StaffAuth::burn();
            SecurityLog::record('ratelimit', 5);
            return View::render('invitation_code', ['error' => Labels::error('invalid_code')], 429);
        }

        $code = StaffRules::normalizeCode(self::str('code'));
        $inv = $code === null ? null : Invitations::findByCode($code);
        if ($inv === null) {
            if ($code === null) {
                StaffAuth::burn();
            }
            RateLimiter::hit($perIp, 8, 900);
            SecurityLog::record('login_fail', 3);
            Audit::record('staff.invite.code', 'denied', ['details' => ['reason' => 'invalid_code']], false);
            return View::render('invitation_code', ['error' => Labels::error('invalid_code')], 422);
        }

        RateLimiter::clear($perIp);
        unset($_SESSION['invite_pw_ok']);
        $_SESSION['invite_id'] = (int) $inv['id'];
        $_SESSION['invite_at'] = time();
        redirect('/invitation/mot-de-passe');
    }

    public function passwordForm(): string
    {
        $inv = $this->current();
        return View::render('invitation_password', ['error' => null, 'inv' => $inv]);
    }

    public function password(): string
    {
        $inv = $this->current();
        $pw = self::str('password');
        $confirm = self::str('confirm');

        $error = null;
        if ($pw !== $confirm) {
            $error = 'password_mismatch';
        } else {
            $error = StaffAuth::passwordError($pw, (string) $inv['username'], (string) $inv['email']);
        }
        if ($error !== null) {
            return View::render('invitation_password', ['error' => Labels::error($error), 'inv' => $inv], 422);
        }

        // Argon2id calculé AVANT la transaction (il est lent)
        $hash = StaffAuth::hashPassword($pw);
        try {
            $created = Invitations::accept((int) $inv['id'], $hash);
        } catch (HqException $ex) {
            // Invitation révoquée, expirée ou déjà utilisée entre-temps (ou invitant désactivé)
            unset($_SESSION['invite_id'], $_SESSION['invite_at']);
            return View::render('invitation_code', ['error' => Labels::error('invitation_invalid')], 422);
        }

        unset($_SESSION['invite_id'], $_SESSION['invite_at']);
        // Connexion directe vers l'enrôlement du second facteur : le mot de passe vient d'être choisi à l'instant
        StaffAuth::beginEnrolment((int) $created['id']);
        redirect('/mfa/enrolement');
    }

    /** Invitation mémorisée dans la session (10 minutes), toujours valable en base. Sinon retour à la saisie du code. */
    private function current(): array
    {
        $id = $_SESSION['invite_id'] ?? null;
        $at = $_SESSION['invite_at'] ?? null;
        if (!is_int($id) || !is_int($at) || time() - $at > 600) {
            unset($_SESSION['invite_id'], $_SESSION['invite_at']);
            redirect('/invitation');
        }
        $inv = Invitations::findById($id);
        if ($inv === null) {
            unset($_SESSION['invite_id'], $_SESSION['invite_at']);
            redirect('/invitation');
        }
        return $inv;
    }
}
