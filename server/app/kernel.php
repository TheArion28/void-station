<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\Logger;
use App\Core\Req;
use App\Core\Router;
use App\Core\Session;
use App\Security\Headers;

// Secrets hors webroot, un fichier par profil (le pool du jeu ne lira pas celui du HQ)
Config::load(BASE_PATH . '/config/' . APP_PROFILE . '/.env');

set_exception_handler(static function (Throwable $ex): void {
    Logger::error('exception', [
        'profile' => APP_PROFILE, 'type' => $ex::class, 'msg' => $ex->getMessage(),
        'at' => basename($ex->getFile()) . ':' . $ex->getLine(),
    ]);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo 'Erreur serveur';
});

Headers::send(APP_PROFILE);

// Sonde technique : sans session ni base
if (Req::path() === '/health') {
    json_out(['status' => 'ok', 'profile' => APP_PROFILE]);
}

// Adresse bloquée (blocage automatique, 0.1b-10) : refus immédiat, avant toute session. Pas d'événement écrit : un flot de requêtes
// refusées ne remplit pas la table. La sonde /health, plus haut, reste joignable.
$banLeft = \App\Security\IpBan::secondsLeft(ip_bin());
if ($banLeft !== null) {
    http_response_code(403);
    header('Retry-After: ' . $banLeft);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Acces temporairement bloque';
    exit;
}

// Identifiant de corrélation : répété dans la réponse et dans chaque entrée d'audit de la requête
if (APP_PROFILE === 'hq') {
    header('X-Request-Id: ' . \Hq\Security\Audit::requestId());
}

// Session « lazy » : on reprend une session valide, on n'en crée jamais ici
Session::resume(APP_PROFILE);
require BASE_PATH . (APP_PROFILE === 'hq' ? '/hq/routes.php' : '/app/routes.php');
Router::dispatch();
