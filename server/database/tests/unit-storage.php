<?php
declare(strict_types=1);

/**
 * Tests unitaires des niveaux du stock (0.2-7), sans base de donnees.
 * Usage (n'importe quelle machine avec PHP) : php unit-storage.php   Code 0 si tout est OK, 1 sinon, 2 si la classe ne se charge pas.
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';

if (!class_exists(App\Game\StorageRules::class)) {
    fwrite(STDERR, "ARRET : la classe App\\Game\\StorageRules ne se charge pas\n");
    exit(2);
}
use App\Game\Rules;
use App\Game\StorageRules as S;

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

echo "=== Tests unitaires du stock (PHP " . PHP_VERSION . ")\n";

$check('capacites : 200 / 400 / 700 / 1000', [200, 400, 700, 1000], array_map([S::class, 'capacity'], [1, 2, 3, 4]));
$check('niveau 1 = ancienne capacite (200) : aucun joueur ne change a la migration', 200, S::capacity(1));
$check('niveau hors bornes (0, 5, -1) : capacite du niveau 1, jamais plus', [200, 200, 200], [S::capacity(0), S::capacity(5), S::capacity(-1)]);
$check('niveau maximal 4', 4, S::MAX_LEVEL);
$check('prochain niveau depuis 1', ['level' => 2, 'capacity' => 400, 'cost' => 150, 'seconds' => 1800], S::next(1));
$check('prochain niveau depuis 2', ['level' => 3, 'capacity' => 700, 'cost' => 350, 'seconds' => 7200], S::next(2));
$check('prochain niveau depuis 3', ['level' => 4, 'capacity' => 1000, 'cost' => 650, 'seconds' => 21600], S::next(3));
$check('aucun prochain niveau depuis 4 (ni depuis un niveau invalide)', [null, null, null], [S::next(4), S::next(0), S::next(9)]);
// Chaque agrandissement est payable avec le stock du niveau d'avant (sinon le joueur serait bloque a jamais)
$payable = true;
for ($l = 1; $l < S::MAX_LEVEL; $l++) {
    $payable = $payable && S::next($l)['cost'] <= S::capacity($l);
}
$check('chaque cout tient dans la capacite du niveau precedent', true, $payable);
$check('les capacites ne font que croitre', true, S::capacity(2) > S::capacity(1) && S::capacity(3) > S::capacity(2) && S::capacity(4) > S::capacity(3));
$check('cle du registre : stor:<joueur>:<niveau vise>', 'stor:42:3', S::key(42, 3));
$check('cle du registre : au moins 8 caracteres (piege gdis:91)', true, strlen(S::key(1, 2)) >= 8);
$check('cle conforme au motif des cles du journal', 1, preg_match('/^[A-Za-z0-9:_.-]{3,80}$/', S::key(123456789, 4)));
$check('niveau effectif : sans travaux', 2, S::effectiveLevel(2, null, null, 1000));
$check('niveau effectif : travaux pas finis', 2, S::effectiveLevel(2, 3, 1001, 1000));
$check('niveau effectif : travaux finis a la seconde pres', 3, S::effectiveLevel(2, 3, 1000, 1000));
$check('niveau effectif : travaux finis depuis longtemps', 3, S::effectiveLevel(2, 3, 10, 1000));
$check('un bloc d\'extraction tient dans la plus petite capacite', true, Rules::EXTRACT_BLOCK_UNITS <= S::capacity(1));

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
