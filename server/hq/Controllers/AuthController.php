<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Req;
use App\Security\RateLimiter;
use App\Security\SecurityLog;
use Hq\Security\Audit;
use Hq\Security\Breakglass;
use Hq\Security\HqTotp;
use Hq\Security\StaffAuth;
use Hq\View;

/** Connexion du staff : identifiant + mot de passe + code TOTP dans UN seul formulaire (aucune indication de ce qui a échoué). */
final class AuthController
{
    private const GENERIC = 'Connexion impossible. Vérifiez vos identifiants et votre code.';

    private static function str(string $key): string
    {
        $v = Req::input($key, '');
        return is_string($v) ? $v : '';
    }

    private static function safeIdentifier(string $identifier): string
    {
        return preg_match('/^[A-Za-z0-9_.@+-]{1,190}$/', $identifier) === 1 ? mb_strtolower($identifier) : '[invalide]';
    }

    private function refuse(): string
    {
        return View::render('login', ['error' => self::GENERIC], 401);
    }

    public function loginForm(): string
    {
        if (StaffAuth::check()) {
            redirect('/');
        }
        return View::render('login', ['error' => null]);
    }

    public function login(): string
    {
        $identifier = trim(self::str('identifier'));
        $password = self::str('password');
        $code = trim(self::str('code'));

        // Plafonds : par compte visé ET par IP (5 en 15 min), puis par compte tous appareils confondus (20 par heure)
        $account = hash('sha256', mb_strtolower($identifier));
        $perIp = 'hq:acct-ip:' . substr($account, 0, 24) . ':' . bin2hex(ip_bin());
        $perAccount = 'hq:acct:' . substr($account, 0, 32);

        if (RateLimiter::tooMany($perIp, 5, 900) || RateLimiter::tooMany($perAccount, 20, 3600)) {
            StaffAuth::burn();
            SecurityLog::record('ratelimit', 5);
            Audit::record('staff.login', 'denied', ['details' => ['reason' => 'blocked', 'identifier' => self::safeIdentifier($identifier)]], false);
            return $this->refuse();
        }

        $r = StaffAuth::attempt($identifier, $password, $code);

        if ($r['status'] === 'fail') {
            RateLimiter::hit($perIp, 5, 900);
            RateLimiter::hit($perAccount, 20, 3600);
            SecurityLog::record(in_array($r['reason'], ['bad_code', 'code_replayed'], true) ? '2fa_fail' : 'login_fail', 3);
            Audit::record('staff.login', 'denied', [
                'staff_id' => $r['staff']['id'] ?? null,
                'details' => ['reason' => $r['reason'], 'identifier' => self::safeIdentifier($identifier)],
            ], false);
            return $this->refuse();
        }

        RateLimiter::clear($perIp);
        $staff = $r['staff'];
        $ctx = ['staff_id' => $staff['id'], 'actor' => $staff['username'], 'role' => $staff['role']];

        if ($r['status'] === 'enrol') {
            Audit::record('staff.enrol.start', 'ok', $ctx + ['target_type' => 'staff', 'target_id' => (string) $staff['id']]);
            StaffAuth::beginEnrolment($staff['id']);
            redirect('/mfa/enrolement');
        }

        Audit::record('staff.login', 'ok', $ctx + ['details' => ['backup_code' => (bool) ($r['backup'] ?? false)]]);
        if (!empty($r['backup'])) {
            Audit::record('staff.backup_code_used', 'ok', $ctx + ['target_type' => 'staff', 'target_id' => (string) $staff['id']]);
        }
        if (!empty($r['breakglass'])) {
            // Alerte stricte : si elle ne peut pas être déposée, aucune session n'est ouverte (jamais de secours silencieux)
            Breakglass::alert('bg_login', 'Connexion au compte de secours (un code de secours consomme).', (int) $staff['id']);
        }
        StaffAuth::establish($staff['id']);
        redirect('/');
    }

    public function enrolForm(): string
    {
        $staff = StaffAuth::enrolmentStaff();
        if ($staff === null) {
            redirect('/connexion');
        }
        return $this->enrolPage($staff, null);
    }

    public function enrol(): string
    {
        $staff = StaffAuth::enrolmentStaff();
        if ($staff === null) {
            redirect('/connexion');
        }
        $bucket = 'hq:enrol:' . $staff['id'];
        if (RateLimiter::tooMany($bucket, 5, 900)) {
            SecurityLog::record('ratelimit', 5);
            return $this->enrolPage($staff, 'Trop de tentatives. Réessayez dans quelques minutes.', 429);
        }

        $secret = StaffAuth::enrolmentSecret();
        $step = HqTotp::verify($secret, (string) preg_replace('/\s+/', '', self::str('code')));
        if ($step === null) {
            RateLimiter::hit($bucket, 5, 900);
            SecurityLog::record('2fa_fail', 3);
            return $this->enrolPage($staff, 'Code incorrect. Vérifiez l’heure de votre appareil et réessayez.', 422);
        }

        $codes = StaffAuth::completeEnrolment($staff, $secret, $step);
        RateLimiter::clear($bucket);
        StaffAuth::establish((int) $staff['id']);
        Audit::record('staff.login', 'ok', [
            'staff_id' => $staff['id'], 'actor' => $staff['username'], 'role' => $staff['role_slug'], 'details' => ['after_enrolment' => true],
        ]);

        return View::render('backup', [
            'username' => $staff['username'],
            'codes' => array_map(static fn (string $c): string => rtrim(chunk_split($c, 4, '-'), '-'), $codes),
        ]);
    }

    public function logout(): void
    {
        $staff = StaffAuth::current();
        Audit::record('staff.logout', 'ok', [
            'staff_id' => StaffAuth::id(), 'actor' => $staff['username'] ?? null, 'role' => $staff['role_slug'] ?? null,
        ]);
        StaffAuth::logout();
        redirect('/connexion');
    }

    private function enrolPage(array $staff, ?string $error, int $status = 200): string
    {
        $secret = StaffAuth::enrolmentSecret();
        return View::render('enrol', [
            'username' => $staff['username'],
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'uri' => HqTotp::uri($secret, $staff['username'], 'VOID STATION HQ'),
            'error' => $error,
        ], $status);
    }
}
