<?php
declare(strict_types=1);
/**
 * Droits et contraintes de la migration 013 (compte de secours, alertes du HQ).
 * Usage (root, web-vm-01) : php test-grants-013.php game   puis   php test-grants-013.php hq
 * Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC". Code 0 si tout est OK, 1 s'il y a un ECHEC,
 * 2 si le test ne peut pas demarrer (profil, configuration, connexion ou chargement du code).
 *
 * Plus strict que les tests 011 et 012 : un refus n'est compte OK que si MariaDB repond "commande refusee"
 * (1142 pour une table, 1143 pour une colonne). Une table absente (1146) ou une faute de SQL (1064) est un ECHEC.
 * Les essais de contraintes CHECK (profil hq) se font dans UNE transaction toujours annulee : rien n'est ecrit en base.
 */
define('BASE_PATH', dirname(__DIR__, 2));
$profile = $argv[1] ?? '';
if (!in_array($profile, ['game', 'hq'], true)) {
    fwrite(STDERR, "usage : php test-grants-013.php game|hq\n");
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

if (!$hq) {
    // ---- Profil du jeu : alertes en lecture et etat d'envoi seulement ; aucun acces au compte de secours.
    $allow('hq_alerts : lecture des colonnes d\'envoi', fn() => Db::all(
        'SELECT id, level, kind, message, created_at, mail_state, mailed_at FROM hq_alerts WHERE id = 0'));
    $deny('hq_alerts : lecture de staff_id refusee', fn() => Db::all('SELECT staff_id FROM hq_alerts WHERE id = 0'));
    $deny('hq_alerts : SELECT * refuse (staff_id inclus)', fn() => Db::all('SELECT * FROM hq_alerts WHERE id = 0'));
    $allow('hq_alerts : mise a jour de mail_state et mailed_at', fn() => Db::exec(
        "UPDATE hq_alerts SET mail_state = 'queued', mailed_at = UTC_TIMESTAMP() WHERE id = 0 AND mail_state = 'pending'"));
    $deny('hq_alerts : modification du message refusee', fn() => Db::exec('UPDATE hq_alerts SET message = message WHERE id = 0'));
    $deny('hq_alerts : modification du niveau refusee', fn() => Db::exec('UPDATE hq_alerts SET level = level WHERE id = 0'));
    $deny('hq_alerts : modification du type refusee', fn() => Db::exec('UPDATE hq_alerts SET kind = kind WHERE id = 0'));
    $deny('hq_alerts : modification de la date refusee', fn() => Db::exec('UPDATE hq_alerts SET created_at = created_at WHERE id = 0'));
    $deny('hq_alerts : creation refusee', fn() => Db::exec(
        "INSERT INTO hq_alerts (level, kind, message) SELECT 'info', 'x', 'y' FROM DUAL WHERE 1 = 0"));
    $deny('hq_alerts : suppression refusee', fn() => Db::exec('DELETE FROM hq_alerts WHERE id = 0'));
    $deny('hq_breakglass : lecture refusee', fn() => Db::all('SELECT id FROM hq_breakglass WHERE id = 0'));
    $deny('hq_breakglass : creation refusee', fn() => Db::exec(
        "INSERT INTO hq_breakglass (id, staff_id, state, generation, sealed_at, seal_mac) SELECT 1, 0, 'sealed', 1, UTC_TIMESTAMP(), '' FROM DUAL WHERE 1 = 0"));
    $deny('hq_breakglass : mise a jour refusee', fn() => Db::exec("UPDATE hq_breakglass SET state = state WHERE id = 0"));
    $deny('hq_breakglass : suppression refusee', fn() => Db::exec('DELETE FROM hq_breakglass WHERE id = 0'));
    $deny('hq_staff : lecture toujours refusee au jeu', fn() => Db::all('SELECT id FROM hq_staff WHERE id = 0'));
} else {
    // ---- Profil du HQ : compte de secours (lecture, creation, etat), alertes deposees mais jamais modifiees.
    $allow('hq_breakglass : lecture', fn() => Db::all('SELECT * FROM hq_breakglass WHERE id = 0'));
    $allow('hq_breakglass : creation', fn() => Db::exec(
        "INSERT INTO hq_breakglass (id, staff_id, state, generation, sealed_at, seal_mac) SELECT 1, 0, 'sealed', 1, UTC_TIMESTAMP(), '' FROM DUAL WHERE 1 = 0"));
    $allow('hq_breakglass : mise a jour de l\'etat et du scelle', fn() => Db::exec(
        'UPDATE hq_breakglass SET state = state, generation = generation, sealed_at = sealed_at, opened_at = opened_at,
         expires_at = expires_at, closed_at = closed_at, open_reason = open_reason, close_cause = close_cause, seal_mac = seal_mac WHERE id = 0'));
    $deny('hq_breakglass : changement du compte rattache refuse', fn() => Db::exec('UPDATE hq_breakglass SET staff_id = staff_id WHERE id = 0'));
    $deny('hq_breakglass : changement de l\'id refuse', fn() => Db::exec('UPDATE hq_breakglass SET id = id WHERE id = 0'));
    $deny('hq_breakglass : suppression refusee', fn() => Db::exec('DELETE FROM hq_breakglass WHERE id = 0'));
    $allow('hq_alerts : lecture', fn() => Db::all('SELECT * FROM hq_alerts WHERE id = 0'));
    $allow('hq_alerts : depot (level, kind, message, staff_id)', fn() => Db::exec(
        "INSERT INTO hq_alerts (level, kind, message, staff_id) SELECT 'info', 'x', 'y', NULL FROM DUAL WHERE 1 = 0"));
    $deny('hq_alerts : depot avec un etat d\'envoi choisi refuse', fn() => Db::exec(
        "INSERT INTO hq_alerts (level, kind, message, mail_state) SELECT 'info', 'x', 'y', 'queued' FROM DUAL WHERE 1 = 0"));
    $deny('hq_alerts : depot avec une date choisie refuse', fn() => Db::exec(
        "INSERT INTO hq_alerts (level, kind, message, created_at) SELECT 'info', 'x', 'y', UTC_TIMESTAMP() FROM DUAL WHERE 1 = 0"));
    $deny('hq_alerts : modification de l\'etat d\'envoi refusee', fn() => Db::exec("UPDATE hq_alerts SET mail_state = 'skipped' WHERE id = 0"));
    $deny('hq_alerts : modification du message refusee', fn() => Db::exec('UPDATE hq_alerts SET message = message WHERE id = 0'));
    $deny('hq_alerts : suppression refusee', fn() => Db::exec('DELETE FROM hq_alerts WHERE id = 0'));

    // ---- Grade de secours : poids 90, lecture et approbations seulement.
    $role = Db::one("SELECT id, weight FROM hq_roles WHERE slug = 'emergency'");
    $report('grade emergency present, poids 90', $role !== null && (int) $role['weight'] === 90,
        $role === null ? 'absent' : 'poids ' . $role['weight']);
    $w = Db::col("SELECT weight FROM hq_roles WHERE slug IN ('admin', 'founder') ORDER BY weight");
    $report('grade emergency entre administrateur et fondateur', $role !== null && count($w) === 2
        && (int) $w[0] < (int) $role['weight'] && (int) $role['weight'] < (int) $w[1],
        'poids admin/fondateur : ' . implode('/', $w));
    $expected = ['hq.audit.verify', 'hq.audit.view', 'hq.dashboard.view', 'hq.economy.adjust.approve', 'hq.economy.view',
        'hq.staff.reset.approve', 'hq.staff.role.approve', 'hq.staff.view', 'hq.station.fault.approve', 'hq.station.fault.view'];
    $perms = $role === null ? [] : Db::col(
        'SELECT p.slug FROM hq_role_permissions rp JOIN hq_permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? ORDER BY p.slug',
        [(int) $role['id']]);
    $report('grade emergency : exactement les 10 permissions prevues', $perms === $expected,
        'trouve : ' . implode(',', $perms));
    $bad = array_filter($perms, fn($s) => preg_match('/\.(request|invite|disable)$/', $s));
    $report('grade emergency : aucune demande, invitation ni desactivation', $perms !== [] && $bad === [],
        $perms === [] ? 'aucune permission' : implode(',', $bad));

    // ---- Contraintes CHECK : une seule transaction, toujours annulee.
    $pdo = Db::pdo();
    $pdo->beginTransaction();
    try {
        $staff = Db::val('SELECT MIN(id) FROM hq_staff');
        if ($staff === null) {
            $report('contraintes de hq_breakglass', false, 'aucun compte du personnel : impossible de tester');
        } else {
            $staff = (int) $staff;
            $reject('hq_breakglass : une seule ligne (id = 2 rejete)', fn() => Db::exec(
                "INSERT INTO hq_breakglass (id, staff_id, state, generation, sealed_at, seal_mac) VALUES (2, ?, 'sealed', 1, UTC_TIMESTAMP(), REPEAT('0', 64))",
                [$staff]));
            if (Db::val('SELECT COUNT(*) FROM hq_breakglass WHERE id = 1') == 0) {
                $allow('hq_breakglass : ligne scellee valide acceptee', fn() => Db::exec(
                    "INSERT INTO hq_breakglass (id, staff_id, state, generation, sealed_at, seal_mac) VALUES (1, ?, 'sealed', 1, UTC_TIMESTAMP(), REPEAT('0', 64))",
                    [$staff]));
            }
            $sealed = "UPDATE hq_breakglass SET state = 'sealed', generation = 1, opened_at = NULL, expires_at = NULL, closed_at = NULL,
                       open_reason = NULL, close_cause = NULL WHERE id = 1";
            $open = fn(string $minutes, string $reason = "'motif de test'") => "UPDATE hq_breakglass SET state = 'open', opened_at = UTC_TIMESTAMP(),
                       expires_at = UTC_TIMESTAMP() + INTERVAL $minutes MINUTE, closed_at = NULL, close_cause = NULL, open_reason = $reason WHERE id = 1";
            $allow('hq_breakglass : retour a l\'etat scelle accepte', fn() => Db::exec($sealed));
            $allow('hq_breakglass : ouverture de 60 min acceptee', fn() => Db::exec($open('60')));
            Db::exec($sealed);
            $allow('hq_breakglass : ouverture de 120 min acceptee', fn() => Db::exec($open('120')));
            Db::exec($sealed);
            $allow('hq_breakglass : ouverture de 5 min acceptee', fn() => Db::exec($open('5')));
            Db::exec($sealed);
            $reject('hq_breakglass : ouverture de 121 min rejetee', fn() => Db::exec($open('121')));
            $reject('hq_breakglass : ouverture de 4 min rejetee', fn() => Db::exec($open('4')));
            $reject('hq_breakglass : ouverture sans motif rejetee', fn() => Db::exec($open('60', 'NULL')));
            $reject('hq_breakglass : etat scelle avec date d\'ouverture rejete', fn() => Db::exec(
                "UPDATE hq_breakglass SET state = 'sealed', opened_at = UTC_TIMESTAMP() WHERE id = 1"));
            $reject('hq_breakglass : etat consomme sans date de fermeture rejete', fn() => Db::exec(
                "UPDATE hq_breakglass SET state = 'used', opened_at = UTC_TIMESTAMP(), closed_at = NULL, close_cause = 'manual' WHERE id = 1"));
            $allow('hq_breakglass : etat consomme complet accepte', fn() => Db::exec(
                "UPDATE hq_breakglass SET state = 'used', opened_at = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP() + INTERVAL 10 MINUTE,
                 closed_at = UTC_TIMESTAMP(), close_cause = 'manual', open_reason = 'motif de test' WHERE id = 1"));
            Db::exec($sealed);
            $reject('hq_breakglass : generation 0 rejetee', fn() => Db::exec('UPDATE hq_breakglass SET generation = 0 WHERE id = 1'));
            $reject('hq_breakglass : etat hors liste rejete', fn() => Db::exec("UPDATE hq_breakglass SET state = 'ouvert' WHERE id = 1"));
        }

        $allow('hq_alerts : depot valide', fn() => Db::exec(
            "INSERT INTO hq_alerts (level, kind, message, staff_id) VALUES ('warning', 'bg_test', 'controle des droits 013', NULL)"));
        $row = Db::one("SELECT mail_state, mailed_at, ABS(TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP())) AS skew
                        FROM hq_alerts WHERE id = LAST_INSERT_ID()");
        $report('hq_alerts : depot en attente d\'envoi, date de la base', $row !== null && $row['mail_state'] === 'pending'
            && $row['mailed_at'] === null && (int) $row['skew'] <= 5, json_encode($row));
        $reject('hq_alerts : message sur deux lignes rejete', fn() => Db::exec(
            "INSERT INTO hq_alerts (level, kind, message) VALUES ('info', 'bg_test', CONCAT('ligne 1', CHAR(10), 'Bcc: x'))"));
        $reject('hq_alerts : retour chariot rejete', fn() => Db::exec(
            "INSERT INTO hq_alerts (level, kind, message) VALUES ('info', 'bg_test', CONCAT('a', CHAR(13), 'b'))"));
        $reject('hq_alerts : message vide rejete', fn() => Db::exec(
            "INSERT INTO hq_alerts (level, kind, message) VALUES ('info', 'bg_test', '')"));
        $reject('hq_alerts : type mal forme rejete', fn() => Db::exec(
            "INSERT INTO hq_alerts (level, kind, message) VALUES ('info', 'Bg-Test', 'x')"));
        $reject('hq_alerts : niveau hors liste rejete', fn() => Db::exec(
            "INSERT INTO hq_alerts (level, kind, message) VALUES ('debug', 'bg_test', 'x')"));
    } catch (Throwable $e) {
        $report('essais des contraintes', false, 'interrompus : code ' . $code($e) . ' ' . $msg($e));
    } finally {
        $pdo->rollBack();
    }
    try {
        $left = (int) Db::val("SELECT COUNT(*) FROM hq_alerts WHERE kind = 'bg_test'");
        $report('transaction d\'essai annulee (aucune alerte de test restante)', $left === 0, $left . ' ligne(s)');
    } catch (Throwable $e) {
        $report('transaction d\'essai annulee (aucune alerte de test restante)', false, 'code ' . $code($e));
    }
}

echo '=== Resultat : ' . $nOk . ' OK, ' . $nKo . " ECHEC\n";
exit($nKo === 0 ? 0 : 1);
