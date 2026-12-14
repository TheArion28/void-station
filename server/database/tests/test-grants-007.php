<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-007.php game   puis   php test-grants-007.php hq
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', $argv[1] ?? 'game');
require BASE_PATH . '/app/bootstrap.php';
App\Core\Config::load(BASE_PATH . '/config/' . APP_PROFILE . '/.env');
use App\Core\Db;

$hq = APP_PROFILE === 'hq';
$t = function (string $label, callable $fn, bool $attendu): void {
    try { $fn(); $ok = true; } catch (Throwable) { $ok = false; }
    printf("[%s] %-52s %s\n", APP_PROFILE, $label, $ok === $attendu ? 'OK' : 'ECHEC');
};
// Le compte du jeu n'a aucun droit sur le HQ
$t('hq_staff : lecture', fn() => Db::val('SELECT COUNT(*) FROM hq_staff'), $hq);
$t('hq_mfa_totp : lecture du secret chiffre', fn() => Db::val('SELECT secret_enc FROM hq_mfa_totp LIMIT 1'), $hq);
$t('hq_sessions : lecture (identifiants de session HQ)', fn() => Db::val('SELECT id FROM hq_sessions LIMIT 1'), $hq);
$t('hq_audit_log : lecture', fn() => Db::val('SELECT COUNT(*) FROM hq_audit_log'), $hq);
$t('hq_roles : lecture', fn() => Db::val('SELECT COUNT(*) FROM hq_roles'), $hq);
// Le HQ ne touche pas aux sessions du jeu
$t('sessions (jeu) : lecture', fn() => Db::val('SELECT id FROM sessions LIMIT 1'), !$hq);
$t('sessions (jeu) : ecriture', fn() => Db::exec('DELETE FROM sessions WHERE id = ?', ['zz-test-inexistant']), !$hq);
if ($hq) {
    $t('hq_audit_log : modification refusee', fn() => Db::exec('UPDATE hq_audit_log SET action = action WHERE seq = 0'), false);
    $t('hq_audit_log : suppression refusee', fn() => Db::exec('DELETE FROM hq_audit_log WHERE seq = 0'), false);
    $t('hq_audit_head : modification (necessaire a la chaine)', fn() => Db::exec('UPDATE hq_audit_head SET seq = seq WHERE id = 0'), true);
    $t('hq_audit_head : suppression refusee', fn() => Db::exec('DELETE FROM hq_audit_head WHERE id = 0'), false);
    $t('hq_staff : modification', fn() => Db::exec('UPDATE hq_staff SET status = status WHERE id = 0'), true);
    $t('hq_staff : suppression refusee', fn() => Db::exec('DELETE FROM hq_staff WHERE id = 0'), false);
    $t('hq_roles : modification refusee (grades par migration)', fn() => Db::exec('UPDATE hq_roles SET weight = weight WHERE id = 0'), false);
    $t('hq_role_permissions : insertion refusee', fn() => Db::exec('INSERT INTO hq_role_permissions (role_id, permission_id) VALUES (0, 0)'), false);
    $t('hq_sessions : ecriture et suppression', fn() => Db::exec('DELETE FROM hq_sessions WHERE id = ?', ['zz-test-inexistant']), true);
    $t('users : mot de passe des joueurs illisible', fn() => Db::val('SELECT password_hash FROM users LIMIT 1'), false);
    $t('ledger_entries : ecriture refusee', fn() => Db::exec('DELETE FROM ledger_entries WHERE id = 0'), false);
}
