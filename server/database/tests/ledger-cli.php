<?php
declare(strict_types=1);

/**
 * Outil de test du registre, en ligne de commande (root, web-vm-01). Ne sert qu'aux scripts de test.
 * Usage : php ledger-cli.php balance|open|verify <uid>   ou   php ledger-cli.php apply <uid> <delta> <motif> <cle>
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');

use App\Game\Ledger;
use App\Game\LedgerException;

$cmd = (string) ($argv[1] ?? '');
$uid = (int) ($argv[2] ?? 0);

try {
    switch ($cmd) {
        case 'balance':
            echo 'OK ' . json_encode(['balance' => Ledger::balance($uid)]) . "\n";
            break;
        case 'open':
            echo 'OK ' . json_encode(['balance' => Ledger::openAccount($uid)]) . "\n";
            break;
        case 'apply':
            $r = Ledger::apply($uid, (int) ($argv[3] ?? 0), (string) ($argv[4] ?? ''), (string) ($argv[5] ?? ''), 'test', 'cli');
            echo 'OK ' . json_encode($r) . "\n";
            break;
        case 'verify':
            $errors = Ledger::verify($uid);
            echo $errors === [] ? "CLEAN\n" : 'ISSUES ' . implode(',', $errors) . "\n";
            break;
        default:
            echo "ERR commande_inconnue\n";
            exit(2);
    }
} catch (LedgerException $ex) {
    echo 'ERR ' . $ex->errorCode . "\n";
    exit(1);
} catch (Throwable $ex) {
    echo 'ERR exception ' . $ex::class . ': ' . $ex->getMessage() . "\n";
    exit(2);
}
