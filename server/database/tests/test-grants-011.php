<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-011.php game   puis   php test-grants-011.php hq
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
$t('station_pauses : lecture', fn() => Db::val('SELECT COUNT(*) FROM station_pauses'), !$hq);
$t('station_pauses : creation d\'une periode', fn() => Db::exec("INSERT INTO station_pauses (user_id, paused_from) SELECT 0, NOW() WHERE 1 = 0"), !$hq);
$t('station_pauses : fermeture (date de fin)', fn() => Db::exec('UPDATE station_pauses SET paused_until = paused_until WHERE id = 0'), !$hq);
$t('station_pauses : modification du debut refusee', fn() => Db::exec('UPDATE station_pauses SET paused_from = paused_from WHERE id = 0'), false);
$t('station_pauses : modification du joueur refusee', fn() => Db::exec('UPDATE station_pauses SET user_id = user_id WHERE id = 0'), false);
$t('station_pauses : suppression (purge du cron, droits 012)', fn() => Db::exec('DELETE FROM station_pauses WHERE id = 0'), !$hq);
