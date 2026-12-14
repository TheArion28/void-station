<?php
declare(strict_types=1);

/**
 * Rapprochement du registre à la demande. Usage (sur web-vm-01 ou web-vm-02) :
 *   runuser -u vs-game -- php /var/www/voidstation.shendow.fr/app/cli_reconcile.php
 * Code de sortie 0 si aucune anomalie, 1 sinon. Le résultat est aussi enregistré (visible dans le HQ).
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

$r = \App\Game\Reconciliation::run();
echo strtoupper($r['status']) . ' anomalies=' . $r['anomalies'] . ' portefeuilles=' . $r['wallets'] . ' ecritures=' . $r['entries']
    . ($r['summary'] !== '' ? ' detail=' . $r['summary'] : '') . "\n";
exit($r['anomalies'] === 0 && $r['status'] === 'ok' ? 0 : 1);
