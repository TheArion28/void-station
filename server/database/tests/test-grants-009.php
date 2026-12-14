<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-009.php game   puis   php test-grants-009.php hq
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

// La demande d'ajustement : le HQ cree et decide ; le jeu lit et ne peut modifier QUE son propre resultat
$t('hq_adjustments : lecture', fn() => Db::val('SELECT COUNT(*) FROM hq_adjustments'), true);
$t('hq_adjustments : creation (INSERT ... SELECT vide, controle du seul droit)', fn() => Db::exec("INSERT INTO hq_adjustments (user_id, delta, reason, requested_by, expires_at) SELECT 0, 0, 'x', 0, NOW() WHERE 1 = 0"), $hq);
$t('hq_adjustments : modification du statut', fn() => Db::exec('UPDATE hq_adjustments SET status = status WHERE id = 0'), true);
$t('hq_adjustments : modification du montant', fn() => Db::exec('UPDATE hq_adjustments SET delta = delta WHERE id = 0'), $hq);
$t('hq_adjustments : modification du demandeur', fn() => Db::exec('UPDATE hq_adjustments SET requested_by = requested_by WHERE id = 0'), $hq);
$t('hq_adjustments : modification de l\'approbateur', fn() => Db::exec('UPDATE hq_adjustments SET decided_by = decided_by WHERE id = 0'), $hq);
$t('hq_adjustments : modification du resultat d\'application (ecriture du registre)', fn() => Db::exec('UPDATE hq_adjustments SET ledger_seq = ledger_seq WHERE id = 0'), true);
$t('hq_adjustments : suppression refusee', fn() => Db::exec('DELETE FROM hq_adjustments WHERE id = 0'), false);

// Le rapprochement : le jeu ecrit, le HQ lit
$t('reconciliation_runs : lecture', fn() => Db::val('SELECT COUNT(*) FROM reconciliation_runs'), true);
$t('reconciliation_runs : ecriture', fn() => Db::exec("INSERT INTO reconciliation_runs (started_at, finished_at, host, status) SELECT NOW(), NOW(), 'x', 'ok' WHERE 1 = 0"), !$hq);
$t('reconciliation_runs : purge des anciennes lignes', fn() => Db::exec('DELETE FROM reconciliation_runs WHERE id = 0'), !$hq);
$t('reconciliation_runs : modification refusee', fn() => Db::exec('UPDATE reconciliation_runs SET status = status WHERE id = 0'), false);

// Le HQ ne peut toujours pas fabriquer du metal
$t('wallets : modification', fn() => Db::exec('UPDATE wallets SET metal = metal WHERE user_id = 0'), !$hq);
$t('ledger_entries : ajout', fn() => Db::exec("INSERT INTO ledger_entries (user_id, seq, delta, balance_after, reason, idem_key, prev_hash, entry_hash, created_at) SELECT 0, 0, 1, 1, 'x', 'x', 'x', 'x', NOW() WHERE 1 = 0"), !$hq);
$t('ledger_entries : modification refusee', fn() => Db::exec('UPDATE ledger_entries SET delta = delta WHERE id = 0'), false);
$t('ledger_entries : suppression refusee', fn() => Db::exec('DELETE FROM ledger_entries WHERE id = 0'), false);
