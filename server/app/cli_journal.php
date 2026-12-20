<?php
declare(strict_types=1);

/**
 * Journal du joueur (0.1b-8B), sous le compte du jeu, en root sur web-vm-01 :
 *   runuser -u vs-game -- php /var/www/voidstation.shendow.fr/app/cli_journal.php cutoff   (une fois, APRES le deploiement du code)
 *   runuser -u vs-game -- php /var/www/voidstation.shendow.fr/app/cli_journal.php verify   (a tout moment)
 * cutoff : pose la date de coupure (une seule fois ; la relancer affiche la date deja posee). Sans retro-remplissage, la
 *          regle « somme des faits d'extraction = somme du registre » ne vaut que pour les ecritures POSTERIEURES.
 * verify : chaque ecriture d'extraction du registre posterieure a la coupure (et de moins de 85 jours, les faits etant purges
 *          a 90) a exactement un fait de meme cle et de meme montant, et inversement. Depuis 0.1b-8C, meme exigence pour les
 *          essais de calibration et les primes d'evenement, et chaque evenement clos a son fait de fin.
 *          Code 0 si conforme, 1 sinon, 2 erreur.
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
            // 0.1b-8C : essais de calibration (debit, cle « calib:<evenement>:<n> » = cle du registre), primes de reussite
            // (cle « evbonus:<evenement> » = valeur v1 du fait « event_effect »), fin de chaque evenement clos.
            $calMissing = (int) Db::val(
                "SELECT COUNT(*) FROM ledger_entries l LEFT JOIN game_events g
                   ON g.user_id = l.user_id AND g.dedupe_key = l.idem_key AND g.type = 'calibration'
                 WHERE l.reason = 'calibration' AND l.created_at > ? AND (g.id IS NULL OR g.v4 <> -l.delta)", [$from]);
            $calOrphans = (int) Db::val(
                "SELECT COUNT(*) FROM game_events g LEFT JOIN ledger_entries l
                   ON l.user_id = g.user_id AND l.idem_key = g.dedupe_key AND l.reason = 'calibration'
                 WHERE g.type = 'calibration' AND g.occurred_at > ? AND l.id IS NULL", [$from]);
            $bonusMissing = (int) Db::val(
                "SELECT COUNT(*) FROM ledger_entries l LEFT JOIN game_events g
                   ON g.user_id = l.user_id AND g.type = 'event_effect' AND l.idem_key = CONCAT('evbonus:', g.v1) AND g.v3 = l.delta
                 WHERE l.reason = 'event_bonus' AND l.created_at > ? AND g.id IS NULL", [$from]);
            $bonusOrphans = (int) Db::val(
                "SELECT COUNT(*) FROM game_events g LEFT JOIN ledger_entries l
                   ON l.user_id = g.user_id AND l.idem_key = CONCAT('evbonus:', g.v1) AND l.reason = 'event_bonus'
                 WHERE g.type = 'event_effect' AND g.v3 > 0 AND g.occurred_at > ? AND l.id IS NULL", [$from]);
            $endMissing = (int) Db::val(
                "SELECT COUNT(*) FROM station_events e LEFT JOIN game_events g
                   ON g.user_id = e.user_id AND g.dedupe_key = CONCAT('event:', e.id, ':end')
                 WHERE e.status <> 'open' AND e.closed_at > ? AND g.id IS NULL", [$from]);
            // 0.2-1 : chaque debit « guild_create » a sa guilde (meme createur, meme montant), et chaque guilde payante son debit unique.
            // Sans borne de date : la table des guildes est nouvelle et rien n'en est purge.
            $guildNoRow = (int) Db::val(
                "SELECT COUNT(*) FROM ledger_entries l LEFT JOIN guilds g
                   ON l.ref_type = 'guild' AND g.id = l.ref_id AND g.created_by = l.user_id AND g.create_cost = -l.delta
                 WHERE l.reason = 'guild_create' AND g.id IS NULL");
            $guildNoDebit = (int) Db::val(
                "SELECT COUNT(*) FROM guilds g WHERE g.create_cost > 0 AND (SELECT COUNT(*) FROM ledger_entries l
                   WHERE l.reason = 'guild_create' AND l.ref_type = 'guild' AND l.ref_id = g.id AND l.user_id = g.created_by) <> 1");
            // 0.2-2 : chaque don debite au joueur a son credit de meme cle et de meme montant au registre de la guilde, et inversement ;
            // chaque registre de guilde est integre (chaine signee, soldes). Sans borne de date : ces tables ne sont jamais purgees.
            $donNoCredit = (int) Db::val(
                "SELECT COUNT(*) FROM ledger_entries l LEFT JOIN guild_ledger_entries e
                   ON e.idem_key = l.idem_key AND e.guild_id = l.ref_id AND e.actor_id = l.user_id AND e.delta = -l.delta AND e.reason = 'donation'
                 WHERE l.reason = 'guild_donation' AND e.id IS NULL");
            $creditNoDon = (int) Db::val(
                "SELECT COUNT(*) FROM guild_ledger_entries e LEFT JOIN ledger_entries l
                   ON l.idem_key = e.idem_key AND l.user_id = e.actor_id AND l.reason = 'guild_donation' AND l.delta = -e.delta
                 WHERE e.reason = 'donation' AND l.id IS NULL");
            $gl = \App\Game\GuildLedger::verifyAll();
            // 0.2-3 : chaque installation du reacteur a consomme exactement l'objectif fige d'un evenement reussi, une seule fois
            $instNoEvent = (int) Db::val(
                "SELECT COUNT(*) FROM guild_ledger_entries l LEFT JOIN guild_events e
                   ON l.idem_key = CONCAT('greactor:', e.id) AND e.guild_id = l.guild_id AND e.status = 'succeeded' AND l.delta = -CAST(e.metal_target AS SIGNED)
                 WHERE l.reason = 'reactor_install' AND e.id IS NULL");
            $eventNoInst = (int) Db::val(
                "SELECT COUNT(*) FROM guild_events e WHERE e.status = 'succeeded' AND (SELECT COUNT(*) FROM guild_ledger_entries l
                   WHERE l.reason = 'reactor_install' AND l.guild_id = e.guild_id AND l.idem_key = CONCAT('greactor:', e.id)) <> 1");
            // 0.2-5 : chaque part versee a un joueur vient d'une guilde dissoute dont le stock a ete vide (cle « gdis:<guilde>:guild »),
            // sous la cle « gdis:<guilde>:<joueur> », et le total verse ne depasse jamais le stock vide.
            $shareNoDiss = (int) Db::val(
                "SELECT COUNT(*) FROM ledger_entries l LEFT JOIN guilds g ON l.ref_type = 'guild' AND g.id = l.ref_id AND g.status = 'dissolved'
                   LEFT JOIN guild_ledger_entries e ON e.guild_id = g.id AND e.reason = 'dissolution' AND e.idem_key = CONCAT('gdis:', g.id, ':guild')
                 WHERE l.reason = 'guild_dissolve_share' AND (e.id IS NULL OR l.idem_key <> CONCAT('gdis:', g.id, ':', l.user_id) OR l.delta <= 0)");
            $shareOver = (int) Db::val(
                "SELECT COUNT(*) FROM guild_ledger_entries e WHERE e.reason = 'dissolution' AND (SELECT COALESCE(SUM(l.delta), 0) FROM ledger_entries l
                   WHERE l.reason = 'guild_dissolve_share' AND l.ref_type = 'guild' AND l.ref_id = e.guild_id) > -e.delta");
            // 0.2-7 : chaque agrandissement paye (cle « stor:<joueur>:<niveau> », montant du niveau) correspond a un niveau atteint ou
            // en travaux, et chaque station au-dessus du niveau 1 (ou en travaux) a exactement ses debits. Sans borne de date.
            $costCase = 'CASE CAST(SUBSTRING_INDEX(l.idem_key, \':\', -1) AS UNSIGNED)';
            foreach (\App\Game\StorageRules::UPGRADE as $lvl => [$cost]) {
                $costCase .= ' WHEN ' . (int) $lvl . ' THEN ' . (int) $cost;
            }
            $costCase .= ' ELSE -1 END';
            $storBad = (int) Db::val(
                "SELECT COUNT(*) FROM ledger_entries l LEFT JOIN stations s ON s.user_id = l.user_id
                 WHERE l.reason = 'storage_upgrade' AND (s.user_id IS NULL OR l.idem_key NOT REGEXP CONCAT('^stor:', l.user_id, ':[2-9]$')
                   OR -l.delta <> $costCase
                   OR GREATEST(s.storage_level, IFNULL(s.storage_target, 0)) < CAST(SUBSTRING_INDEX(l.idem_key, ':', -1) AS UNSIGNED))");
            $storUnpaid = (int) Db::val(
                "SELECT COUNT(*) FROM stations s WHERE s.storage_level - 1 + (s.storage_target IS NOT NULL) <>
                   (SELECT COUNT(*) FROM ledger_entries l WHERE l.user_id = s.user_id AND l.reason = 'storage_upgrade')");
            $ok = $storBad === 0 && $storUnpaid === 0 && $missing === 0 && $orphans === 0 && (int) $l['s'] === (int) $g['s']
                && $calMissing === 0 && $calOrphans === 0 && $bonusMissing === 0 && $bonusOrphans === 0 && $endMissing === 0
                && $guildNoRow === 0 && $guildNoDebit === 0 && $donNoCredit === 0 && $creditNoDon === 0 && $gl['bad'] === 0 && $instNoEvent === 0 && $eventNoInst === 0
                && $shareNoDiss === 0 && $shareOver === 0;
            printf("%s depuis %s : registre %d ecriture(s) / %d metal ; faits %d / %d metal ; sans fait %d ; fait sans ecriture %d ; calibrations sans fait %d, fait sans ecriture %d ; primes sans fait %d, fait sans ecriture %d ; evenements clos sans fait de fin %d ; guildes : debit sans guilde %d, guilde sans debit %d ; dons sans credit %d, credit sans don %d ; registres de guilde %d dont %d en ecart ; installations sans evenement %d, evenement reussi sans installation %d ; parts de dissolution sans guilde videe %d, guildes ayant verse plus que leur stock %d ; agrandissements du stock incoherents %d, stations au niveau non paye %d\n",
                $ok ? 'OK' : 'ECART', $from, $l['n'], $l['s'], $g['n'], $g['s'], $missing, $orphans,
                $calMissing, $calOrphans, $bonusMissing, $bonusOrphans, $endMissing, $guildNoRow, $guildNoDebit, $donNoCredit, $creditNoDon, $gl['guilds'], $gl['bad'], $instNoEvent, $eventNoInst, $shareNoDiss, $shareOver, $storBad, $storUnpaid);
            exit($ok ? 0 : 1);
        default:
            fwrite(STDERR, "usage : cli_journal.php cutoff | verify\n");
            exit(2);
    }
} catch (Throwable $ex) {
    fwrite(STDERR, 'ERREUR ' . $ex::class . ' : ' . $ex->getMessage() . "\n");
    exit(2);
}
