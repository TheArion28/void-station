<?php
declare(strict_types=1);

/**
 * Outil de test du blocage automatique (root, web-vm-01). Il joue le profil du jeu avec une adresse choisie (REMOTE_ADDR simulee).
 *   php ban-cli.php events IP N [type] [LISTE]   ecrit N evenements de securite pour IP (via SecurityLog::record, donc avec le blocage)
 *                                        (LISTE : valeur de BAN_ALLOW simulee pour cet essai) affiche « OK bloque=oui|non » (blocage actif apres le dernier evenement)
 *   php ban-cli.php left IP              secondes restantes du blocage actif (OK 3600) ou « OK aucun »
 *   php ban-cli.php purge                lance AccountPurge::run() ; affiche « OK N » (comptes supprimes)
 * Sortie en erreur : « ERR message », code 1. N'ecrit rien d'autre que ce qu'un visiteur ferait.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');

use App\Game\AccountPurge;
use App\Security\IpBan;
use App\Security\SecurityLog;

try {
    $cmd = (string) ($argv[1] ?? '');
    if ($cmd === 'purge') {
        echo 'OK ' . AccountPurge::run() . "\n";
        exit(0);
    }
    $_SERVER['REMOTE_ADDR'] = (string) ($argv[2] ?? '');
    $bin = @inet_pton($_SERVER['REMOTE_ADDR']);
    if ($bin === false) {
        throw new RuntimeException('adresse invalide');
    }
    if ($cmd === 'events') {
        $n = (int) ($argv[3] ?? 0);
        $type = (string) ($argv[4] ?? 'login_fail');
        if (isset($argv[5])) {
            $tmp = tempnam(sys_get_temp_dir(), 'banallow');
            file_put_contents($tmp, 'BAN_ALLOW=' . $argv[5] . "\n");
            \App\Core\Config::load($tmp);
            unlink($tmp);
        }
        for ($i = 0; $i < $n; $i++) {
            SecurityLog::record($type, 1);
        }
        echo 'OK bloque=' . (IpBan::secondsLeft($bin) !== null ? 'oui' : 'non') . "\n";
    } elseif ($cmd === 'left') {
        $s = IpBan::secondsLeft($bin);
        echo $s === null ? "OK aucun\n" : "OK $s\n";
    } else {
        throw new RuntimeException('commande inconnue');
    }
} catch (Throwable $ex) {
    echo 'ERR ' . $ex->getMessage() . "\n";
    exit(1);
}
