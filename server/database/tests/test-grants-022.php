<?php
declare(strict_types=1);
/**
 * Droits de la migration 022 (niveaux du stock, lot 0.2-7).
 * Usage (root, web-vm-01) : php test-grants-022.php hq   puis   php test-grants-022.php game
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC, 2 si le test
 * ne peut pas demarrer. Aussi strict que 014 a 019 (1142/1143 pour un refus de droit, 1644 pour le declencheur, 4025 pour un CHECK).
 * Principe verifie : le HQ LIT le niveau du stock et les travaux (fiche du joueur) et n'ecrit rien dans stations. Le jeu ecrit
 * les colonnes storage_* ; le declencheur stations_guard_storage l'empeche de baisser le niveau ou de le monter sans travaux ;
 * la contrainte ck_stations_storage refuse un niveau hors 1-4 et des travaux incoherents.
 * Les essais d'ecriture du jeu se font dans UNE transaction toujours annulee.
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-022.php game|hq\n");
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
/** Dans la transaction d'essai : rejet par une contrainte CHECK (4025) ou une valeur hors liste / hors plage (1265, 1264). */
$reject = function (string $label, callable $fn) use ($report, $code, $msg): void {
    try {
        $fn();
        $report($label, false, 'accepte alors que la contrainte doit le rejeter');
    } catch (Throwable $e) {
        $c = $code($e);
        $report($label, in_array($c, [4025, 1265, 1264], true), 'code ' . $c . ' au lieu de 4025 : ' . $msg($e));
    }
};

/** Refus attendu avec UN code precis (1644 : declencheur ; 1451 : cle etrangere). */
$refuse = function (string $label, int $want, callable $fn) use ($report, $code, $msg): void {
    try {
        $fn();
        $report($label, false, 'accepte alors qu\'il doit etre refuse');
    } catch (Throwable $e) {
        $c = $code($e);
        $report($label, $c === $want, 'code ' . $c . ' au lieu de ' . $want . ' : ' . $msg($e));
    }
};


try {
    Db::all('SELECT storage_level, storage_target, storage_ready_at FROM stations LIMIT 0');
} catch (Throwable $e) {
    fwrite(STDERR, 'ARRET : colonnes stations.storage_* illisibles (code ' . $code($e) . ") : migration 022 non appliquee ?\n");
    exit(2);
}
$trig = function (string $label, callable $fn) use ($report, $code, $msg): void {
    try { $fn(); $report($label, false, 'accepte alors qu\'il doit etre refuse'); }
    catch (Throwable $e) { $report($label, $code($e) === 1644, 'code ' . $code($e) . ' au lieu de 1644 : ' . $msg($e)); }
};
$n = (int) Db::val("SELECT COUNT(*) FROM stations WHERE storage_level < 1 OR storage_level > 4");
$report('donnees : aucun niveau hors 1-4', $n === 0, $n . ' ligne(s)');

if ($hq) {
    $allow('stations : lecture des colonnes du stock (fiche du joueur)', fn() => Db::all('SELECT storage_level, storage_target, storage_ready_at FROM stations LIMIT 0'));
    foreach (['storage_level', 'storage_target', 'storage_ready_at'] as $c) {
        $deny("stations : modification de $c refusee au HQ", fn() => Db::exec("UPDATE stations SET $c = $c WHERE user_id = 0"));
    }
    $deny('stations : suppression refusee au HQ', fn() => Db::exec('DELETE FROM stations WHERE user_id = 0'));
} else {
    foreach (['storage_level', 'storage_target', 'storage_ready_at'] as $c) {
        $allow("stations : modification de $c autorisee au jeu", fn() => Db::exec("UPDATE stations SET $c = $c WHERE user_id = 0"));
    }
    $deny('stations : suppression refusee au jeu', fn() => Db::exec('DELETE FROM stations WHERE user_id = 0'));
    $pdo = Db::pdo();
    $before = (string) Db::val('SELECT COUNT(*) FROM stations') . '/' . (string) Db::val('SELECT COUNT(*) FROM users');
    $pdo->beginTransaction();
    try {
        $tag = 'zz_g22_' . bin2hex(random_bytes(4));
        Db::exec("INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES (?, ?, 'x', 'active', UTC_TIMESTAMP())", [$tag, $tag . '@example.com']);
        $u = (int) $pdo->lastInsertId();
        Db::exec('INSERT INTO stations (user_id) VALUES (?)', [$u]);
        $lvl = (int) Db::val('SELECT storage_level FROM stations WHERE user_id = ?', [$u]);
        $report('nouvelle station : niveau 1 par defaut', $lvl === 1, 'niveau ' . $lvl);
        $trig('declencheur : monter sans travaux refuse (1644)', fn() => Db::exec('UPDATE stations SET storage_level = 2 WHERE user_id = ?', [$u]));
        $reject('contrainte : travaux vers un niveau non suivant rejetes (cible 3 depuis 1)', fn() => Db::exec(
            'UPDATE stations SET storage_target = 3, storage_ready_at = UTC_TIMESTAMP() WHERE user_id = ?', [$u]));
        $reject('contrainte : cible sans date de fin rejetee', fn() => Db::exec('UPDATE stations SET storage_target = 2 WHERE user_id = ?', [$u]));
        $reject('contrainte : date de fin sans cible rejetee', fn() => Db::exec('UPDATE stations SET storage_ready_at = UTC_TIMESTAMP() WHERE user_id = ?', [$u]));
        $allow('travaux commences (cible 2, fin)', fn() => Db::exec('UPDATE stations SET storage_target = 2, storage_ready_at = UTC_TIMESTAMP() WHERE user_id = ?', [$u]));
        $trig('declencheur : sauter un niveau refuse (1 -> 3, 1644)', fn() => Db::exec(
            'UPDATE stations SET storage_level = 3, storage_target = NULL, storage_ready_at = NULL WHERE user_id = ?', [$u]));
        $trig('declencheur : monter en gardant les travaux refuse (1644)', fn() => Db::exec(
            'UPDATE stations SET storage_level = 2 WHERE user_id = ?', [$u]));
        $allow('fin des travaux : niveau 2, travaux effaces', fn() => Db::exec(
            'UPDATE stations SET storage_level = 2, storage_target = NULL, storage_ready_at = NULL WHERE user_id = ?', [$u]));
        $trig('declencheur : baisser le niveau refuse (2 -> 1, 1644)', fn() => Db::exec('UPDATE stations SET storage_level = 1 WHERE user_id = ?', [$u]));
        Db::exec('UPDATE stations SET storage_target = 3, storage_ready_at = UTC_TIMESTAMP() WHERE user_id = ?', [$u]);
        Db::exec('UPDATE stations SET storage_level = 3, storage_target = NULL, storage_ready_at = NULL WHERE user_id = ?', [$u]);
        Db::exec('UPDATE stations SET storage_target = 4, storage_ready_at = UTC_TIMESTAMP() WHERE user_id = ?', [$u]);
        Db::exec('UPDATE stations SET storage_level = 4, storage_target = NULL, storage_ready_at = NULL WHERE user_id = ?', [$u]);
        $lvl = (int) Db::val('SELECT storage_level FROM stations WHERE user_id = ?', [$u]);
        $report('trois agrandissements successifs : niveau 4', $lvl === 4, 'niveau ' . $lvl);
        $reject('contrainte : aucun travaux au-dela du niveau 4', fn() => Db::exec(
            'UPDATE stations SET storage_target = 5, storage_ready_at = UTC_TIMESTAMP() WHERE user_id = ?', [$u]));
        $allow('autres colonnes toujours modifiables (batterie)', fn() => Db::exec('UPDATE stations SET battery = battery WHERE user_id = ?', [$u]));
    } catch (Throwable $ex) {
        $report('essais du declencheur', false, 'interrompus : code ' . $code($ex) . ' ' . $msg($ex));
    } finally {
        $pdo->rollBack();
    }
    $after = (string) Db::val('SELECT COUNT(*) FROM stations') . '/' . (string) Db::val('SELECT COUNT(*) FROM users');
    $report('transaction d\'essai annulee', $after === $before, $before . ' avant, ' . $after . ' apres');
}

echo '=== Resultat : ' . $nOk . ' OK, ' . $nKo . " ECHEC\n";
exit($nKo === 0 ? 0 : 1);
