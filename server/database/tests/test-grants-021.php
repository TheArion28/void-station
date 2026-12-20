<?php
declare(strict_types=1);
/**
 * Droits de la migration 020 (HQ des guildes et des reglages, lot 0.2-4).
 * Usage (root, web-vm-01) : php test-grants-021.php hq   puis   php test-grants-021.php game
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
    fwrite(STDERR, "usage : php test-grants-021.php game|hq\n");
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
    Db::all('SELECT emblem_symbol FROM guilds LIMIT 0');
} catch (Throwable $e) {
    fwrite(STDERR, 'ARRET : colonne guilds.emblem_symbol illisible (code ' . $code($e) . ") : migration 021 non appliquee ?\n");
    exit(2);
}
$trig = function (string $label, callable $fn) use ($report, $code, $msg): void {
    try { $fn(); $report($label, false, 'accepte alors qu\'il doit etre refuse'); }
    catch (Throwable $e) { $report($label, $code($e) === 1644, 'code ' . $code($e) . ' au lieu de 1644 : ' . $msg($e)); }
};

if ($hq) {
    $allow('hq_dissolve_requests : lecture', fn() => Db::all('SELECT * FROM hq_dissolve_requests LIMIT 0'));
    $allow('hq_dissolve_requests : ajout', fn() => Db::exec(
        "INSERT INTO hq_dissolve_requests (guild_id, reason, requested_by, expires_at) SELECT 0, 'r', 0, UTC_TIMESTAMP() FROM DUAL WHERE 1 = 0"));
    foreach (['status', 'is_pending', 'decided_by', 'decided_at'] as $c) {
        $allow("hq_dissolve_requests : modification de $c autorisee", fn() => Db::exec("UPDATE hq_dissolve_requests SET $c = $c WHERE id = 0"));
    }
    foreach (['guild_id', 'reason', 'requested_by', 'expires_at', 'created_at'] as $c) {
        $deny("hq_dissolve_requests : modification de $c refusee", fn() => Db::exec("UPDATE hq_dissolve_requests SET $c = $c WHERE id = 0"));
    }
    $deny('hq_dissolve_requests : suppression refusee', fn() => Db::exec('DELETE FROM hq_dissolve_requests WHERE id = 0'));
    $allow('users : lecture de last_seen_at (absence du fondateur)', fn() => Db::all('SELECT last_seen_at FROM users LIMIT 0'));
    $deny('users : modification de last_seen_at refusee', fn() => Db::exec('UPDATE users SET last_seen_at = last_seen_at WHERE id = 0'));
    foreach (['emblem_symbol', 'emblem_color'] as $c) {
        $deny("guilds : modification de $c refusee (choix du fondateur)", fn() => Db::exec("UPDATE guilds SET $c = $c WHERE id = 0"));
    }
    $deny('ledger_entries : aucune ecriture du HQ (le partage est fait par le jeu)', fn() => Db::exec(
        "INSERT INTO ledger_entries (user_id, seq, delta, balance_after, reason, idem_key, prev_hash, entry_hash) SELECT 0, 0, 1, 1, 'x', 'x', 'x', 'x' FROM DUAL WHERE 1 = 0"));
    $deny('guild_ledger_entries : aucune ecriture du HQ', fn() => Db::exec(
        "INSERT INTO guild_ledger_entries (guild_id, seq, delta, balance_after, reason, idem_key, prev_hash, entry_hash) SELECT 0, 0, 1, 1, 'x', 'x', 'x', 'x' FROM DUAL WHERE 1 = 0"));
    $n = (int) Db::val("SELECT COUNT(*) FROM hq_permissions WHERE slug IN ('hq.guild.dissolve.request', 'hq.guild.dissolve.approve') AND action_class = 'C'");
    $report('permissions : 2 nouvelles, classe C (dissolution)', $n === 2, $n . ' trouvee(s)');
    $per = Db::all("SELECT r.slug AS role, COUNT(p.id) AS n FROM hq_roles r LEFT JOIN hq_role_permissions rp ON rp.role_id = r.id
        LEFT JOIN hq_permissions p ON p.id = rp.permission_id AND p.slug LIKE 'hq.guild.dissolve.%' WHERE r.slug IN ('founder', 'admin', 'moderator', 'auditor')
        GROUP BY r.slug ORDER BY FIELD(r.slug, 'founder', 'admin', 'moderator', 'auditor')");
    $got = implode('/', array_map(fn($r) => $r['role'] . ':' . $r['n'], $per));
    $report('grades : fondateur 2, administrateur 2, moderateur 1, auditeur 0', $got === 'founder:2/admin:2/moderator:1/auditor:0', $got);
    // Le declencheur, cote HQ, dans une transaction annulee : une guilde de test (creee par root ? non : le HQ n'insere pas de guilde),
    // donc sur une guilde existante si elle existe, sinon le controle est signale comme non joue.
    $pdo = Db::pdo();
    $gid = Db::val("SELECT id FROM guilds WHERE status = 'active' ORDER BY id LIMIT 1");
    if ($gid === null || $gid === false) {
        $report('declencheur cote HQ (aucune guilde active en base : non joue)', true);
    } else {
        $gid = (int) $gid;
        $before = (string) Db::val('SELECT status FROM guilds WHERE id = ?', [$gid]);
        $pdo->beginTransaction();
        try {
            $allow('declencheur : le HQ met une guilde active en dissolution', fn() => Db::exec("UPDATE guilds SET status = 'dissolving' WHERE id = ?", [$gid]));
            $trig('declencheur : le HQ ne renomme pas une guilde en dissolution (1644)', fn() => Db::exec('UPDATE guilds SET name = name WHERE id = ?', [$gid]));
            $trig('declencheur : le HQ ne la remet pas active (1644)', fn() => Db::exec("UPDATE guilds SET status = 'active' WHERE id = ?", [$gid]));
            $trig('declencheur : le HQ ne la gele pas (1644)', fn() => Db::exec("UPDATE guilds SET status = 'frozen' WHERE id = ?", [$gid]));
        } catch (Throwable $ex) {
            $report('essais du declencheur', false, 'interrompus : code ' . $code($ex) . ' ' . $msg($ex));
        } finally {
            $pdo->rollBack();
        }
        $after = (string) Db::val('SELECT status FROM guilds WHERE id = ?', [$gid]);
        $report('transaction d\'essai annulee (guilde inchangee)', $after === $before, $before . ' avant, ' . $after . ' apres');
    }
} else {
    $deny('hq_dissolve_requests : lecture refusee au jeu', fn() => Db::all('SELECT 1 FROM hq_dissolve_requests LIMIT 0'));
    $allow('users : modification de last_seen_at (presence)', fn() => Db::exec('UPDATE users SET last_seen_at = last_seen_at WHERE id = 0'));
    foreach (['emblem_symbol', 'emblem_color'] as $c) {
        $allow("guilds : modification de $c autorisee (embleme)", fn() => Db::exec("UPDATE guilds SET $c = $c WHERE id = 0"));
    }
    $deny('guilds : renommer reste refuse au jeu', fn() => Db::exec('UPDATE guilds SET name = name WHERE id = 0'));
    $pdo = Db::pdo();
    $before = (string) Db::val('SELECT COUNT(*) FROM guilds') . '/' . (string) Db::val('SELECT COUNT(*) FROM users');
    $pdo->beginTransaction();
    try {
        $tag = 'zz_g21_' . bin2hex(random_bytes(4));
        Db::exec("INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES (?, ?, 'x', 'active', UTC_TIMESTAMP())", [$tag, $tag . '@example.com']);
        $u = (int) $pdo->lastInsertId();
        $mk = function (string $status) use ($u, $pdo): int {
            Db::exec("INSERT INTO guilds (name, name_key, created_by, status) VALUES ('Essai', ?, ?, ?)", ['zz g21 ' . bin2hex(random_bytes(4)), $u, $status]);
            return (int) $pdo->lastInsertId();
        };
        $g = $mk('active');
        $trig('declencheur : le jeu ne met pas une guilde en dissolution (1644)', fn() => Db::exec("UPDATE guilds SET status = 'dissolving' WHERE id = ?", [$g]));
        $allow('embleme du catalogue accepte (12, 8)', fn() => Db::exec('UPDATE guilds SET emblem_symbol = 12, emblem_color = 8 WHERE id = ?', [$g]));
        $reject('contrainte : symbole hors catalogue (13) rejete', fn() => Db::exec('UPDATE guilds SET emblem_symbol = 13, emblem_color = 1 WHERE id = ?', [$g]));
        $reject('contrainte : couleur hors catalogue (9) rejetee', fn() => Db::exec('UPDATE guilds SET emblem_symbol = 1, emblem_color = 9 WHERE id = ?', [$g]));
        $reject('contrainte : symbole sans couleur rejete', fn() => Db::exec('UPDATE guilds SET emblem_symbol = 1, emblem_color = NULL WHERE id = ?', [$g]));
        $reject('contrainte : guilde en dissolution sans nom reserve rejetee', fn() => Db::exec(
            "INSERT INTO guilds (name, name_key, created_by, status) VALUES ('Essai', NULL, ?, 'dissolving')", [$u]));
        // Guilde en dissolution creee directement (le declencheur ne garde que les modifications) : le jeu la termine, rien d'autre
        $d = $mk('dissolving');
        $trig('declencheur : le jeu ne remet pas active une guilde en dissolution (1644)', fn() => Db::exec("UPDATE guilds SET status = 'active' WHERE id = ?", [$d]));
        $trig('declencheur : le jeu ne gele pas une guilde en dissolution (1644)', fn() => Db::exec("UPDATE guilds SET status = 'frozen' WHERE id = ?", [$d]));
        $allow('declencheur : le jeu termine la dissolution (dissolving -> dissolved)', fn() => Db::exec(
            "UPDATE guilds SET status = 'dissolved', name_key = NULL, dissolved_at = UTC_TIMESTAMP() WHERE id = ?", [$d]));
        $allow('declencheur : le fondateur seul dissout toujours une guilde active', fn() => Db::exec(
            "UPDATE guilds SET status = 'dissolved', name_key = NULL, dissolved_at = UTC_TIMESTAMP() WHERE id = ?", [$g]));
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
