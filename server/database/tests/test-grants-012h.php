<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-012h.php game   puis   php test-grants-012h.php hq
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', $argv[1] ?? 'game');
require BASE_PATH . '/app/bootstrap.php';
App\Core\Config::load(BASE_PATH . '/config/' . APP_PROFILE . '/.env');
use App\Core\Db;

$hq = APP_PROFILE === 'hq';
$t = function (string $label, callable $fn, bool $attendu): void {
    try { $fn(); $ok = true; } catch (Throwable) { $ok = false; }
    printf("[%s] %-62s %s\n", APP_PROFILE, $label, $ok === $attendu ? 'OK' : 'ECHEC');
};
$t('hq_resets : lecture', fn() => Db::val('SELECT COUNT(*) FROM hq_resets'), $hq);
$t('hq_resets : creation', fn() => Db::exec('INSERT INTO hq_resets (target_id, target_role_id, requested_by, reason, expires_at) SELECT 0, 0, 0, \'x\', NOW() FROM DUAL WHERE 1 = 0'), $hq);
$t('hq_resets : mise a jour', fn() => Db::exec('UPDATE hq_resets SET used_at = used_at WHERE id = 0'), $hq);
$t('hq_resets : suppression refusee', fn() => Db::exec('DELETE FROM hq_resets WHERE id = 0'), false);
$t('hq_mfa_totp : suppression toujours refusee', fn() => Db::exec('DELETE FROM hq_mfa_totp WHERE staff_id = 0'), false);
$t('hq_mfa_backup_codes : suppression toujours refusee', fn() => Db::exec('DELETE FROM hq_mfa_backup_codes WHERE id = 0'), false);
