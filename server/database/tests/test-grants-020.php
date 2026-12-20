<?php
declare(strict_types=1);
/**
 * Droits de la migration 020 (HQ des guildes et des reglages, lot 0.2-4).
 * Usage (root, web-vm-01) : php test-grants-020.php hq   puis   php test-grants-020.php game
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC, 2 si le test
 * ne peut pas demarrer. Aussi strict que 014 a 019 (1142/1143 pour un refus de droit, 1644 pour le declencheur, 4025 pour un CHECK).
 * Principe verifie : le HQ lit, renomme, gele ou degele une guilde, ecrit une ligne d'historique SANS acteur, change la valeur
 * d'un reglage (jamais ses bornes) et gere ses demandes ; il ne touche ni aux membres, ni au stock, ni aux registres.
 * Le jeu ne peut ni geler ni degeler une guilde (declencheur guilds_guard_update) et ne voit pas les demandes du HQ.
 * Les essais d'ecriture du jeu se font dans UNE transaction toujours annulee.
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-020.php game|hq\n");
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
    Db::all('SELECT 1 FROM guilds LIMIT 0');
} catch (Throwable $e) {
    fwrite(STDERR, 'ARRET : lecture de guilds impossible (code ' . $code($e) . ") : droits 020 non appliques ?\n");
    exit(2);
}

if ($hq) {
    foreach (['guilds', 'guild_members', 'guild_log', 'guild_wallets', 'guild_events', 'guild_unlocks', 'game_tunables', 'hq_tunable_requests'] as $t) {
        $allow("$t : lecture", fn() => Db::all("SELECT * FROM $t LIMIT 0"));
    }
    foreach (['guild_requests', 'guild_ledger_entries', 'guild_event_analyses'] as $t) {
        $deny("$t : lecture refusee", fn() => Db::all("SELECT 1 FROM $t LIMIT 0"));
    }
    foreach (['name', 'name_key', 'status'] as $c) {
        $allow("guilds : modification de $c autorisee (moderation)", fn() => Db::exec("UPDATE guilds SET $c = $c WHERE id = 0"));
    }
    foreach (['created_by', 'create_cost', 'join_mode', 'dissolved_at', 'created_at'] as $c) {
        $deny("guilds : modification de $c refusee", fn() => Db::exec("UPDATE guilds SET $c = $c WHERE id = 0"));
    }
    $deny('guilds : ajout refuse', fn() => Db::exec("INSERT INTO guilds (name, name_key, created_by) SELECT 'x', 'x', 0 FROM DUAL WHERE 1 = 0"));
    $deny('guilds : suppression refusee', fn() => Db::exec('DELETE FROM guilds WHERE id = 0'));
    $allow('guild_log : ajout (guilde, action, detail)', fn() => Db::exec("INSERT INTO guild_log (guild_id, action, detail) SELECT 0, 'renamed', 'hq' FROM DUAL WHERE 1 = 0"));
    $deny('guild_log : ajout avec un acteur refuse (la moderation reste anonyme)', fn() => Db::exec("INSERT INTO guild_log (guild_id, action, actor_id) SELECT 0, 'renamed', 1 FROM DUAL WHERE 1 = 0"));
    $deny('guild_log : modification refusee', fn() => Db::exec('UPDATE guild_log SET detail = detail WHERE id = 0'));
    $deny('guild_log : suppression refusee', fn() => Db::exec('DELETE FROM guild_log WHERE id = 0'));
    foreach (['guild_members' => 'DELETE FROM guild_members WHERE user_id = 0', 'guild_wallets' => 'UPDATE guild_wallets SET metal = metal WHERE guild_id = 0',
              'guild_events' => 'UPDATE guild_events SET status = status WHERE id = 0', 'guild_unlocks' => 'DELETE FROM guild_unlocks WHERE guild_id = 0'] as $t => $sql) {
        $deny("$t : aucune ecriture du HQ", fn() => Db::exec($sql));
    }
    foreach (['int_value', 'updated_at', 'updated_by'] as $c) {
        $allow("game_tunables : modification de $c autorisee", fn() => Db::exec("UPDATE game_tunables SET $c = $c WHERE name = 'zz'"));
    }
    foreach (['min_value', 'max_value', 'name'] as $c) {
        $deny("game_tunables : modification de $c refusee (bornes fixees par migration)", fn() => Db::exec("UPDATE game_tunables SET $c = $c WHERE name = 'zz'"));
    }
    $deny('game_tunables : ajout refuse', fn() => Db::exec("INSERT INTO game_tunables (name, int_value, min_value, max_value) SELECT 'zzz', 1, 0, 2 FROM DUAL WHERE 1 = 0"));
    $allow('hq_tunable_requests : ajout', fn() => Db::exec(
        "INSERT INTO hq_tunable_requests (name, old_value, new_value, reason, requested_by, expires_at) SELECT 'x', 1, 2, 'r', 0, UTC_TIMESTAMP() FROM DUAL WHERE 1 = 0"));
    foreach (['status', 'is_pending', 'decided_by', 'decided_at'] as $c) {
        $allow("hq_tunable_requests : modification de $c autorisee", fn() => Db::exec("UPDATE hq_tunable_requests SET $c = $c WHERE id = 0"));
    }
    foreach (['new_value', 'old_value', 'name', 'requested_by'] as $c) {
        $deny("hq_tunable_requests : modification de $c refusee", fn() => Db::exec("UPDATE hq_tunable_requests SET $c = $c WHERE id = 0"));
    }
    $deny('hq_tunable_requests : suppression refusee', fn() => Db::exec('DELETE FROM hq_tunable_requests WHERE id = 0'));
    // Les 5 permissions de 020 par leur nom (0.2-5 en ajoute deux autres en hq.guild.dissolve.*, comptees par test-grants-021)
    $n = (int) Db::val("SELECT COUNT(*) FROM hq_permissions WHERE slug IN ('hq.guild.view', 'hq.guild.moderate', 'hq.settings.view',
        'hq.settings.request', 'hq.settings.approve')");
    $report('permissions : 5 nouvelles (guildes et reglages)', $n === 5, $n . ' trouvee(s)');
} else {
    $deny('hq_tunable_requests : lecture refusee au jeu', fn() => Db::all('SELECT 1 FROM hq_tunable_requests LIMIT 0'));
    $deny('game_tunables : modification toujours refusee au jeu', fn() => Db::exec("UPDATE game_tunables SET int_value = int_value WHERE name = 'zz'"));
    $deny('guilds : renommer reste refuse au jeu', fn() => Db::exec('UPDATE guilds SET name = name WHERE id = 0'));
    $pdo = Db::pdo();
    $before = (string) Db::val('SELECT COUNT(*) FROM guilds') . '/' . (string) Db::val('SELECT COUNT(*) FROM users');
    $pdo->beginTransaction();
    try {
        $tag = 'zz_g20_' . bin2hex(random_bytes(4));
        Db::exec("INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES (?, ?, 'x', 'active', UTC_TIMESTAMP())", [$tag, $tag . '@example.com']);
        $u = (int) $pdo->lastInsertId();
        Db::exec("INSERT INTO guilds (name, name_key, created_by) VALUES ('Essai', ?, ?)", ['zz g20 ' . bin2hex(random_bytes(3)), $u]);
        $g = (int) $pdo->lastInsertId();
        $trig = function (string $label, callable $fn) use ($report, $code, $msg): void {
            try { $fn(); $report($label, false, 'accepte alors qu\'il doit etre refuse'); }
            catch (Throwable $e) { $report($label, $code($e) === 1644, 'code ' . $code($e) . ' au lieu de 1644 : ' . $msg($e)); }
        };
        $trig('declencheur : le jeu ne gele pas une guilde (1644)', fn() => Db::exec("UPDATE guilds SET status = 'frozen' WHERE id = ?", [$g]));
        $allow('declencheur : le jeu dissout toujours une guilde active (fondateur seul qui part)', fn() => Db::exec(
            "UPDATE guilds SET status = 'dissolved', name_key = NULL, dissolved_at = UTC_TIMESTAMP() WHERE id = ?", [$g]));
        $reject('contrainte : guilde gelee avec date de dissolution rejetee', fn() => Db::exec(
            "INSERT INTO guilds (name, name_key, created_by, status, dissolved_at) VALUES ('Essai', ?, ?, 'frozen', UTC_TIMESTAMP())", ['zz g20b ' . bin2hex(random_bytes(3)), $u]));
    } catch (Throwable $ex) {
        $report('essais du declencheur', false, 'interrompus : code ' . $code($ex) . ' ' . $msg($ex));
    } finally {
        $pdo->rollBack();
    }
    $after = (string) Db::val('SELECT COUNT(*) FROM guilds') . '/' . (string) Db::val('SELECT COUNT(*) FROM users');
    $report('transaction d\'essai annulee', $after === $before, $before . ' avant, ' . $after . ' apres');
}

echo '=== Resultat : ' . $nOk . ' OK, ' . $nKo . " ECHEC\n";
exit($nKo === 0 ? 0 : 1);
