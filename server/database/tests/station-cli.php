<?php
declare(strict_types=1);

/** Outil de test de la station (root, web-vm-01). Usage : php station-cli.php state|repair|extract <uid> */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');

use App\Game\GameException;
use App\Game\LedgerException;
use App\Game\Station;

try {
    $r = Station::run((int) ($argv[2] ?? 0), (string) ($argv[1] ?? ''));
    echo 'OK ' . json_encode($r, JSON_UNESCAPED_SLASHES) . "\n";
} catch (LedgerException | GameException $ex) {
    echo 'ERR ' . $ex->errorCode . "\n";
    exit(1);
} catch (Throwable $ex) {
    echo 'ERR exception ' . $ex::class . ': ' . $ex->getMessage() . "\n";
    exit(2);
}
