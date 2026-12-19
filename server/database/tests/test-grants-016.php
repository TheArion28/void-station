<?php
declare(strict_types=1);
/**
 * Droits et garde-fous de la migration 016 (blocage automatique des IP : table ip_bans ; purge des comptes jamais actives).
 * Usage (root, web-vm-01) : php test-grants-016.php game   puis   php test-grants-016.php hq
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC,
 * 2 si le test ne peut pas demarrer (profil, configuration, connexion, chargement du code, table absente).
 *
 * Aussi strict que 014 et 015 : un refus de droit n'est compte OK que si MariaDB repond 1142 (table) ou 1143 (colonne) ; un refus du
 * declencheur users_guard_delete que s'il repond 1644 (signal du declencheur) ; une cle etrangere que si elle repond 1451.
 * Une table absente (1146) ou une faute de SQL (1064) est un ECHEC. Les essais d'ecriture (profil game) se font dans UNE
 * transaction toujours annulee : rien n'est ecrit en base.
 * Principe verifie ici : le jeu ne peut supprimer QUE des comptes en attente depuis plus de 7 jours, jamais un autre ;
 * personne ne supprime un blocage ; seul le HQ en leve un, et ne modifie que les colonnes de levee.
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-016.php game|hq\n");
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
    Db::all('SELECT 1 FROM ip_bans LIMIT 0');
} catch (Throwable $e) {
    if ($code($e) === 1146) {
        fwrite(STDERR, "ARRET : la table ip_bans n'existe pas (migration 016 non appliquee)\n");
        exit(2);
    }
    fwrite(STDERR, 'ARRET : lecture de ip_bans impossible (code ' . $code($e) . ") : droits 016 non appliques ?\n");
    exit(2);
}

$allow('security_events : lecture de l\'adresse et de la date (compteur du blocage)', fn() => Db::all('SELECT ip, created_at FROM security_events LIMIT 0'));
$allow('ip_bans : lecture', fn() => Db::all('SELECT * FROM ip_bans WHERE id = 0'));
$deny('ip_bans : suppression refusee (l\'historique reste)', fn() => Db::exec('DELETE FROM ip_bans WHERE id = 0'));
$deny('ip_bans : vidage refuse (TRUNCATE)', fn() => Db::exec('TRUNCATE TABLE ip_bans'));

if ($hq) {
    // ---- HQ : peut lever un blocage, rien de plus
    $allow('ip_bans : ajout autorise au HQ', fn() => Db::exec(
        "INSERT INTO ip_bans (ip, profile, events, expires_at) SELECT 'x', 'hq', 1, UTC_TIMESTAMP() + INTERVAL 1 HOUR FROM DUAL WHERE 1 = 0"));
    foreach (['lifted_at', 'lifted_by', 'lift_reason'] as $c) {
        $allow("ip_bans : modification de $c autorisee (levee)", fn() => Db::exec("UPDATE ip_bans SET $c = $c WHERE id = 0"));
    }
    foreach (['id', 'ip', 'profile', 'events', 'created_at', 'expires_at'] as $c) {
        $deny("ip_bans : modification de $c refusee au HQ", fn() => Db::exec("UPDATE ip_bans SET $c = $c WHERE id = 0"));
    }
    $deny('users : suppression refusee au HQ (aucun droit DELETE)', fn() => Db::exec('DELETE FROM users WHERE id = 0'));
} else {
    // ---- Jeu : cree un blocage, ne le modifie ni ne le leve jamais
    $allow('ip_bans : ajout autorise au jeu', fn() => Db::exec(
        "INSERT INTO ip_bans (ip, profile, events, expires_at) SELECT 'x', 'game', 1, UTC_TIMESTAMP() + INTERVAL 1 HOUR FROM DUAL WHERE 1 = 0"));
    foreach (['lifted_at', 'lifted_by', 'lift_reason', 'expires_at', 'ip'] as $c) {
        $deny("ip_bans : modification de $c refusee au jeu (seul le HQ leve)", fn() => Db::exec("UPDATE ip_bans SET $c = $c WHERE id = 0"));
    }
    $deny('hq_staff : lecture toujours refusee au jeu', fn() => Db::all('SELECT id FROM hq_staff WHERE id = 0'));

    // ---- Essais d'ecriture : une seule transaction, toujours annulee
    $pdo = Db::pdo();
    $beforeBans = (int) Db::val('SELECT COUNT(*) FROM ip_bans');
    $beforeUsers = (int) Db::val('SELECT COUNT(*) FROM users');
    $pdo->beginTransaction();
    try {
        $ban = fn(string $lift = 'NULL, NULL', string $until = 'UTC_TIMESTAMP() + INTERVAL 1 HOUR') => Db::exec(
            "INSERT INTO ip_bans (ip, profile, events, created_at, expires_at, lifted_at, lifted_by)
             VALUES ('x', 'game', 15, UTC_TIMESTAMP(), $until, $lift)");
        $allow('blocage : ajout valide accepte', fn() => $ban());
        $reject('blocage : echeance anterieure a la creation rejetee', fn() => $ban('NULL, NULL', 'UTC_TIMESTAMP() - INTERVAL 1 HOUR'));
        $reject('blocage : levee sans auteur rejetee', fn() => $ban('UTC_TIMESTAMP(), NULL'));
        $reject('blocage : auteur sans date de levee rejete', fn() => $ban("NULL, 'ssh'"));
        $reject('blocage : profil hors liste rejete', fn() => Db::exec(
            "INSERT INTO ip_bans (ip, profile, events, expires_at) VALUES ('x', 'web', 1, UTC_TIMESTAMP() + INTERVAL 1 HOUR)"));

        // Le declencheur : le jeu ne supprime que « pending », sans e-mail verifie, cree il y a plus de 7 jours
        $n = 0;
        $mk = function (string $status, string $created, string $verified = 'NULL') use (&$n): int {
            $n++;
            $tag = 'zz_g16_' . bin2hex(random_bytes(4)) . $n;
            Db::exec(
                "INSERT INTO users (username, email, password_hash, status, email_verified_at, created_at)
                 VALUES (?, ?, 'x', ?, $verified, $created)",
                [$tag, $tag . '@example.com', $status]
            );
            return (int) Db::pdo()->lastInsertId();
        };
        $old = 'UTC_TIMESTAMP() - INTERVAL 8 DAY';
        $recent = 'UTC_TIMESTAMP() - INTERVAL 6 DAY';
        $refuse('users : compte ACTIF ancien : suppression refusee par le declencheur', 1644,
            fn() => Db::exec('DELETE FROM users WHERE id = ?', [$mk('active', $old)]));
        $refuse('users : compte SUSPENDU ancien : suppression refusee par le declencheur', 1644,
            fn() => Db::exec('DELETE FROM users WHERE id = ?', [$mk('suspended', $old)]));
        $refuse('users : compte en attente de 6 jours : suppression refusee par le declencheur', 1644,
            fn() => Db::exec('DELETE FROM users WHERE id = ?', [$mk('pending', $recent)]));
        $refuse('users : compte en attente AVEC e-mail verifie : suppression refusee par le declencheur', 1644,
            fn() => Db::exec('DELETE FROM users WHERE id = ?', [$mk('pending', $old, 'UTC_TIMESTAMP()')]));
        $refuse('users : suppression de tous les comptes d\'un coup refusee (aucune ligne eligible n\'est seule)', 1644,
            fn() => Db::exec('DELETE FROM users WHERE username LIKE \'zz\\_g16\\_%\''));
        $uid = $mk('pending', $old);
        $deleted = 0;
        $allow('users : compte en attente de 8 jours, e-mail non verifie : suppression autorisee', function () use ($uid, &$deleted) {
            $deleted = Db::exec('DELETE FROM users WHERE id = ?', [$uid]);
        });
        $report('users : ... et la ligne est bien supprimee', $deleted === 1, $deleted . ' ligne(s)');
        // Cle etrangere : un compte en attente avec une trace economique ne part pas (RESTRICT)
        $uid2 = $mk('pending', $old);
        Db::exec('INSERT INTO stations (user_id) VALUES (?)', [$uid2]);
        $refuse('users : compte en attente ayant une station : refuse par la cle etrangere', 1451,
            fn() => Db::exec('DELETE FROM users WHERE id = ?', [$uid2]));
    } catch (Throwable $e) {
        $report('essais d\'ecriture', false, 'interrompus : code ' . $code($e) . ' ' . $msg($e));
    } finally {
        $pdo->rollBack();
    }
    try {
        $afterBans = (int) Db::val('SELECT COUNT(*) FROM ip_bans');
        $afterUsers = (int) Db::val('SELECT COUNT(*) FROM users');
        $report('transaction d\'essai annulee (aucun blocage ni compte de test restant)', $afterBans === $beforeBans && $afterUsers === $beforeUsers,
            ($afterBans - $beforeBans) . ' blocage(s), ' . ($afterUsers - $beforeUsers) . ' compte(s) en plus');
    } catch (Throwable $e) {
        $report('transaction d\'essai annulee', false, 'code ' . $code($e));
    }
}

echo '=== Resultat : ' . $nOk . ' OK, ' . $nKo . " ECHEC\n";
exit($nKo === 0 ? 0 : 1);
