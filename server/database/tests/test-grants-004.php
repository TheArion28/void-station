<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-004.php game   puis   php test-grants-004.php hq
define('BASE_PATH', '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', $argv[1] ?? 'game');
require BASE_PATH . '/app/bootstrap.php';
App\Core\Config::load(BASE_PATH . '/config/' . APP_PROFILE . '/.env');
use App\Core\Db;

$game = APP_PROFILE === 'game';
$t = function (string $label, callable $fn, bool $attendu): void {
    try { $fn(); $ok = true; } catch (Throwable) { $ok = false; }
    printf("[%s] %-36s %s\n", APP_PROFILE, $label, $ok === $attendu ? 'OK' : 'ECHEC');
};
$t('jobs : lecture du contenu', fn() => Db::val('SELECT payload FROM jobs LIMIT 1'), $game);
$t('jobs : lecture de l\'etat', fn() => Db::val('SELECT status FROM jobs LIMIT 1'), true);
$t('jobs : ajout', fn() => Db::insert('jobs', ['type' => 'test-grants', 'payload' => 'x']), $game);
$t('jobs : modification', fn() => Db::exec("UPDATE jobs SET attempts = attempts WHERE type = 'test-grants'"), $game);
$t('jobs : suppression', fn() => Db::exec("DELETE FROM jobs WHERE type = 'test-grants'"), $game);
$t('cron_runs : lecture', fn() => Db::val('SELECT COUNT(*) FROM cron_runs'), true);
$t('cron_runs : ajout', fn() => Db::insert('cron_runs', ['task' => 'test-grants', 'host' => 'test', 'started_at' => '2026-01-01 00:00:00']), $game);
$t('cron_runs : suppression', fn() => Db::exec("DELETE FROM cron_runs WHERE task = 'test-grants'"), $game);
$t('user_tokens : suppression', fn() => Db::exec('DELETE FROM user_tokens WHERE id = 0'), $game);
$t('users : pw_version illisible pour le HQ', fn() => Db::val('SELECT pw_version FROM users LIMIT 1'), $game);
