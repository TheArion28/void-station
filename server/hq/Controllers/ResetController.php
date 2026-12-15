<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Req;
use App\Security\RateLimiter;
use App\Security\SecurityLog;
use Hq\Labels;
use Hq\Security\Audit;
use Hq\Security\HqException;
use Hq\Security\Resets;
use Hq\Security\StaffAuth;
use Hq\Security\StaffRules;
use Hq\View;

/**
 * Fin d'une réinitialisation (DEC-056) : page publique, avant toute connexion. Même modèle que les invitations :
 * le code se SAISIT (jamais dans une adresse), réponse identique pour un code inconnu, expiré ou déjà utilisé,
 * plafond par IP, puis choix du nouveau mot de passe et réenregistrement OBLIGATOIRE du second facteur.
 */
final class ResetController
{
    private static function str(string $key): string
    {
        $v = Req::input($key, '');
        return is_string($v) ? $v : '';
    }

    public function codeForm(): string
    {
        return View::render('reset_code', ['error' => null]);
    }

    public function code(): string
    {
        $perIp = 'hq:reset-ip:' . bin2hex(ip_bin());
        if (RateLimiter::tooMany($perIp, 8, 900)) {
            StaffAuth::burn();
            SecurityLog::record('ratelimit', 5);
            return View::render('reset_code', ['error' => Labels::error('invalid_code')], 429);
        }

        $code = StaffRules::normalizeCode(self::str('code'));
        $x = $code === null ? null : Resets::findByCode($code);
        if ($x === null) {
            if ($code === null) {
                StaffAuth::burn();
            }
            RateLimiter::hit($perIp, 8, 900);
            SecurityLog::record('login_fail', 3);
            Audit::record('staff.reset.code', 'denied', ['details' => ['reason' => 'invalid_code']], false);
            return View::render('reset_code', ['error' => Labels::error('invalid_code')], 422);
        }

        RateLimiter::clear($perIp);
        $_SESSION['reset_id'] = (int) $x['id'];
        $_SESSION['reset_at'] = time();
        redirect('/reinitialisation/mot-de-passe');
    }

    public function passwordForm(): string
    {
        return View::render('reset_password', ['error' => null, 'x' => $this->current()]);
    }

    public function password(): string
    {
        $x = $this->current();
        $pw = self::str('password');
        $error = $pw !== self::str('confirm')
            ? 'password_mismatch'
            : StaffAuth::passwordError($pw, (string) $x['username'], (string) $x['email']);
        if ($error !== null) {
            return View::render('reset_password', ['error' => Labels::error($error), 'x' => $x], 422);
        }

        $hash = StaffAuth::hashPassword($pw);
        try {
            $staff = Resets::complete((int) $x['id'], $hash);
        } catch (HqException) {
            unset($_SESSION['reset_id'], $_SESSION['reset_at']);
            return View::render('reset_code', ['error' => Labels::error('reset_invalid')], 422);
        }
        unset($_SESSION['reset_id'], $_SESSION['reset_at']);
        StaffAuth::beginEnrolment((int) $staff['id']);
        redirect('/mfa/enrolement');
    }

    /** Réinitialisation mémorisée dans la session (10 minutes), toujours valable en base. Sinon retour à la saisie du code. */
    private function current(): array
    {
        $id = $_SESSION['reset_id'] ?? null;
        $at = $_SESSION['reset_at'] ?? null;
        if (!is_int($id) || !is_int($at) || time() - $at > 600) {
            unset($_SESSION['reset_id'], $_SESSION['reset_at']);
            redirect('/reinitialisation');
        }
        $x = Resets::findById($id);
        if ($x === null) {
            unset($_SESSION['reset_id'], $_SESSION['reset_at']);
            redirect('/reinitialisation');
        }
        return $x;
    }
}
