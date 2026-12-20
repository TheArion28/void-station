<?php
declare(strict_types=1);
/**
 * Droits et contraintes de la migration 018 (CITADEL : stock et registre des guildes, lot 0.2-2).
 * Usage (root, web-vm-01) : php test-grants-018.php game   puis   php test-grants-018.php hq
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC,
 * 2 si le test ne peut pas demarrer. Aussi strict que 014 a 017 (1142/1143 pour un refus de droit, 4025/1265/1264 pour une
 * contrainte, 1062 pour un doublon). Les essais d'ecriture se font dans UNE transaction toujours annulee.
 * Principe verifie : le registre d'une guilde est en ajout seul ; le jeu change le solde mais jamais la guilde d'un stock ;
 * il lit les deux nouveaux reglages sans pouvoir les modifier. Le HQ n'a aucun droit (lot 0.2-4).
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-018.php game|hq\n");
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
    Db::all('SELECT 1 FROM guild_wallets LIMIT 0');
} catch (Throwable $e) {
    if ($code($e) === 1146) {
        fwrite(STDERR, "ARRET : la table guild_wallets n'existe pas (migration 018 non appliquee)\n");
        exit(2);
    }
    if (!$hq) {
        fwrite(STDERR, 'ARRET : lecture de guild_wallets impossible (code ' . $code($e) . ") : droits 018 non appliques ?\n");
        exit(2);
    }
}

if ($hq) {
    // Depuis 0.2-4 (droits 020) le HQ lit le stock des guildes, jamais leur registre ; il ne modifie rien ici.
    $allow('guild_wallets : lecture autorisee au HQ (lot 0.2-4)', fn() => Db::all('SELECT 1 FROM guild_wallets LIMIT 0'));
    $deny('guild_ledger_entries : lecture toujours refusee au HQ', fn() => Db::all('SELECT 1 FROM guild_ledger_entries LIMIT 0'));
    $deny('guild_wallets : modification refusee au HQ', fn() => Db::exec('UPDATE guild_wallets SET metal = metal WHERE guild_id = 0'));
} else {
    $allow('guild_wallets : lecture', fn() => Db::all('SELECT * FROM guild_wallets LIMIT 0'));
    $allow('guild_ledger_entries : lecture', fn() => Db::all('SELECT * FROM guild_ledger_entries LIMIT 0'));
    $allow('guild_wallets : ajout (stock cree a la fondation)', fn() => Db::exec("INSERT INTO guild_wallets (guild_id, metal, seq, last_hash) SELECT 0, 0, 0, 'x' FROM DUAL WHERE 1 = 0"));
    foreach (['metal', 'seq', 'last_hash', 'updated_at'] as $c) {
        $allow("guild_wallets : modification de $c autorisee", fn() => Db::exec("UPDATE guild_wallets SET $c = $c WHERE guild_id = 0"));
    }
    $deny('guild_wallets : modification de guild_id refusee', fn() => Db::exec('UPDATE guild_wallets SET guild_id = guild_id WHERE guild_id = 0'));
    $deny('guild_wallets : suppression refusee', fn() => Db::exec('DELETE FROM guild_wallets WHERE guild_id = 0'));
    $allow('guild_ledger_entries : ajout', fn() => Db::exec(
        "INSERT INTO guild_ledger_entries (guild_id, seq, delta, balance_after, reason, idem_key, prev_hash, entry_hash, created_at)
         SELECT 0, 1, 1, 1, 'donation', 'k', 'p', 'e', UTC_TIMESTAMP() FROM DUAL WHERE 1 = 0"));
    foreach (['delta', 'balance_after', 'entry_hash', 'idem_key'] as $c) {
        $deny("guild_ledger_entries : modification de $c refusee (ajout seul)", fn() => Db::exec("UPDATE guild_ledger_entries SET $c = $c WHERE id = 0"));
    }
    $deny('guild_ledger_entries : suppression refusee', fn() => Db::exec('DELETE FROM guild_ledger_entries WHERE id = 0'));
    $deny('guild_ledger_entries : vidage refuse (TRUNCATE)', fn() => Db::exec('TRUNCATE TABLE guild_ledger_entries'));
    $deny('game_tunables : modification toujours refusee', fn() => Db::exec("UPDATE game_tunables SET int_value = int_value WHERE name = 'guild_metal_cap'"));
    $n = (int) Db::val("SELECT COUNT(*) FROM game_tunables WHERE name IN ('guild_donation_daily_cap', 'guild_metal_cap')");
    $report('game_tunables : les deux reglages de la CITADEL existent', $n === 2, $n . ' ligne(s)');
    $deny('ledger_entries : modification toujours refusee au jeu', fn() => Db::exec('UPDATE ledger_entries SET delta = delta WHERE id = 0'));

    // ---- Contraintes : une transaction toujours annulee, avec un compte et une guilde crees pour l'essai
    $pdo = Db::pdo();
    $count = fn(): string => implode('/', array_map(fn($t) => (string) Db::val("SELECT COUNT(*) FROM $t"), ['users', 'guilds', 'guild_wallets', 'guild_ledger_entries']));
    $before = $count();
    $pdo->beginTransaction();
    try {
        $tag = 'zz_g18_' . bin2hex(random_bytes(4));
        Db::exec("INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES (?, ?, 'x', 'active', UTC_TIMESTAMP())", [$tag, $tag . '@example.com']);
        $u = (int) $pdo->lastInsertId();
        Db::exec("INSERT INTO guilds (name, name_key, created_by) VALUES ('Essai', ?, ?)", ['zz g18 ' . bin2hex(random_bytes(3)), $u]);
        $g = (int) $pdo->lastInsertId();
        $dup = function (string $label, callable $fn) use ($report, $code, $msg): void {
            try { $fn(); $report($label, false, 'accepte alors qu\'il doit etre refuse'); }
            catch (Throwable $e) { $report($label, $code($e) === 1062, 'code ' . $code($e) . ' au lieu de 1062 : ' . $msg($e)); }
        };
        $allow('stock : creation', fn() => Db::exec("INSERT INTO guild_wallets (guild_id, metal, seq, last_hash) VALUES (?, 0, 0, 'g')", [$g]));
        $dup('stock : un seul stock par guilde (1062)', fn() => Db::exec("INSERT INTO guild_wallets (guild_id, metal, seq, last_hash) VALUES (?, 0, 0, 'g')", [$g]));
        $reject('stock : solde negatif rejete', fn() => Db::exec('UPDATE guild_wallets SET metal = -1 WHERE guild_id = ?', [$g]));
        $e = fn(int $seq, int $delta, string $key, string $reason = 'donation') => Db::exec(
            "INSERT INTO guild_ledger_entries (guild_id, seq, delta, balance_after, reason, idem_key, actor_id, prev_hash, entry_hash, created_at)
             VALUES (?, ?, ?, 5, ?, ?, ?, 'p', 'e', UTC_TIMESTAMP(6))", [$g, $seq, $delta, $reason, $key, $u]);
        $allow('registre : ecriture valide', fn() => $e(1, 5, 'gdon:test:1'));
        $dup('registre : meme numero d\'ordre refuse (1062)', fn() => $e(1, 5, 'gdon:test:2'));
        $dup('registre : meme cle refusee (1062, idempotence)', fn() => $e(2, 5, 'gdon:test:1'));
        $reject('registre : montant nul rejete', fn() => $e(3, 0, 'gdon:test:3'));
        $reject('registre : motif mal forme rejete', fn() => $e(4, 5, 'gdon:test:4', 'Don!'));
        $fk = function (string $label, callable $fn) use ($report, $code, $msg): void {
            try { $fn(); $report($label, false, 'accepte alors qu\'il doit etre refuse'); }
            catch (Throwable $e) { $report($label, $code($e) === 1452, 'code ' . $code($e) . ' au lieu de 1452 : ' . $msg($e)); }
        };
        $fk('stock : guilde inexistante refusee (cle etrangere)', fn() => Db::exec("INSERT INTO guild_wallets (guild_id, metal, seq, last_hash) VALUES (0, 0, 0, 'g')"));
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
