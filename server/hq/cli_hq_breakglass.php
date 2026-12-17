<?php
declare(strict_types=1);

/**
 * Compte de secours du HQ (DEC-055) : SEUL moyen de le gérer. Voir docs/COMPTE-DE-SECOURS.md.
 * A lancer en root sur web-vm-01, toujours sous le compte du HQ :
 *
 *   runuser -u vs-hq -- php /var/www/voidstation.shendow.fr/hq/cli_hq_breakglass.php status
 *   runuser -u vs-hq -- php .../hq/cli_hq_breakglass.php create            (une seule fois ; affiche l'enveloppe)
 *   runuser -u vs-hq -- php .../hq/cli_hq_breakglass.php open 30 Motif de l'ouverture, au moins 10 caracteres
 *   runuser -u vs-hq -- php .../hq/cli_hq_breakglass.php close
 *   runuser -u vs-hq -- php .../hq/cli_hq_breakglass.php rotate            (nouvelle enveloppe, obligatoire apres chaque ouverture)
 *
 * Codes de sortie : 0 fait, 1 refuse (raison affichee), 2 usage ou erreur technique.
 * L'enveloppe (mot de passe et codes) n'est affichee qu'une fois, sur la sortie standard, et n'est ecrite nulle part :
 * ne pas rediriger la sortie vers un fichier.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', dirname(__DIR__));
define('APP_PROFILE', 'hq');
define('LOG_CHANNEL', 'hq');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/hq/.env');

use Hq\Security\Breakglass;
use Hq\Security\HqException;

const BG_REFUS = [
    'bg_exists' => 'le compte de secours existe deja : utiliser "rotate" pour une nouvelle enveloppe',
    'bg_missing' => 'aucun compte de secours : lancer "create" d\'abord',
    'bg_minutes' => 'duree invalide : un nombre entier de minutes, de ' . Breakglass::MIN_MINUTES . ' a ' . Breakglass::MAX_MINUTES,
    'bg_reason' => 'motif obligatoire, au moins ' . Breakglass::MIN_REASON . ' caracteres',
    'bg_already_open' => 'une fenetre est deja ouverte',
    'bg_rotation_required' => 'le scelle a deja servi : lancer "rotate" (nouvelle enveloppe) avant une nouvelle ouverture',
    'bg_tampered' => 'scelle altere (modification de la base hors procedure) : ouverture refusee et alerte deposee ; verifier, puis "rotate"',
    'bg_not_open' => 'aucune fenetre ouverte',
    'bg_is_open' => 'une fenetre est ouverte : la fermer ("close") avant la rotation',
];

function bg_envelope(array $e): void
{
    echo "=== ENVELOPPE DU COMPTE DE SECOURS (generation {$e['generation']}) : A IMPRIMER, PUIS A RANGER HORS LIGNE ===\n";
    echo "Identifiant  : {$e['username']}\n";
    echo "Mot de passe : {$e['password']}\n";
    echo "Codes de secours (un code par connexion ET par ressaisie ; chacun ne sert qu'une fois) :\n";
    foreach ($e['codes'] as $i => $c) {
        printf("  %02d. %s\n", $i + 1, rtrim(chunk_split($c, 4, '-'), '-'));
    }
    echo "=== Affiche une seule fois. Ni journalise, ni stocke en clair. Detruire toute enveloppe precedente. ===\n";
}

function bg_status(): int
{
    $s = Breakglass::summary();
    if ($s === null) {
        echo "etat           : absent (lancer \"create\")\n";
        return 0;
    }
    $v = static fn (mixed $x): string => $x === null || $x === '' ? '-' : (string) $x;
    printf("etat           : %s\n", $s['state'] . ($s['live'] ? ' (encore ' . (int) ceil($s['remaining'] / 60) . ' min)' : ''));
    printf("generation     : %d\n", $s['generation']);
    printf("scelle le      : %s UTC\n", $s['sealed_at']);
    printf("ouvert le      : %s\n", $v($s['opened_at']));
    printf("expire le      : %s\n", $v($s['expires_at']));
    printf("ferme le       : %s\n", $v($s['closed_at']));
    printf("cause          : %s\n", $v($s['close_cause']));
    printf("motif          : %s\n", $v($s['open_reason']));
    printf("compte         : %s\n", $s['staff_status']);
    printf("codes restants : %d\n", $s['codes_left']);
    printf("anomalies      : %s\n", $s['anomalies'] === [] ? 'aucune' : implode(',', $s['anomalies']));
    return $s['anomalies'] === [] ? 0 : 1;
}

$cmd = (string) ($argv[1] ?? '');
try {
    switch ($cmd) {
        case 'status':
            exit(bg_status());
        case 'create':
            bg_envelope(Breakglass::create());
            echo "OK compte de secours cree et scelle.\n";
            exit(0);
        case 'open':
            $raw = (string) ($argv[2] ?? '');
            if (preg_match('/^\d{1,3}$/', $raw) !== 1) {
                throw new HqException('bg_minutes');
            }
            $r = Breakglass::open((int) $raw, implode(' ', array_slice($argv, 3)));
            echo 'OK ouvert jusqu\'a ' . substr($r['expires_at'], 0, 16) . " UTC (generation {$r['generation']}). Fermeture automatique, ou \"close\".\n";
            exit(0);
        case 'close':
            Breakglass::close();
            echo "OK ferme. Lancer \"rotate\" avant toute nouvelle ouverture.\n";
            exit(0);
        case 'rotate':
            $e = Breakglass::rotate();
            bg_envelope($e);
            echo 'OK nouvelle enveloppe, generation ' . $e['generation'] . '.'
                . ($e['anomalies'] === [] ? '' : ' ATTENTION : anomalies constatees avant rotation : ' . implode(',', $e['anomalies']) . '.') . "\n";
            exit(0);
        default:
            fwrite(STDERR, "usage : cli_hq_breakglass.php status | create | open MINUTES MOTIF... | close | rotate\n");
            exit(2);
    }
} catch (HqException $ex) {
    fwrite(STDERR, 'REFUSE ' . $ex->errorCode . ' : ' . (BG_REFUS[$ex->errorCode] ?? $ex->errorCode) . "\n");
    exit(1);
} catch (Throwable $ex) {
    fwrite(STDERR, 'ERREUR ' . $ex::class . ' : ' . $ex->getMessage() . "\n");
    exit(2);
}
