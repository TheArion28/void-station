<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Security\RateLimiter;
use App\Security\SecurityLog;

/**
 * Ressaisie du mot de passe ET du second facteur avant une action sensible (classes B et C, B6).
 * Réutilise StaffAuth::attempt : même anti-rejeu du TOTP, mêmes codes de secours, même temps de réponse constant.
 * Le compte vérifié DOIT être celui de la session : on ne peut pas confirmer avec les identifiants d'un autre.
 */
final class StepUp
{
    private const MAX = 5;
    private const WINDOW = 900;

    /** @throws HqException stepup_locked | stepup_failed */
    public static function confirm(string $password, string $code): void
    {
        $me = StaffAuth::current();
        if ($me === null) {
            throw new HqException('stepup_failed');
        }
        $ctx = ['staff_id' => (int) $me['id'], 'actor' => $me['username'], 'role' => $me['role_slug']];
        $bucket = 'hq:stepup:' . (int) $me['id'];

        if (RateLimiter::tooMany($bucket, self::MAX, self::WINDOW)) {
            StaffAuth::burn();
            SecurityLog::record('ratelimit', 5);
            Audit::record('staff.stepup', 'denied', $ctx + ['details' => ['reason' => 'blocked']], false);
            throw new HqException('stepup_locked');
        }

        $r = StaffAuth::attempt((string) $me['username'], $password, $code);
        if ($r['status'] !== 'ok' || (int) ($r['staff']['id'] ?? 0) !== (int) $me['id']) {
            RateLimiter::hit($bucket, self::MAX, self::WINDOW);
            $reason = (string) ($r['reason'] ?? 'unexpected');
            SecurityLog::record(in_array($reason, ['bad_code', 'code_replayed'], true) ? '2fa_fail' : 'login_fail', 3);
            Audit::record('staff.stepup', 'denied', $ctx + ['details' => ['reason' => $reason]], false);
            throw new HqException('stepup_failed');
        }

        RateLimiter::clear($bucket);
        if (!empty($r['backup'])) {
            Audit::record('staff.backup_code_used', 'ok', $ctx + ['target_type' => 'staff', 'target_id' => (string) $me['id'], 'details' => ['via' => 'stepup']]);
        }
    }
}
