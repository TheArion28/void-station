<?php
declare(strict_types=1);

/**
 * Outil de test des guildes (root, web-vm-01), profil du jeu. Sortie : « OK <json> » ou « ERR <code> » (code 1).
 *   php guild-cli.php create UID NOM MODE      (passe par la station : relais, registre)
 *   php guild-cli.php join|request UID GUILDE  |  invite UID PSEUDO  |  answer UID DEMANDE 1|0  |  cancel UID DEMANDE
 *   php guild-cli.php leave UID  |  kick|transfer UID CIBLE  |  role UID CIBLE officer|member  |  mode UID MODE  |  view UID
 *   php guild-cli.php emblem UID SYMBOLE COULEUR   (0.2-5 ; valeurs JSON : 3, "3", 3.0)
 * 0.2-6 (acces simultanes, recette navigateur) :
 *   php guild-cli.php donate UID MONTANT IDENTIFIANT   (passe par la station, comme POST /api/guild/donate)
 *   php guild-cli.php analyze|install UID  |  event_open GUILDE  |  dissolve_due  |  succeed_due
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');

use App\Game\GameException;
use App\Game\Guild;
use App\Game\GuildEvents;
use App\Game\GuildLife;
use App\Game\LedgerException;
use App\Game\Station;

$a = $argv;
$uid = (int) ($a[2] ?? 0);
try {
    $r = match ((string) ($a[1] ?? '')) {
        'create' => Station::run($uid, 'guild_create', ['name' => (string) ($a[3] ?? ''), 'mode' => (string) ($a[4] ?? '')])['guild_created'] ?? null,
        'join' => Guild::join($uid, (int) $a[3]),
        'request' => Guild::request($uid, (int) $a[3]),
        'invite' => Guild::invite($uid, (string) $a[3]),
        'answer' => Guild::answer($uid, (int) $a[3], ($a[4] ?? '') === '1'),
        'cancel' => Guild::cancel($uid, (int) $a[3]),
        'leave' => Guild::leave($uid),
        'kick' => Guild::kick($uid, (int) $a[3]),
        'transfer' => Guild::transfer($uid, (int) $a[3]),
        'role' => Guild::setRole($uid, (int) $a[3], (string) ($a[4] ?? '')),
        'mode' => Guild::setMode($uid, (string) $a[3]),
        'view' => Guild::view($uid),
        'expire' => Guild::expire(),
        // 0.2-5 : symbole et couleur en JSON (3, "3", 3.0...) pour essayer aussi les types refuses
        'emblem' => Guild::setEmblem($uid, json_decode((string) ($a[3] ?? 'null')), json_decode((string) ($a[4] ?? 'null'))),
        // 0.2-6 : le don passe par Station::run, exactement comme la route HTTP (verrou de la station, extraction inscrite d'abord)
        'donate' => Station::run($uid, 'guild_donate', ['amount' => (int) ($a[3] ?? 0), 'id' => (string) ($a[4] ?? '')])['donation'] ?? null,
        'analyze' => GuildEvents::analyze($uid),
        'install' => GuildEvents::install($uid),
        'event_open' => GuildEvents::openOne($uid, 'manual'), // ici, UID est le numero de la GUILDE
        'dissolve_due' => GuildLife::dissolveDue(),
        'succeed_due' => GuildLife::succeedDue(),
        default => throw new RuntimeException('commande inconnue'),
    };
    echo 'OK ' . json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} catch (LedgerException | GameException $ex) {
    echo 'ERR ' . $ex->errorCode . "\n";
    exit(1);
} catch (Throwable $ex) {
    echo 'ERR ' . $ex::class . ' ' . $ex->getMessage() . "\n";
    exit(1);
}
