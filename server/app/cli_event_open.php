<?php
declare(strict_types=1);

/**
 * Evenement d'instabilite energetique (0.1b-8C), sous le compte du jeu, en root sur web-vm-01 :
 *   runuser -u vs-game -- php /var/www/voidstation.shendow.fr/app/cli_event_open.php PSEUDO          ouvre un evenement (a la main)
 *   runuser -u vs-game -- php /var/www/voidstation.shendow.fr/app/cli_event_open.php PSEUDO status   etat (SANS la cible cachee)
 * Seule porte d'ouverture manuelle : ni le HQ ni le client ne peuvent declencher ou resoudre un evenement. L'ouverture passe par
 * Station::run (verrou de la station) comme tout le reste. Un evenement dure 24 h ; il n'y en a qu'un d'ouvert a la fois par joueur.
 * L'ouverture AUTOMATIQUE (cron) est desactivee par defaut : EVENTS_AUTO=1 dans config/game/.env pour l'activer.
 * Code de sortie : 0 succes, 1 refus (joueur inconnu, evenement deja ouvert), 2 erreur.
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
use App\Game\GameException;
use App\Game\Instability;
use App\Game\Station;

$name = (string) ($argv[1] ?? '');
$mode = (string) ($argv[2] ?? 'open');
if ($name === '' || !in_array($mode, ['open', 'status'], true) || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $name) !== 1) {
    fwrite(STDERR, "usage : cli_event_open.php PSEUDO [status]\n");
    exit(2);
}
try {
    $uid = Db::val("SELECT id FROM users WHERE username = ? AND status = 'active'", [$name]);
    if ($uid === null) {
        echo "REFUS joueur inconnu ou inactif : $name\n";
        exit(1);
    }
    $uid = (int) $uid;
    if ($mode === 'open') {
        Station::run($uid, 'event_open', 'manual');
    } else {
        Station::run($uid, 'state'); // regle d'abord : un delai depasse est constate
    }
    $v = Instability::view($uid);
    if ($v === null) {
        echo "OK aucun evenement en cours pour $name\n";
        exit(0);
    }
    printf(
        "OK %s : evenement n%d %s, essais %d/%d, %s%s\n",
        $mode === 'open' ? 'ouvert' : 'etat', $v['id'], $v['status'], $v['attempts_used'], $v['attempts_max'],
        $v['status'] === 'open' ? 'fin dans ' . $v['ends_in'] . ' s' : 'clos (' . $v['outcome'] . ')',
        $v['effect_pending'] ? ', effet en attente (panne en cours)' : ''
    );
    exit(0);
} catch (GameException $ex) {
    echo 'REFUS ' . $ex->errorCode . "\n";
    exit(1);
} catch (Throwable $ex) {
    fwrite(STDERR, 'ERREUR ' . $ex::class . ' : ' . $ex->getMessage() . "\n");
    exit(2);
}
