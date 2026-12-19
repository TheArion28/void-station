<?php
declare(strict_types=1);
/**
 * Droits et contraintes de la migration 015 (evenement d'instabilite : table station_events).
 * Usage (root, web-vm-01) : php test-grants-015.php game   puis   php test-grants-015.php hq
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC,
 * 2 si le test ne peut pas demarrer (profil, configuration, connexion, chargement du code, table absente).
 *
 * Aussi strict que le test 014 : un refus n'est compte OK que si MariaDB repond "commande refusee" (1142 pour une table,
 * 1143 pour une colonne). Une table absente (1146) ou une faute de SQL (1064) est un ECHEC.
 * Les essais de contraintes (profil game) se font dans UNE transaction toujours annulee : rien n'est ecrit en base.
 * Principe verifie ici : la CIBLE cachee, le joueur, l'origine, le type et les dates ne sont modifiables par personne apres
 * l'ouverture ; seuls les champs de calibration et de fermeture le sont, et la base refuse tout etat incoherent.
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-015.php game|hq\n");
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

try {
    Db::all('SELECT 1 FROM station_events LIMIT 0');
} catch (Throwable $e) {
    if ($code($e) === 1146) {
        fwrite(STDERR, "ARRET : la table station_events n'existe pas (migration 015 non appliquee)\n");
        exit(2);
    }
    // 1142 : attendu pour le HQ, traite plus bas
}

if ($hq) {
    // ---- Profil du HQ : aucun droit sur la table. Le HQ ne peut ni declencher, ni resoudre, ni lire un evenement.
    $deny('station_events : lecture refusee au HQ', fn() => Db::all('SELECT 1 FROM station_events LIMIT 0'));
    $deny('station_events : lecture de la cible refusee au HQ', fn() => Db::all('SELECT target FROM station_events WHERE id = 0'));
    $deny('station_events : creation refusee au HQ', fn() => Db::exec(
        "INSERT INTO station_events (user_id, origin, opened_at, expires_at, target)
         SELECT 0, 'manual', UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY, 1 FROM DUAL WHERE 1 = 0"));
    $deny('station_events : modification refusee au HQ (resolution)', fn() => Db::exec("UPDATE station_events SET status = 'failed' WHERE id = 0"));
    $deny('station_events : modification de la cible refusee au HQ', fn() => Db::exec('UPDATE station_events SET target = 1 WHERE id = 0'));
    $deny('station_events : suppression refusee au HQ', fn() => Db::exec('DELETE FROM station_events WHERE id = 0'));
} else {
    // ---- Profil du jeu : droits
    $allow('station_events : lecture', fn() => Db::all('SELECT * FROM station_events WHERE id = 0'));
    $allow('station_events : ouverture (ajout)', fn() => Db::exec(
        "INSERT INTO station_events (user_id, origin, opened_at, expires_at, target)
         SELECT 0, 'manual', UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY, 1 FROM DUAL WHERE 1 = 0"));
    foreach (['status', 'is_open', 'closed_at', 'outcome', 'attempts', 'try1', 'try2', 'try3', 'effect', 'effect_applied_at'] as $c) {
        $allow("station_events : modification de $c autorisee", fn() => Db::exec("UPDATE station_events SET $c = $c WHERE id = 0"));
    }
    // La cible et l'identite de l'evenement ne changent JAMAIS apres l'ouverture
    foreach (['id', 'user_id', 'kind', 'origin', 'opened_at', 'expires_at', 'target'] as $c) {
        $deny("station_events : modification de $c refusee (immuable)", fn() => Db::exec("UPDATE station_events SET $c = $c WHERE id = 0"));
    }
    $deny('station_events : suppression refusee (l\'historique reste)', fn() => Db::exec('DELETE FROM station_events WHERE id = 0'));
    $deny('station_events : vidage refuse (TRUNCATE)', fn() => Db::exec('TRUNCATE TABLE station_events'));
    $deny('hq_staff : lecture toujours refusee au jeu', fn() => Db::all('SELECT id FROM hq_staff WHERE id = 0'));

    // ---- Contraintes : une seule transaction, toujours annulee
    $pdo = Db::pdo();
    $before = (int) Db::val('SELECT COUNT(*) FROM station_events');
    $pdo->beginTransaction();
    try {
        // Un joueur SANS evenement ouvert (la cle unique « un seul ouvert » ne doit pas fausser les essais)
        $uid = Db::val('SELECT u.id FROM users u WHERE NOT EXISTS (SELECT 1 FROM station_events e WHERE e.user_id = u.id AND e.is_open = 1) ORDER BY u.id LIMIT 1');
        if ($uid === null) {
            $report('contraintes de station_events', false, 'aucun joueur sans evenement ouvert : impossible de tester');
        } else {
            $uid = (int) $uid;
            // Le joueur choisi peut deja avoir un historique reel (evenements fermes) : on ne compte que ceux de l'essai
            $closedBefore = (int) Db::val('SELECT COUNT(*) FROM station_events WHERE user_id = ? AND is_open IS NULL', [$uid]);
            $open = fn(int $target = 4, string $origin = 'manual', string $until = '+ INTERVAL 1 DAY', string $kind = 'instability') => Db::exec(
                "INSERT INTO station_events (user_id, kind, origin, opened_at, expires_at, target)
                 VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() $until, ?)", [$uid, $kind, $origin, $target]);
            // Rejets a l'ouverture (avant d'inserer l'evenement valide)
            $reject('ouverture : cible 0 rejetee', fn() => $open(0));
            $reject('ouverture : cible 8 rejetee', fn() => $open(8));
            $reject('ouverture : echeance anterieure a l\'ouverture rejetee', fn() => $open(4, 'manual', '- INTERVAL 1 DAY'));
            $reject('ouverture : origine hors liste rejetee', fn() => $open(4, 'hq'));
            $reject('ouverture : type mal forme rejete', fn() => $open(4, 'manual', '+ INTERVAL 1 DAY', 'Instab!'));
            $reject('ouverture : etat « fermee » sans fermeture rejete', fn() => Db::exec(
                "INSERT INTO station_events (user_id, origin, status, is_open, opened_at, expires_at, target)
                 VALUES (?, 'manual', 'failed', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY, 4)", [$uid]));
            $reject('ouverture : « ouverte » sans marqueur is_open rejetee', fn() => Db::exec(
                "INSERT INTO station_events (user_id, origin, is_open, opened_at, expires_at, target)
                 VALUES (?, 'manual', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY, 4)", [$uid]));
            $reject('ouverture : essais deja comptes rejetes', fn() => Db::exec(
                "INSERT INTO station_events (user_id, origin, attempts, opened_at, expires_at, target)
                 VALUES (?, 'manual', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY, 4)", [$uid]));

            // L'evenement valide : cible 4
            $allow('ouverture : evenement valide accepte', fn() => $open(4));
            $id = (int) $pdo->lastInsertId();
            $dup = false;
            try {
                $open(5);
            } catch (Throwable $e) {
                $dup = $code($e) === 1062;
            }
            $report('un second evenement OUVERT pour le meme joueur refuse (1062)', $dup);

            // $id par REFERENCE : une fonction flechee le figerait a sa creation (le 2e evenement serait ignore)
            $upd = function (string $set, array $p = []) use (&$id): int {
                return Db::exec("UPDATE station_events SET $set WHERE id = ?", [...$p, $id]);
            };
            // Rejets en cours d'evenement
            $reject('essais : 4 essais rejetes', fn() => $upd('attempts = 4'));
            $reject('essais : valeur essayee 8 rejetee', fn() => $upd('attempts = 1, try1 = 8'));
            $reject('essais : valeur essayee 0 rejetee', fn() => $upd('attempts = 1, try1 = 0'));
            $reject('essais : compteur sans valeur rejete', fn() => $upd('attempts = 2, try1 = 3'));
            $reject('essais : valeur sans compteur rejetee', fn() => $upd('try1 = 3'));
            $reject('essais : 2e valeur sans la 1re rejetee', fn() => $upd('attempts = 1, try2 = 3'));
            $reject('effet applique sans effet rejete', fn() => $upd('effect_applied_at = UTC_TIMESTAMP()'));
            $reject('fermeture « reussie » avec une valeur differente de la cible rejetee', fn() => $upd(
                "attempts = 1, try1 = IF(target = 7, 6, target + 1), status = 'succeeded', is_open = NULL, closed_at = UTC_TIMESTAMP(),
                 outcome = 'success', effect = 'success'"));
            $reject('fermeture « reussie » avec un echec en effet rejetee', fn() => $upd(
                "attempts = 1, try1 = target, status = 'succeeded', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = 'success', effect = 'failure'"));
            $reject('fermeture « ratee » par essais avec 2 essais seulement rejetee', fn() => $upd(
                "attempts = 2, try1 = 1, try2 = 1, status = 'failed', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = 'attempts', effect = 'failure'"));
            $reject('fermeture sans date rejetee', fn() => $upd("status = 'failed', is_open = NULL, outcome = 'timeout', effect = 'failure'"));
            $reject('fermeture en laissant is_open = 1 rejetee', fn() => $upd(
                "status = 'failed', closed_at = UTC_TIMESTAMP(), outcome = 'timeout', effect = 'failure'"));
            $reject('echec en effet « reussite » rejete', fn() => $upd(
                "status = 'failed', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = 'timeout', effect = 'success'"));
            $reject('fermeture « reussie » par delai (outcome timeout) rejetee', fn() => $upd(
                "attempts = 1, try1 = target, status = 'succeeded', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = 'timeout', effect = 'success'"));
            // Le piege des CHECK : un resultat NULL (inconnu) serait ACCEPTE. Les colonnes NULLables ne doivent pas l'ouvrir.
            $reject('fermeture « reussie » sans motif de fermeture (outcome NULL) rejetee', fn() => $upd(
                "attempts = 1, try1 = target, status = 'succeeded', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = NULL, effect = 'success'"));
            $reject('fermeture « ratee » sans motif de fermeture (outcome NULL) rejetee', fn() => $upd(
                "status = 'failed', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = NULL, effect = 'failure'"));
            $reject('fermeture « ratee » sans effet (effect NULL) rejetee', fn() => $upd(
                "status = 'failed', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = 'timeout', effect = NULL"));
            // Parcours valides
            $allow('essai 1 enregistre (compteur et valeur)', fn() => $upd('attempts = 1, try1 = 2'));
            $allow('essai 2 enregistre', fn() => $upd('attempts = 2, try2 = 6'));
            $allow('fermeture « reussie » au 3e essai sur la cible acceptee', fn() => $upd(
                "attempts = 3, try3 = target, status = 'succeeded', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = 'success', effect = 'success'"));
            $allow('effet applique une fois sur un evenement ferme', fn() => $upd('effect_applied_at = UTC_TIMESTAMP()'));
            $left = (int) Db::val('SELECT COUNT(*) FROM station_events WHERE user_id = ? AND is_open = 1', [$uid]);
            $report('apres fermeture le joueur n\'a plus d\'evenement ouvert', $left === 0, $left . ' ouvert(s)');
            // Un evenement ferme ne bloque pas l'ouverture suivante (is_open = NULL n'entre pas dans la cle unique)
            $allow('un nouvel evenement s\'ouvre apres la fermeture du precedent', fn() => $open(6));
            $id = (int) $pdo->lastInsertId();
            $allow('echec par delai (timeout) accepte avec un effet « echec »', fn() => $upd(
                "status = 'failed', is_open = NULL, closed_at = UTC_TIMESTAMP(), outcome = 'timeout', effect = 'failure'"));
            $closed = (int) Db::val('SELECT COUNT(*) FROM station_events WHERE user_id = ? AND is_open IS NULL', [$uid]);
            $report('l\'historique garde les deux evenements fermes de l\'essai', $closed - $closedBefore === 2,
                ($closed - $closedBefore) . ' ferme(s) par l\'essai au lieu de 2 (' . $closedBefore . ' deja present(s))');
        }
    } catch (Throwable $e) {
        $report('essais des contraintes', false, 'interrompus : code ' . $code($e) . ' ' . $msg($e));
    } finally {
        $pdo->rollBack();
    }
    try {
        $after = (int) Db::val('SELECT COUNT(*) FROM station_events');
        $report('transaction d\'essai annulee (aucune ligne de test restante)', $after === $before, ($after - $before) . ' ligne(s) en plus');
    } catch (Throwable $e) {
        $report('transaction d\'essai annulee (aucune ligne de test restante)', false, 'code ' . $code($e));
    }
}

echo '=== Resultat : ' . $nOk . ' OK, ' . $nKo . " ECHEC\n";
exit($nKo === 0 ? 0 : 1);
