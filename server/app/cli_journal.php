<?php
declare(strict_types=1);

/**
 * Journal du joueur (0.1b-8B), sous le compte du jeu, en root sur web-vm-01 :
 *   runuser -u vs-game -- php /var/www/voidstation.shendow.fr/app/cli_journal.php cutoff   (une fois, APRES le deploiement du code)
 *   runuser -u vs-game -- php /var/www/voidstation.shendow.fr/app/cli_journal.php verify   (a tout moment)
 * cutoff : pose la date de coupure (une seule fois ; la relancer affiche la date deja posee). Sans retro-remplissage, la
 *          regle « somme des faits d'extraction = somme du registre » ne vaut que pour les ecritures POSTERIEURES.
 * verify : chaque ecriture d'extraction du registre posterieure a la coupure (et de moins de 85 jours, les faits etant purges
 *          a 90) a exactement un fait de meme cle et de meme montant, et inversement. Code 0 si conforme, 1 sinon, 2 erreur.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', dirname(__DIR__));
define('APP_PROFILE', 'game');
define('LOG_CHANNEL', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');

use App\Core\Db;

try {
    switch ((string) ($argv[1] ?? '')) {
        case 'cutoff':
            Db::exec("INSERT IGNORE INTO game_settings (name, value) VALUES ('journal_cutoff', DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s'))");
            echo 'OK coupure du journal : ' . Db::val("SELECT value FROM game_settings WHERE name = 'journal_cutoff'") . " UTC\n";
            exit(0);
        case 'verify':
            $cut = Db::val("SELECT value FROM game_settings WHERE name = 'journal_cutoff'");
            if ($cut === null) {
                echo "ERREUR coupure absente : lancer \"cutoff\" d'abord\n";
                exit(2);
            }
            $from = (string) Db::val('SELECT GREATEST(?, UTC_TIMESTAMP() - INTERVAL 85 DAY)', [$cut]);
            $l = Db::one(
                "SELECT COUNT(*) AS n, COALESCE(SUM(delta), 0) AS s FROM ledger_entries WHERE reason = 'extraction' AND created_at > ?", [$from]);
            $g = Db::one(
                "SELECT COUNT(*) AS n, COALESCE(SUM(g.v1), 0) AS s FROM game_events g JOIN ledger_entries l
                   ON l.user_id = g.user_id AND l.idem_key = g.dedupe_key AND l.reason = 'extraction'
                 WHERE g.type = 'extraction' AND l.created_at > ?", [$from]);
            $missing = (int) Db::val(
                "SELECT COUNT(*) FROM ledger_entries l LEFT JOIN game_events g
                   ON g.user_id = l.user_id AND g.dedupe_key = l.idem_key AND g.type = 'extraction'
                 WHERE l.reason = 'extraction' AND l.created_at > ? AND (g.id IS NULL OR g.v1 <> l.delta)", [$from]);
            $orphans = (int) Db::val(
                "SELECT COUNT(*) FROM game_events g LEFT JOIN ledger_entries l
                   ON l.user_id = g.user_id AND l.idem_key = g.dedupe_key AND l.reason = 'extraction'
                 WHERE g.type = 'extraction' AND g.occurred_at > ? AND l.id IS NULL", [$from]);
            $ok = $missing === 0 && $orphans === 0 && (int) $l['s'] === (int) $g['s'];
            printf("%s depuis %s : registre %d ecriture(s) / %d metal ; faits %d / %d metal ; sans fait %d ; fait sans ecriture %d\n",
                $ok ? 'OK' : 'ECART', $from, $l['n'], $l['s'], $g['n'], $g['s'], $missing, $orphans);
            exit($ok ? 0 : 1);
        default:
            fwrite(STDERR, "usage : cli_journal.php cutoff | verify\n");
            exit(2);
    }
} catch (Throwable $ex) {
    fwrite(STDERR, 'ERREUR ' . $ex::class . ' : ' . $ex->getMessage() . "\n");
    exit(2);
}
