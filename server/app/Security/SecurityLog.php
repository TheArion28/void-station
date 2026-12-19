<?php
declare(strict_types=1);

namespace App\Security;

use App\Core\Db;
use App\Core\Logger;
use App\Core\Req;
use Throwable;

/** Événements de sécurité en base (H15). Remplace Firewall::record de Hytale. Autoban : App\Security\IpBan (0.1b-10). */
final class SecurityLog
{
    private const TYPES = ['csrf_fail', 'ratelimit', 'login_fail', '2fa_fail', 'forbidden', 'scan_path'];

    public static function record(string $type, int $score): void
    {
        if (!in_array($type, self::TYPES, true)) {
            $type = 'forbidden';
        }
        try {
            Db::insert('security_events', [
                'profile' => defined('APP_PROFILE') ? APP_PROFILE : 'cli',
                'type' => $type, 'ip' => ip_bin(), 'user_id' => $_SESSION['uid'] ?? null,
                'method' => substr(Req::method(), 0, 8), 'uri' => mb_substr(Req::uri(), 0, 500),
                'ua' => Req::ua(), 'score' => $score,
            ]);
        } catch (Throwable $ex) {
            Logger::error('security_log_failed', ['type' => $type, 'err' => $ex->getMessage()]);
            return;
        }
        // Blocage automatique : étape séparée. Un incident ici ne change jamais la réponse en cours.
        try {
            IpBan::afterEvent(ip_bin());
        } catch (Throwable $ex) {
            Logger::error('autoban_failed', ['type' => $type, 'err' => $ex->getMessage()]);
        }
    }
}
