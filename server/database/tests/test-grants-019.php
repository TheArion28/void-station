<?php
declare(strict_types=1);
/**
 * Droits et contraintes de la migration 019 (evenement de guilde : restauration du reacteur, lot 0.2-3).
 * Usage (root, web-vm-01) : php test-grants-019.php game   puis   php test-grants-019.php hq
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC, 2 si le test
 * ne peut pas demarrer. Aussi strict que 014 a 018. Les essais d'ecriture se font dans UNE transaction toujours annulee.
 * Principe verifie : l'objectif d'un evenement est fige (aucune colonne de l'objectif n'est modifiable) ; seule la cloture change ;
 * une analyse et un deblocage ne se retirent pas ; un seul evenement ouvert par guilde. Le HQ n'a aucun droit (lot 0.2-4).
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-019.php game|hq\n");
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
    Db::all('SELECT 1 FROM guild_events LIMIT 0');
} catch (Throwable $e) {
    if ($code($e) === 1146) {
        fwrite(STDERR, "ARRET : la table guild_events n'existe pas (migration 019 non appliquee)\n");
        exit(2);
    }
    if (!$hq) {
        fwrite(STDERR, 'ARRET : lecture de guild_events impossible (code ' . $code($e) . ") : droits 019 non appliques ?\n");
        exit(2);
    }
}
$tables = ['guild_events', 'guild_event_analyses', 'guild_unlocks'];
if ($hq) {
    // Depuis 0.2-4 (droits 020) le HQ lit les evenements et les deblocages, pas les analyses ; il ne modifie rien ici.
    $allow('guild_events : lecture autorisee au HQ (lot 0.2-4)', fn() => Db::all('SELECT 1 FROM guild_events LIMIT 0'));
    $allow('guild_unlocks : lecture autorisee au HQ (lot 0.2-4)', fn() => Db::all('SELECT 1 FROM guild_unlocks LIMIT 0'));
    $deny('guild_event_analyses : lecture toujours refusee au HQ', fn() => Db::all('SELECT 1 FROM guild_event_analyses LIMIT 0'));
    $deny('guild_events : modification refusee au HQ', fn() => Db::exec('UPDATE guild_events SET status = status WHERE id = 0'));
} else {
    foreach ($tables as $t) {
        $allow("$t : lecture", fn() => Db::all("SELECT * FROM $t LIMIT 0"));
        $deny("$t : suppression refusee", fn() => Db::exec("DELETE FROM $t WHERE 1 = 0"));
    }
    $allow('guild_events : ajout', fn() => Db::exec(
        "INSERT INTO guild_events (guild_id, kind, origin, expires_at, active_snapshot, effective_members, metal_target, analyses_target, formula)
         SELECT 0, 'reactor', 'auto', UTC_TIMESTAMP(), 1, 1, 1, 1, 'x' FROM DUAL WHERE 1 = 0"));
    foreach (['status', 'is_open', 'closed_at', 'installed_by'] as $c) {
        $allow("guild_events : modification de $c autorisee (cloture)", fn() => Db::exec("UPDATE guild_events SET $c = $c WHERE id = 0"));
    }
    foreach (['guild_id', 'kind', 'origin', 'opened_at', 'expires_at', 'active_snapshot', 'effective_members', 'metal_target', 'analyses_target', 'formula'] as $c) {
        $deny("guild_events : modification de $c refusee (objectif fige)", fn() => Db::exec("UPDATE guild_events SET $c = $c WHERE id = 0"));
    }
    $allow('guild_event_analyses : ajout', fn() => Db::exec('INSERT INTO guild_event_analyses (event_id, user_id) SELECT 0, 0 FROM DUAL WHERE 1 = 0'));
    $deny('guild_event_analyses : modification refusee', fn() => Db::exec('UPDATE guild_event_analyses SET user_id = user_id WHERE event_id = 0'));
    $allow('guild_unlocks : ajout', fn() => Db::exec("INSERT INTO guild_unlocks (guild_id, unlock_code, value, event_id) SELECT 0, 'storage_bonus', 0, 0 FROM DUAL WHERE 1 = 0"));
    $deny('guild_unlocks : modification refusee (un deblocage ne change pas)', fn() => Db::exec('UPDATE guild_unlocks SET value = value WHERE guild_id = 0'));
    $n = (int) Db::val("SELECT COUNT(*) FROM game_tunables WHERE name LIKE 'guild\\_reactor\\_%'");
    $report('game_tunables : les six reglages du reacteur existent', $n === 6, $n . ' ligne(s)');
    $deny('game_tunables : modification toujours refusee', fn() => Db::exec("UPDATE game_tunables SET int_value = int_value WHERE name = 'guild_reactor_base'"));

    // ---- Contraintes : une transaction toujours annulee, avec un compte et une guilde crees pour l'essai
    $pdo = Db::pdo();
    $count = fn(): string => implode('/', array_map(fn($t) => (string) Db::val("SELECT COUNT(*) FROM $t"), ['users', 'guilds', 'guild_events', 'guild_event_analyses', 'guild_unlocks', 'guild_log']));
    $before = $count();
    $pdo->beginTransaction();
    try {
        $tag = 'zz_g19_' . bin2hex(random_bytes(4));
        Db::exec("INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES (?, ?, 'x', 'active', UTC_TIMESTAMP())", [$tag, $tag . '@example.com']);
        $u = (int) $pdo->lastInsertId();
        Db::exec("INSERT INTO guilds (name, name_key, created_by) VALUES ('Essai', ?, ?)", ['zz g19 ' . bin2hex(random_bytes(3)), $u]);
        $g = (int) $pdo->lastInsertId();
        $ev = fn(string $extra = '', string $vals = '', int $eff = 1, int $metal = 300) => Db::exec(
            "INSERT INTO guild_events (guild_id, kind, origin, expires_at, active_snapshot, effective_members, metal_target, analyses_target, formula$extra)
             VALUES (?, 'reactor', 'auto', UTC_TIMESTAMP() + INTERVAL 7 DAY, 1, ?, ?, 1, 'reactor-v1'$vals)", [$g, $eff, $metal]);
        $dup = function (string $label, callable $fn) use ($report, $code, $msg): void {
            try { $fn(); $report($label, false, 'accepte alors qu\'il doit etre refuse'); }
            catch (Throwable $e) { $report($label, $code($e) === 1062, 'code ' . $code($e) . ' au lieu de 1062 : ' . $msg($e)); }
        };
        $allow('evenement : ouverture valide', fn() => $ev());
        $eid = (int) $pdo->lastInsertId();
        $dup('evenement : un second evenement ouvert pour la meme guilde refuse (1062)', fn() => $ev());
        $reject('evenement : membres retenus a 0 rejete', fn() => $ev('', '', 0));
        $reject('evenement : objectif de metal nul rejete', fn() => $ev('', '', 1, 0));
        $reject('evenement : echeance avant l\'ouverture rejetee', fn() => Db::exec(
            "INSERT INTO guild_events (guild_id, kind, origin, opened_at, expires_at, active_snapshot, effective_members, metal_target, analyses_target, formula, status, is_open, closed_at)
             VALUES (?, 'reactor', 'auto', UTC_TIMESTAMP(), UTC_TIMESTAMP() - INTERVAL 1 DAY, 1, 1, 1, 1, 'x', 'failed', NULL, UTC_TIMESTAMP())", [$g]));
        $reject('evenement : reussi sans auteur de l\'installation rejete', fn() => Db::exec(
            "UPDATE guild_events SET status = 'succeeded', is_open = NULL, closed_at = UTC_TIMESTAMP() WHERE id = ?", [$eid]));
        $reject('evenement : echoue mais encore marque ouvert rejete', fn() => Db::exec(
            "UPDATE guild_events SET status = 'failed', closed_at = UTC_TIMESTAMP() WHERE id = ?", [$eid]));
        $reject('evenement : ouvert avec une date de cloture rejete', fn() => Db::exec('UPDATE guild_events SET closed_at = UTC_TIMESTAMP() WHERE id = ?', [$eid]));
        $allow('analyse : ajout', fn() => Db::exec('INSERT INTO guild_event_analyses (event_id, user_id) VALUES (?, ?)', [$eid, $u]));
        $dup('analyse : deux analyses du meme membre refusees (1062)', fn() => Db::exec('INSERT INTO guild_event_analyses (event_id, user_id) VALUES (?, ?)', [$eid, $u]));
        $allow('evenement : reussite coherente acceptee', fn() => Db::exec(
            "UPDATE guild_events SET status = 'succeeded', is_open = NULL, closed_at = UTC_TIMESTAMP(), installed_by = ? WHERE id = ?", [$u, $eid]));
        $allow('evenement : apres la cloture, un nouvel evenement peut s\'ouvrir', fn() => $ev());
        $allow('deblocage : embleme', fn() => Db::exec("INSERT INTO guild_unlocks (guild_id, unlock_code, value, event_id) VALUES (?, 'emblem_reactor', 0, ?)", [$g, $eid]));
        $dup('deblocage : le meme deblocage deux fois refuse (1062)', fn() => Db::exec("INSERT INTO guild_unlocks (guild_id, unlock_code, value, event_id) VALUES (?, 'emblem_reactor', 0, ?)", [$g, $eid]));
        $reject('deblocage : code hors liste rejete', fn() => Db::exec("INSERT INTO guild_unlocks (guild_id, unlock_code, value, event_id) VALUES (?, 'free_metal', 0, ?)", [$g, $eid]));
        $allow('historique : nouvelles actions acceptees (event_opened)', fn() => Db::exec("INSERT INTO guild_log (guild_id, action, detail) VALUES (?, 'event_opened', 'reactor:300')", [$g]));
    } catch (Throwable $ex) {
        $report('essais des contraintes', false, 'interrompus : code ' . $code($ex) . ' ' . $msg($ex));
    } finally {
        $pdo->rollBack();
    }
    $after = $count();
    $report('transaction d\'essai annulee (aucune ligne de test restante)', $after === $before, $before . ' avant, ' . $after . ' apres');
}

echo '=== Resultat : ' . $nOk . ' OK, ' . $nKo . " ECHEC\n";
exit($nKo === 0 ? 0 : 1);
