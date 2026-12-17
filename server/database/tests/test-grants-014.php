<?php
declare(strict_types=1);
/**
 * Droits et contraintes de la migration 014 (journal du joueur, notifications, rapport de retour).
 * Usage (root, web-vm-01) : php test-grants-014.php game   puis   php test-grants-014.php hq
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC,
 * 2 si le test ne peut pas demarrer (profil, configuration, connexion ou chargement du code).
 *
 * Plus strict que les tests 011 et 012 : un refus n'est compte OK que si MariaDB repond "commande refusee"
 * (1142 pour une table, 1143 pour une colonne). Une table absente (1146) ou une faute de SQL (1064) est un ECHEC.
 * Les essais de contraintes CHECK (profil game) se font dans UNE transaction toujours annulee : rien n'est ecrit en base.
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-014.php game|hq\n");
    exit(2);
}
define('APP_PROFILE', $profile);
require BASE_PATH . '/app/bootstrap.php';
$env = BASE_PATH . '/config/' . APP_PROFILE . '/.env';
if (!is_file($env)) {
    fwrite(STDERR, "ARRET : configuration absente pour le profil " . APP_PROFILE . "\n");
    exit(2);
}
App\Core\Config::load($env);
if (!class_exists(App\Core\Db::class)) {
    fwrite(STDERR, "ARRET : la classe App\\Core\\Db ne se charge pas\n");
    exit(2);
}
use App\Core\Db;

try {
    Db::val('SELECT 1');
} catch (Throwable $e) {
    fwrite(STDERR, 'ARRET : connexion impossible (' . get_class($e) . ")\n");
    exit(2);
}

$hq = APP_PROFILE === 'hq';
$nOk = 0;
$nKo = 0;
$report = function (string $label, bool $pass, string $detail = '') use (&$nOk, &$nKo): void {
    $pass ? $nOk++ : $nKo++;
    printf("[%s] %-66s %s%s\n", APP_PROFILE, $label, $pass ? 'OK' : 'ECHEC', $pass || $detail === '' ? '' : '  (' . $detail . ')');
};
$code = fn(Throwable $e): int => $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : -1;
// L'hote du compte (adresse privee de la VM) est masque : la sortie peut etre collee sans rien divulguer.
$msg = fn(Throwable $e): string => substr(preg_replace(["/@'[^']*'/", '/\s+/'], ["@'*'", ' '], $e->getMessage()), 0, 140);

/** La requete doit passer. */
$allow = function (string $label, callable $fn) use ($report, $code, $msg): void {
    try {
        $fn();
        $report($label, true);
    } catch (Throwable $e) {
        $report($label, false, 'refuse : code ' . $code($e) . ' ' . $msg($e));
    }
};
/** La requete doit etre refusee PAR LES DROITS (1142 ou 1143), pas par une autre erreur. */
$deny = function (string $label, callable $fn) use ($report, $code, $msg): void {
    try {
        $fn();
        $report($label, false, 'accepte alors qu\'il doit etre refuse');
    } catch (Throwable $e) {
        $c = $code($e);
        $report($label, in_array($c, [1142, 1143], true), 'code ' . $c . ' au lieu de 1142/1143 : ' . $msg($e));
    }
};
/** Dans la transaction d'essai : la requete doit etre rejetee par une contrainte (4025) ou une valeur hors liste (1265). */
$reject = function (string $label, callable $fn) use ($report, $code, $msg): void {
    try {
        $fn();
        $report($label, false, 'accepte alors que la contrainte doit le rejeter');
    } catch (Throwable $e) {
        $c = $code($e);
        $report($label, in_array($c, [4025, 1265], true), 'code ' . $c . ' au lieu de 4025 : ' . $msg($e));
    }
};

$tables = ['game_events', 'notifications', 'notification_prefs', 'game_settings'];
if ($hq) {
    // ---- Profil du HQ : aucun droit sur les quatre tables du journal.
    foreach ($tables as $tb) {
        $deny("$tb : lecture refusee au HQ", fn() => Db::all("SELECT 1 FROM $tb LIMIT 0"));
        $deny("$tb : suppression refusee au HQ", fn() => Db::exec("DELETE FROM $tb WHERE 1 = 0"));
    }
    $deny('game_events : creation refusee au HQ', fn() => Db::exec(
        "INSERT INTO game_events (user_id, type, dedupe_key, occurred_at) SELECT 0, 'x', 'xxx', UTC_TIMESTAMP() FROM DUAL WHERE 1 = 0"));
    $deny('notifications : lecture marquee refusee au HQ', fn() => Db::exec('UPDATE notifications SET read_at = read_at WHERE id = 0'));
} else {
    // ---- Profil du jeu
    $allow('game_events : lecture', fn() => Db::all('SELECT * FROM game_events WHERE id = 0'));
    $allow('game_events : ajout', fn() => Db::exec(
        "INSERT INTO game_events (user_id, type, dedupe_key, occurred_at, v1) SELECT 0, 'x', 'xxx', UTC_TIMESTAMP(), 1 FROM DUAL WHERE 1 = 0"));
    $allow('game_events : suppression (purge)', fn() => Db::exec('DELETE FROM game_events WHERE id = 0'));
    foreach (['type', 'dedupe_key', 'occurred_at', 'v1', 'user_id'] as $c) {
        $deny("game_events : modification de $c refusee", fn() => Db::exec("UPDATE game_events SET $c = $c WHERE id = 0"));
    }
    $allow('notifications : lecture', fn() => Db::all('SELECT * FROM notifications WHERE id = 0'));
    $allow('notifications : ajout', fn() => Db::exec(
        "INSERT INTO notifications (user_id, kind, priority, dedupe_key, created_at) SELECT 0, 'x', 'info', 'xxx', UTC_TIMESTAMP() FROM DUAL WHERE 1 = 0"));
    $allow('notifications : marquer lu (read_at)', fn() => Db::exec('UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE id = 0'));
    $allow('notifications : suppression (purge)', fn() => Db::exec('DELETE FROM notifications WHERE id = 0'));
    foreach (['kind', 'priority', 'p1', 'created_at', 'user_id', 'dedupe_key'] as $c) {
        $deny("notifications : modification de $c refusee (contenu immuable)", fn() => Db::exec("UPDATE notifications SET $c = $c WHERE id = 0"));
    }
    $allow('notification_prefs : lecture', fn() => Db::all('SELECT * FROM notification_prefs WHERE user_id = 0'));
    $allow('notification_prefs : creation', fn() => Db::exec(
        'INSERT INTO notification_prefs (user_id, mute_info) SELECT 0, 0 FROM DUAL WHERE 1 = 0'));
    $allow('notification_prefs : modification de mute_info', fn() => Db::exec('UPDATE notification_prefs SET mute_info = mute_info WHERE user_id = 0'));
    $allow('notification_prefs : modification de report_ack_at', fn() => Db::exec('UPDATE notification_prefs SET report_ack_at = report_ack_at WHERE user_id = 0'));
    $deny('notification_prefs : modification du joueur refusee', fn() => Db::exec('UPDATE notification_prefs SET user_id = user_id WHERE user_id = 0'));
    $deny('notification_prefs : suppression refusee', fn() => Db::exec('DELETE FROM notification_prefs WHERE user_id = 0'));
    $allow('game_settings : lecture', fn() => Db::all('SELECT * FROM game_settings WHERE name = \'x\''));
    $allow('game_settings : ajout', fn() => Db::exec("INSERT INTO game_settings (name, value) SELECT 'x', 'y' FROM DUAL WHERE 1 = 0"));
    $deny('game_settings : modification refusee (valeur posee une fois)', fn() => Db::exec("UPDATE game_settings SET value = value WHERE name = 'x'"));
    $deny('game_settings : suppression refusee', fn() => Db::exec("DELETE FROM game_settings WHERE name = 'x'"));
    $deny('hq_staff : lecture toujours refusee au jeu', fn() => Db::all('SELECT id FROM hq_staff WHERE id = 0'));

    // ---- Contraintes : une seule transaction, toujours annulee (un joueur existant est necessaire pour la cle etrangere)
    $pdo = Db::pdo();
    $pdo->beginTransaction();
    try {
        $uid = Db::val('SELECT MIN(id) FROM users');
        if ($uid === null) {
            $report('contraintes de game_events et notifications', false, 'aucun joueur : impossible de tester');
        } else {
            $uid = (int) $uid;
            $ev = fn(string $type, string $key) => Db::exec(
                'INSERT INTO game_events (user_id, type, dedupe_key, occurred_at, v1) VALUES (?, ?, ?, UTC_TIMESTAMP(), 1)', [$uid, $type, $key]);
            $allow('game_events : fait valide accepte', fn() => $ev('extraction', 'zz-test-014:a'));
            $dup = false;
            try { $ev('extraction', 'zz-test-014:a'); } catch (Throwable $e) { $dup = $code($e) === 1062; }
            $report('game_events : meme cle refusee (doublon 1062, idempotence)', $dup);
            $reject('game_events : type mal forme rejete', fn() => $ev('Extraction!', 'zz-test-014:b'));
            $reject('game_events : cle trop courte rejetee', fn() => $ev('extraction', 'ab'));
            $reject('game_events : cle avec espace rejetee', fn() => $ev('extraction', 'zz test 014'));
            $nt = fn(string $prio, string $key, int $p1 = 0) => Db::exec(
                'INSERT INTO notifications (user_id, kind, priority, dedupe_key, p1, created_at) VALUES (?, \'fault_started\', ?, ?, ?, UTC_TIMESTAMP())',
                [$uid, $prio, $key, $p1]);
            $allow('notifications : notification valide acceptee', fn() => $nt('critical', 'zz-test-014:n'));
            $reject('notifications : priorite hors liste rejetee', fn() => $nt('urgent', 'zz-test-014:m'));
            $neg = false;
            try { $nt('info', 'zz-test-014:o', -1); } catch (Throwable $e) { $neg = in_array($code($e), [1264, 1265, 4025], true); }
            $report('notifications : parametre negatif rejete (entiers positifs)', $neg);
            $reject('notification_prefs : mute_info hors 0/1 rejete', fn() => Db::exec(
                'INSERT INTO notification_prefs (user_id, mute_info) VALUES (?, 2)', [$uid]));
        }
    } catch (Throwable $e) {
        $report('essais des contraintes', false, 'interrompus : code ' . $code($e) . ' ' . $msg($e));
    } finally {
        $pdo->rollBack();
    }
    try {
        $left = (int) Db::val("SELECT (SELECT COUNT(*) FROM game_events WHERE dedupe_key LIKE 'zz-test-014%') + (SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE 'zz-test-014%')");
        $report('transaction d\'essai annulee (aucune ligne de test restante)', $left === 0, $left . ' ligne(s)');
    } catch (Throwable $e) {
        $report('transaction d\'essai annulee (aucune ligne de test restante)', false, 'code ' . $code($e));
    }
}

echo '=== Resultat : ' . $nOk . ' OK, ' . $nKo . " ECHEC\n";
exit($nKo === 0 ? 0 : 1);
