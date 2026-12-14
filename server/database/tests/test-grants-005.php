<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-005.php game   puis   php test-grants-005.php hq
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
$t('ledger_entries : lecture', fn() => Db::val('SELECT COUNT(*) FROM ledger_entries'), true);
$t('ledger_entries : modification refusee', fn() => Db::exec('UPDATE ledger_entries SET delta = delta WHERE id = 0'), false);
$t('ledger_entries : suppression refusee', fn() => Db::exec('DELETE FROM ledger_entries WHERE id = 0'), false);
$t('wallets : lecture', fn() => Db::val('SELECT COUNT(*) FROM wallets'), true);
$t('wallets : modification', fn() => Db::exec('UPDATE wallets SET metal = metal WHERE user_id = 0'), $game);
$t('wallets : suppression refusee', fn() => Db::exec('DELETE FROM wallets WHERE user_id = 0'), false);
$t('users : suppression refusee (le registre reste lie)', fn() => Db::exec('DELETE FROM users WHERE id = 0'), false);
