<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-006.php game   puis   php test-grants-006.php hq
define('BASE_PATH', '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', $argv[1] ?? 'game');
require BASE_PATH . '/app/bootstrap.php';
App\Core\Config::load(BASE_PATH . '/config/' . APP_PROFILE . '/.env');
use App\Core\Db;

$game = APP_PROFILE === 'game';
$t = function (string $label, callable $fn, bool $attendu): void {
    try { $fn(); $ok = true; } catch (Throwable) { $ok = false; }
    printf("[%s] %-40s %s\n", APP_PROFILE, $label, $ok === $attendu ? 'OK' : 'ECHEC');
};
$t('stations : lecture', fn() => Db::val('SELECT COUNT(*) FROM stations'), true);
$t('stations : modification', fn() => Db::exec('UPDATE stations SET relay_state = relay_state WHERE user_id = 0'), $game);
$t('stations : suppression refusee', fn() => Db::exec('DELETE FROM stations WHERE user_id = 0'), false);
