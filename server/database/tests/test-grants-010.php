<?php
declare(strict_types=1);
// Usage (root, web-vm-01) : php test-grants-010.php game   puis   php test-grants-010.php hq
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', $argv[1] ?? 'game');
require BASE_PATH . '/app/bootstrap.php';
App\Core\Config::load(BASE_PATH . '/config/' . APP_PROFILE . '/.env');
use App\Core\Db;

$hq = APP_PROFILE === 'hq';
$t = function (string $label, callable $fn, bool $attendu): void {
    try { $fn(); $ok = true; } catch (Throwable) { $ok = false; }
    printf("[%s] %-66s %s\n", APP_PROFILE, $label, $ok === $attendu ? 'OK' : 'ECHEC');
};

// Lecture : les deux profils lisent les pannes
$t('station_faults : lecture', fn() => Db::val('SELECT COUNT(*) FROM station_faults'), true);

// Creation : le HQ cree une demande (colonnes autorisees seulement) ; le jeu ne cree rien
$t('station_faults : creation d\'une demande (colonnes de la demande)', fn() => Db::exec("INSERT INTO station_faults (user_id, duration_min, reason, requested_by, expires_at) SELECT 0, 10, 'x', 0, NOW() WHERE 1 = 0"), $hq);
$t('station_faults : creation en renseignant le debut de la panne (colonne du jeu)', fn() => Db::exec("INSERT INTO station_faults (user_id, duration_min, reason, requested_by, expires_at, fault_from) SELECT 0, 10, 'x', 0, NOW(), NOW() WHERE 1 = 0"), false);
$t('station_faults : creation en renseignant la batterie de depart (colonne du jeu)', fn() => Db::exec("INSERT INTO station_faults (user_id, duration_min, reason, requested_by, expires_at, start_battery) SELECT 0, 10, 'x', 0, NOW(), 1800 WHERE 1 = 0"), false);

// Modification : le HQ decide ; le jeu ecrit son resultat
$t('station_faults : modification du statut', fn() => Db::exec('UPDATE station_faults SET status = status WHERE id = 0'), true);
$t('station_faults : modification de l\'approbateur', fn() => Db::exec('UPDATE station_faults SET decided_by = decided_by WHERE id = 0'), $hq);
$t('station_faults : modification de la date de decision', fn() => Db::exec('UPDATE station_faults SET decided_at = decided_at WHERE id = 0'), $hq);
$t('station_faults : modification du debut de la panne', fn() => Db::exec('UPDATE station_faults SET fault_from = fault_from WHERE id = 0'), !$hq);
$t('station_faults : modification de la fin de la panne', fn() => Db::exec('UPDATE station_faults SET fault_until = fault_until WHERE id = 0'), !$hq);
$t('station_faults : modification de la batterie de depart', fn() => Db::exec('UPDATE station_faults SET start_battery = start_battery WHERE id = 0'), !$hq);
$t('station_faults : modification du code de resultat', fn() => Db::exec('UPDATE station_faults SET result_code = result_code WHERE id = 0'), !$hq);
$t('station_faults : modification de la duree refusee', fn() => Db::exec('UPDATE station_faults SET duration_min = duration_min WHERE id = 0'), false);
$t('station_faults : modification du demandeur refusee', fn() => Db::exec('UPDATE station_faults SET requested_by = requested_by WHERE id = 0'), false);
$t('station_faults : modification du joueur refusee', fn() => Db::exec('UPDATE station_faults SET user_id = user_id WHERE id = 0'), false);
$t('station_faults : modification du motif refusee', fn() => Db::exec('UPDATE station_faults SET reason = reason WHERE id = 0'), false);
$t('station_faults : suppression refusee', fn() => Db::exec('DELETE FROM station_faults WHERE id = 0'), false);

// La batterie de la station : le jeu la regle, le HQ la lit seulement
$t('stations : lecture de la batterie', fn() => Db::val('SELECT battery FROM stations LIMIT 1'), true);
$t('stations : modification de la batterie', fn() => Db::exec('UPDATE stations SET battery = battery WHERE user_id = 0'), !$hq);
$t('stations : suppression refusee', fn() => Db::exec('DELETE FROM stations WHERE user_id = 0'), false);

// Rien n'a change sur le registre
$t('wallets : modification', fn() => Db::exec('UPDATE wallets SET metal = metal WHERE user_id = 0'), !$hq);
$t('ledger_entries : modification refusee', fn() => Db::exec('UPDATE ledger_entries SET delta = delta WHERE id = 0'), false);
