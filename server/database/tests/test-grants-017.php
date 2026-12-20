<?php
declare(strict_types=1);
/**
 * Droits et contraintes de la migration 017 (guildes, lot 0.2-1).
 * Usage (root, web-vm-01) : php test-grants-017.php game   puis   php test-grants-017.php hq
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC,
 * 2 si le test ne peut pas demarrer (profil, configuration, connexion, chargement du code, table absente).
 *
 * Aussi strict que 014 a 016 : un refus de droit n'est compte OK que si MariaDB repond 1142 (table) ou 1143 (colonne) ; une
 * contrainte CHECK que si elle repond 4025 (ou 1265/1264 hors liste) ; un doublon que s'il repond 1062. Une table absente (1146)
 * ou une faute de SQL (1064) est un ECHEC. Les essais d'ecriture (profil game) se font dans UNE transaction toujours annulee,
 * avec des comptes crees dans cette transaction : rien n'est ecrit en base, aucun vrai joueur n'est touche.
 * Principe verifie : le jeu ecrit les guildes mais ne renomme jamais une guilde, ne change ni son createur ni le cout paye, ne
 * supprime ni guilde, ni demande, ni historique ; il ne modifie pas les reglages. Le HQ n'a encore aucun droit (lot 0.2-4).
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-017.php game|hq\n");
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


$tables = ['game_tunables', 'guilds', 'guild_members', 'guild_requests', 'guild_log'];
try {
    Db::all('SELECT 1 FROM guilds LIMIT 0');
} catch (Throwable $e) {
    if ($code($e) === 1146) {
        fwrite(STDERR, "ARRET : la table guilds n'existe pas (migration 017 non appliquee)\n");
        exit(2);
    }
    if (!$hq) {
        fwrite(STDERR, 'ARRET : lecture de guilds impossible (code ' . $code($e) . ") : droits 017 non appliques ?\n");
        exit(2);
    }
}

if ($hq) {
    // Depuis 0.2-4 (droits 020) le HQ lit les guildes et les reglages ; le detail de ses droits est teste par test-grants-020.
    foreach (['game_tunables', 'guilds', 'guild_members', 'guild_log'] as $t) {
        $allow("$t : lecture autorisee au HQ (moderation, lot 0.2-4)", fn() => Db::all("SELECT 1 FROM $t LIMIT 0"));
    }
    $deny('guild_requests : lecture toujours refusee au HQ', fn() => Db::all('SELECT 1 FROM guild_requests LIMIT 0'));
    $deny('guilds : le HQ ne change jamais le createur', fn() => Db::exec('UPDATE guilds SET created_by = created_by WHERE id = 0'));
    $deny('game_tunables : le HQ ne change jamais les bornes', fn() => Db::exec('UPDATE game_tunables SET min_value = min_value WHERE name = \'x\''));
    $deny('guild_members : le HQ ne touche pas aux membres', fn() => Db::exec('DELETE FROM guild_members WHERE user_id = 0'));
} else {
    foreach ($tables as $t) {
        $allow("$t : lecture", fn() => Db::all("SELECT * FROM $t LIMIT 0"));
    }
    // Reglages : lecture seule
    $deny('game_tunables : ajout refuse', fn() => Db::exec("INSERT INTO game_tunables (name, int_value, min_value, max_value) SELECT 'zz', 1, 0, 2 FROM DUAL WHERE 1 = 0"));
    $deny('game_tunables : modification refusee', fn() => Db::exec("UPDATE game_tunables SET int_value = int_value WHERE name = 'x'"));
    $deny('game_tunables : suppression refusee', fn() => Db::exec("DELETE FROM game_tunables WHERE name = 'x'"));
    $reglages = Db::all("SELECT name, int_value FROM game_tunables WHERE name IN ('guild_create_cost', 'guild_max_members') ORDER BY name");
    $report('game_tunables : les deux reglages des guildes existent', count($reglages) === 2, count($reglages) . ' ligne(s)');
    // guilds
    $allow('guilds : ajout', fn() => Db::exec("INSERT INTO guilds (name, name_key, join_mode, created_by, create_cost) SELECT 'x', 'x', 'open', 0, 0 FROM DUAL WHERE 1 = 0"));
    foreach (['join_mode', 'status', 'name_key', 'dissolved_at'] as $c) {
        $allow("guilds : modification de $c autorisee", fn() => Db::exec("UPDATE guilds SET $c = $c WHERE id = 0"));
    }
    foreach (['id', 'name', 'created_by', 'create_cost', 'created_at'] as $c) {
        $deny("guilds : modification de $c refusee (immuable)", fn() => Db::exec("UPDATE guilds SET $c = $c WHERE id = 0"));
    }
    $deny('guilds : suppression refusee (une guilde dissoute reste)', fn() => Db::exec('DELETE FROM guilds WHERE id = 0'));
    // guild_members
    $allow('guild_members : ajout', fn() => Db::exec("INSERT INTO guild_members (user_id, guild_id, role) SELECT 0, 0, 'member' FROM DUAL WHERE 1 = 0"));
    $allow('guild_members : modification du role', fn() => Db::exec('UPDATE guild_members SET role = role WHERE user_id = 0'));
    $allow('guild_members : suppression (quitter, exclure)', fn() => Db::exec('DELETE FROM guild_members WHERE user_id = 0'));
    foreach (['user_id', 'guild_id', 'joined_at'] as $c) {
        $deny("guild_members : modification de $c refusee", fn() => Db::exec("UPDATE guild_members SET $c = $c WHERE user_id = 0"));
    }
    // guild_requests
    $allow('guild_requests : ajout', fn() => Db::exec("INSERT INTO guild_requests (guild_id, user_id, kind, created_by, expires_at) SELECT 0, 0, 'invite', 0, UTC_TIMESTAMP() FROM DUAL WHERE 1 = 0"));
    foreach (['status', 'is_pending', 'decided_at', 'decided_by'] as $c) {
        $allow("guild_requests : modification de $c autorisee (decision)", fn() => Db::exec("UPDATE guild_requests SET $c = $c WHERE id = 0"));
    }
    foreach (['guild_id', 'user_id', 'kind', 'created_by', 'created_at', 'expires_at'] as $c) {
        $deny("guild_requests : modification de $c refusee", fn() => Db::exec("UPDATE guild_requests SET $c = $c WHERE id = 0"));
    }
    $deny('guild_requests : suppression refusee', fn() => Db::exec('DELETE FROM guild_requests WHERE id = 0'));
    // guild_log
    $allow('guild_log : ajout', fn() => Db::exec("INSERT INTO guild_log (guild_id, action) SELECT 0, 'created' FROM DUAL WHERE 1 = 0"));
    $deny('guild_log : modification refusee (historique)', fn() => Db::exec('UPDATE guild_log SET detail = detail WHERE id = 0'));
    $deny('guild_log : suppression refusee (historique)', fn() => Db::exec('DELETE FROM guild_log WHERE id = 0'));
    $deny('guild_log : vidage refuse (TRUNCATE)', fn() => Db::exec('TRUNCATE TABLE guild_log'));
    $deny('hq_staff : lecture toujours refusee au jeu', fn() => Db::all('SELECT id FROM hq_staff WHERE id = 0'));

    // ---- Contraintes : une seule transaction, toujours annulee, avec des comptes crees pour l'essai
    $pdo = Db::pdo();
    $count = fn(): string => implode('/', array_map(fn($t) => (string) Db::val("SELECT COUNT(*) FROM $t"), ['users', 'guilds', 'guild_members', 'guild_requests', 'guild_log']));
    $before = $count();
    $pdo->beginTransaction();
    try {
        $n = 0;
        $mk = function () use (&$n): int {
            $n++;
            $tag = 'zz_g17_' . bin2hex(random_bytes(3)) . $n;
            Db::exec("INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES (?, ?, 'x', 'active', UTC_TIMESTAMP())", [$tag, $tag . '@example.com']);
            return (int) Db::pdo()->lastInsertId();
        };
        $u1 = $mk(); $u2 = $mk(); $u3 = $mk();
        $key = 'zz g17 ' . bin2hex(random_bytes(3));
        $guild = fn(string $k, string $extra = '', string $vals = '') => Db::exec(
            "INSERT INTO guilds (name, name_key, created_by$extra) VALUES ('Essai', ?, ?$vals)", [$k, $u1]);
        $allow('guild : creation valide', fn() => $guild($key));
        $gid = (int) $pdo->lastInsertId();
        $dup = function (string $label, callable $fn) use ($report, $code, $msg): void {
            try { $fn(); $report($label, false, 'accepte alors qu\'il doit etre refuse'); }
            catch (Throwable $e) { $report($label, $code($e) === 1062, 'code ' . $code($e) . ' au lieu de 1062 : ' . $msg($e)); }
        };
        $dup('guild : meme nom normalise refuse (1062)', fn() => $guild($key));
        $reject('guild : nom de 2 caracteres rejete', fn() => Db::exec("INSERT INTO guilds (name, name_key, created_by) VALUES ('ab', 'zz ab 17', ?)", [$u1]));
        $reject('guild : dissoute mais nom encore reserve rejetee', fn() => $guild($key . 'b', ', status, dissolved_at', ", 'dissolved', UTC_TIMESTAMP()"));
        $reject('guild : active sans nom normalise rejetee', fn() => Db::exec("INSERT INTO guilds (name, name_key, created_by) VALUES ('Essai', NULL, ?)", [$u1]));
        $reject('guild : active avec date de dissolution rejetee', fn() => $guild($key . 'c', ', dissolved_at', ', UTC_TIMESTAMP()'));
        $reject('guild : mode hors liste rejete', fn() => $guild($key . 'd', ', join_mode', ", 'closed'"));
        $reject('guild : cout negatif rejete', fn() => $guild($key . 'e', ', create_cost', ', -1'));
        $allow('guild : dissolution coherente acceptee', fn() => Db::exec("UPDATE guilds SET status = 'dissolved', name_key = NULL, dissolved_at = UTC_TIMESTAMP() WHERE id = ?", [$gid]));
        $allow('guild : le nom libere peut etre repris', fn() => $guild($key));
        $gid = (int) $pdo->lastInsertId();
        // Membres
        $mem = fn(int $u, string $role) => Db::exec('INSERT INTO guild_members (user_id, guild_id, role) VALUES (?, ?, ?)', [$u, $gid, $role]);
        $allow('membre : fondateur ajoute', fn() => $mem($u1, 'founder'));
        $dup('membre : second fondateur dans la meme guilde refuse (1062)', fn() => $mem($u2, 'founder'));
        $allow('membre : officier ajoute', fn() => $mem($u2, 'officer'));
        $dup('membre : un joueur dans deux guildes refuse (1062)', fn() => $mem($u2, 'member'));
        $dup('membre : promouvoir un 2e fondateur refuse (1062)', fn() => Db::exec("UPDATE guild_members SET role = 'founder' WHERE user_id = ?", [$u2]));
        $allow('membre : transmission dans l\'ordre (fondateur -> officier, puis officier -> fondateur)', function () use ($u1, $u2) {
            Db::exec("UPDATE guild_members SET role = 'officer' WHERE user_id = ?", [$u1]);
            Db::exec("UPDATE guild_members SET role = 'founder' WHERE user_id = ?", [$u2]);
        });
        $reject('membre : role hors liste rejete', fn() => Db::exec("INSERT INTO guild_members (user_id, guild_id, role) VALUES (?, ?, 'admin')", [$u3, $gid]));
        // Demandes
        $req = fn(string $extra = '', string $vals = '') => Db::exec(
            "INSERT INTO guild_requests (guild_id, user_id, kind, created_by, expires_at$extra) VALUES (?, ?, 'invite', ?, UTC_TIMESTAMP() + INTERVAL 7 DAY$vals)", [$gid, $u3, $u1]);
        $allow('demande : invitation en attente', fn() => $req());
        $rid = (int) $pdo->lastInsertId();
        $dup('demande : deux invitations en attente identiques refusees (1062)', fn() => $req());
        $reject('demande : en attente avec une date de decision rejetee', fn() => Db::exec(
            "INSERT INTO guild_requests (guild_id, user_id, kind, created_by, expires_at, decided_at) VALUES (?, ?, 'request', ?, UTC_TIMESTAMP() + INTERVAL 1 DAY, UTC_TIMESTAMP())", [$gid, $u1, $u1]));
        $reject('demande : decidee mais encore marquee en attente rejetee', fn() => Db::exec("UPDATE guild_requests SET status = 'accepted', decided_at = UTC_TIMESTAMP() WHERE id = ?", [$rid]));
        $reject('demande : decidee sans date rejetee', fn() => Db::exec("UPDATE guild_requests SET status = 'declined', is_pending = NULL WHERE id = ?", [$rid]));
        $reject('demande : echeance avant la creation rejetee', fn() => Db::exec(
            "INSERT INTO guild_requests (guild_id, user_id, kind, created_by, created_at, expires_at) VALUES (?, ?, 'request', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() - INTERVAL 1 DAY)", [$gid, $u1, $u1]));
        $allow('demande : decision coherente acceptee', fn() => Db::exec("UPDATE guild_requests SET status = 'declined', is_pending = NULL, decided_at = UTC_TIMESTAMP(), decided_by = ? WHERE id = ?", [$u3, $rid]));
        $allow('demande : une nouvelle invitation est possible apres la decision', fn() => $req());
        // Historique
        $allow('historique : ajout valide', fn() => Db::exec("INSERT INTO guild_log (guild_id, action, actor_id, detail) VALUES (?, 'mode_changed', ?, 'open')", [$gid, $u1]));
        $reject('historique : detail libre rejete', fn() => Db::exec("INSERT INTO guild_log (guild_id, action, detail) VALUES (?, 'created', 'Texte libre !')", [$gid]));
        $reject('historique : action hors liste rejetee', fn() => Db::exec("INSERT INTO guild_log (guild_id, action) VALUES (?, 'hacked')", [$gid]));
        // Cle etrangere : un joueur membre ne peut pas etre supprime (RESTRICT)
        $fk = function (string $label, callable $fn) use ($report, $code, $msg): void {
            try { $fn(); $report($label, false, 'accepte alors qu\'il doit etre refuse'); }
            catch (Throwable $e) { $report($label, in_array($code($e), [1451, 1644], true), 'code ' . $code($e) . ' au lieu de 1451/1644 : ' . $msg($e)); }
        };
        $fk('cle etrangere : un membre de guilde ne peut pas etre supprime', fn() => Db::exec('DELETE FROM users WHERE id = ?', [$u2]));
    } catch (Throwable $e) {
        $report('essais des contraintes', false, 'interrompus : code ' . $code($e) . ' ' . $msg($e));
    } finally {
        $pdo->rollBack();
    }
    try {
        $after = $count();
        $report('transaction d\'essai annulee (aucune ligne de test restante)', $after === $before, $before . ' avant, ' . $after . ' apres');
    } catch (Throwable $e) {
        $report('transaction d\'essai annulee', false, 'code ' . $code($e));
    }
}

echo '=== Resultat : ' . $nOk . ' OK, ' . $nKo . " ECHEC\n";
exit($nKo === 0 ? 0 : 1);
