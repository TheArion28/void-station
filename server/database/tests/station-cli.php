<?php
declare(strict_types=1);

/**
 * Outil de test de la station (root, web-vm-01). Usage : php station-cli.php state|repair|extract|settle <uid>
 * 0.1b-8C : php station-cli.php calibrate <uid> <valeur>  |  php station-cli.php event_open <uid> manual|auto
 * La valeur est passee TELLE QUELLE avec son type : « 3 » -> entier, « 3.5 » -> decimal, « true » -> booleen, « s:3 » -> texte « 3 ».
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
use App\Game\LedgerException;
use App\Game\Station;

try {
    $arg = $argv[3] ?? null;
    if ($arg !== null) {
        $arg = match (true) {
            preg_match('/^-?\d+$/', $arg) === 1 => (int) $arg,
            is_numeric($arg) => (float) $arg,
            $arg === 'true' => true,
            $arg === 'false' => false,
            $arg === 'null' => null,
            str_starts_with($arg, 's:') => substr($arg, 2),
            default => $arg,
        };
    }
    $r = Station::run((int) ($argv[2] ?? 0), (string) ($argv[1] ?? ''), $arg);
    echo 'OK ' . json_encode($r, JSON_UNESCAPED_SLASHES) . "\n";
} catch (LedgerException | GameException $ex) {
    echo 'ERR ' . $ex->errorCode . "\n";
    exit(1);
} catch (Throwable $ex) {
    echo 'ERR exception ' . $ex::class . ': ' . $ex->getMessage() . "\n";
    exit(2);
}
