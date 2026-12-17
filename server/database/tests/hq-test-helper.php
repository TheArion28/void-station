<?php
declare(strict_types=1);

/**
 * Outil des tests du HQ (root sur web-vm-01, via : runuser -u vs-hq -- php hq-test-helper.php ...).
 * N'ecrit AUCUNE entree dans le journal d'audit. Reserve aux scripts de test.
 *   create <pseudo> <role> <mot_de_passe> <enrole 0|1>   -> cree un compte de test (ID=...)
 *   code <pseudo> [decalage_de_pas]                      -> code TOTP courant du compte (secret lu et dechiffre en base)
 *   codefor <secret_base32> [decalage_de_pas]            -> code TOTP pour un secret donne
 *   audit <n>                                            -> ajoute n entrees au journal (test de concurrence)
 *   bgshift <minutes>                                    -> TEST SEULEMENT : recule la fenetre ouverte du compte de secours
 *                                                           de N minutes (comme si le temps avait passe), puis re-scelle
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'hq');
define('LOG_CHANNEL', 'hq');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/hq/.env');

use App\Core\Db;
use Hq\Security\Audit;
use Hq\Security\HqTotp;
use Hq\Security\Secretbox;
use Hq\Security\StaffAuth;

$cmd = (string) ($argv[1] ?? '');
try {
    switch ($cmd) {
        case 'create':
            [$user, $role, $password, $enrolled] = [(string) $argv[2], (string) $argv[3], (string) $argv[4], (string) ($argv[5] ?? '0')];
            Db::exec(
                'INSERT INTO hq_staff (username, email, password_hash, role_id, status)
                 SELECT ?, ?, ?, id, ? FROM hq_roles WHERE slug = ?',
                [$user, $user . '@example.com', StaffAuth::hashPassword($password), $enrolled === '1' ? 'active' : 'pending_mfa', $role]
            );
            $id = (int) Db::val('SELECT id FROM hq_staff WHERE username = ?', [$user]);
            if ($id === 0) {
                echo "ERR role_inconnu\n";
                exit(1);
            }
            if ($enrolled === '1') {
                Db::insert('hq_mfa_totp', [
                    'staff_id' => $id, 'secret_enc' => Secretbox::encrypt(HqTotp::generateSecret()),
                    'last_step' => 0, 'confirmed_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            echo "ID=$id\n";
            break;
        case 'code':
            $enc = Db::val('SELECT m.secret_enc FROM hq_mfa_totp m JOIN hq_staff s ON s.id = m.staff_id WHERE s.username = ?', [(string) $argv[2]]);
            echo HqTotp::code(Secretbox::decrypt((string) $enc), intdiv(time(), 30) + (int) ($argv[3] ?? 0)) . "\n";
            break;
        case 'codefor':
            echo HqTotp::code((string) $argv[2], intdiv(time(), 30) + (int) ($argv[3] ?? 0)) . "\n";
            break;
        case 'audit':
            for ($i = 0, $n = max(1, min(50, (int) ($argv[2] ?? 1))); $i < $n; $i++) {
                Audit::record('test.concurrence', 'ok', ['actor' => 'test', 'details' => ['i' => $i]]);
            }
            echo "OK\n";
            break;
        case 'bgshift':
            $m = max(1, min(240, (int) ($argv[2] ?? 0)));
            Db::tx(function () use ($m): void {
                Db::val('SELECT 1 FROM hq_breakglass WHERE id = 1 FOR UPDATE');
                $n = Db::exec(
                    "UPDATE hq_breakglass SET opened_at = opened_at - INTERVAL ? MINUTE, expires_at = expires_at - INTERVAL ? MINUTE
                     WHERE id = 1 AND state = 'open'",
                    [$m, $m]
                );
                if ($n !== 1) {
                    throw new RuntimeException('aucune_fenetre_ouverte');
                }
                (new ReflectionMethod(\Hq\Security\Breakglass::class, 'reseal'))->invoke(null);
            });
            echo "OK\n";
            break;
        default:
            echo "ERR commande_inconnue\n";
            exit(2);
    }
} catch (Throwable $ex) {
    echo 'ERR ' . $ex::class . ': ' . $ex->getMessage() . "\n";
    exit(2);
}
