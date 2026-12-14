<?php
declare(strict_types=1);

/**
 * Tests unitaires de l'inscription de l'extraction par blocs (DEC-047), sans base de donnees.
 * Usage (n'importe quelle machine avec PHP 8.4) : php unit-station.php
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';

use App\Game\Rules;

$ok = 0;
$ko = 0;
$check = function (string $label, mixed $expected, mixed $got) use (&$ok, &$ko): void {
    if ($expected === $got) {
        $ok++;
        echo "OK     $label\n";
    } else {
        $ko++;
        echo "ECHEC  $label (attendu : " . var_export($expected, true) . ' ; obtenu : ' . var_export($got, true) . ")\n";
    }
};

echo "=== Tests unitaires de la station (PHP " . PHP_VERSION . ")\n";

// Coherence des constantes
$check('Cadence : unites par minute x secondes par unite = 60', 60, Rules::EXTRACT_RATE_PER_MIN * Rules::EXTRACT_SECONDS_PER_UNIT);
$check('Un bloc = 10 minutes de production', 600, Rules::EXTRACT_BLOCK_UNITS * Rules::EXTRACT_SECONDS_PER_UNIT);
$check('Au plus 144 inscriptions par jour pour un onglet resté ouvert (contre ~2 880 avant)', true, intdiv(86400, Rules::EXTRACT_BLOCK_UNITS * Rules::EXTRACT_SECONDS_PER_UNIT) <= 144);
$check('Un bloc ne depasse pas la capacite de stockage par defaut (200)', true, Rules::EXTRACT_BLOCK_UNITS <= 200);

// Lecture simple (state) : (action, unites dues, place restante) -> faut-il inscrire ?
$cases = [
    ['state', 0, 100, false, 'rien de du'],
    ['state', 1, 100, false, '1 unite due'],
    ['state', 3, 180, false, '3 unites dues'],
    ['state', 19, 180, false, 'un bloc moins une unite'],
    ['state', 20, 180, true, 'un bloc complet'],
    ['state', 21, 180, true, 'plus d\'un bloc'],
    ['state', 2880, 180, true, 'retour apres 24 h'],
    ['state', 4, 5, false, 'reste de la place apres l\'extraction due'],
    ['state', 5, 5, true, 'l\'extraction due remplit exactement le stock'],
    ['state', 6, 5, true, 'l\'extraction due depasse la place restante'],
    ['state', 1, 0, true, 'stock deja plein : on inscrit pour faire repartir l\'extracteur de maintenant'],
    ['state', 19, 19, true, 'bloc non atteint mais stock rempli'],
];
foreach ($cases as [$action, $units, $room, $expected, $label]) {
    $check("state, $units due, place $room : $label", $expected, Rules::mustBook($action, $units, $room));
}

// Toute action inscrit des qu'il y a quelque chose de du
foreach (['repair', 'extract', 'settle'] as $action) {
    $check("$action, 3 unites dues : inscrit", true, Rules::mustBook($action, 3, 180));
    $check("$action, rien de du : n'inscrit pas", false, Rules::mustBook($action, 0, 180));
}
$check('Unites negatives (horloge en arriere) : jamais inscrit', false, Rules::mustBook('settle', -5, 180));

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
