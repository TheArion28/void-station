<?php
declare(strict_types=1);

namespace App\Security;

use App\Core\Req;

/**
 * Protection CSRF : jeton de session (renouvelé à la connexion / élévation de privilège),
 * vérifié en temps constant ; requêtes AJAX : en-têtes X-CSRF-Token + X-Requested-With obligatoires ;
 * contrôle Origin / Sec-Fetch-Site en défense en profondeur.
 */
final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = Crypto::token(32);
        }
        return $_SESSION['_csrf'];
    }

    public static function rotate(): void { $_SESSION['_csrf'] = Crypto::token(32); }

    public static function verify(): void
    {
        $site = Req::header('Sec-Fetch-Site');
        if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) {
            self::fail('sec-fetch-site');
        }
        $origin = Req::header('Origin');
        if ($origin !== null && $origin !== 'null') {
            $expected = parse_url((string) app_url(), PHP_URL_HOST);
            if (parse_url($origin, PHP_URL_HOST) !== $expected) {
                self::fail('origin');
            }
        }
        $header = Req::header('X-CSRF-Token');
        if ($header !== null && !Req::isAjax()) {
            self::fail('ajax-header');
        }
        $sent = $header ?? (string) ($_POST['_csrf'] ?? '');
        if ($sent === '' || empty($_SESSION['_csrf']) || !hash_equals($_SESSION['_csrf'], $sent)) {
            self::fail('token');
        }
    }

    private static function fail(string $why): never
    {
        SecurityLog::record('csrf_fail', 10);
        abort(419, 'Jeton de sécurité expiré ou invalide (' . $why . '). Rechargez la page.');
    }
}
