<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-003.php game   puis   php test-grants-003.php hq
define('BASE_PATH', '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', $argv[1] ?? 'game');
require BASE_PATH . '/app/bootstrap.php';
App\Core\Config::load(BASE_PATH . '/config/' . APP_PROFILE . '/.env');
use App\Core\Db;

$game = APP_PROFILE === 'game';
$t = function (string $label, callable $fn, bool $attendu): void {
    try { $fn(); $ok = true; } catch (Throwable) { $ok = false; }
    printf("[%s] %-34s %s\n", APP_PROFILE, $label, $ok === $attendu ? 'OK' : 'ECHEC');
};
$t('users : lecture du pseudo', fn() => Db::val('SELECT username FROM users LIMIT 1'), true);
$t('users : lecture du hash', fn() => Db::val('SELECT password_hash FROM users LIMIT 1'), $game);
$t('users : modification', fn() => Db::exec('UPDATE users SET status = status WHERE id = 0'), $game);
$t('users : suppression', fn() => Db::exec('DELETE FROM users WHERE id = 0'), false);
$t('user_tokens : lecture', fn() => Db::val('SELECT COUNT(*) FROM user_tokens'), $game);
$t('login_history : ajout', fn() => Db::insert('login_history', ['profile' => 'game', 'identifier' => 'test-grants', 'ip' => "\0\0\0\0", 'success' => 0]), $game);
$t('login_history : lecture', fn() => Db::val('SELECT COUNT(*) FROM login_history'), !$game);
$t('login_history : modification', fn() => Db::exec("UPDATE login_history SET reason = 'x' WHERE id = 0"), false);
$t('login_history : suppression', fn() => Db::exec('DELETE FROM login_history WHERE id = 0'), false);
