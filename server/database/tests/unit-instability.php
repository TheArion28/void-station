<?php
declare(strict_types=1);

/**
 * Tests unitaires des regles de l'evenement d'instabilite (0.1b-8C), sans base de donnees.
 * Usage (n'importe quelle machine avec PHP 8.4) : php unit-instability.php
 * Arret net (code 2) si la classe ne se charge pas : un test qui ne charge rien ne doit jamais « passer ».
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';

if (!class_exists(App\Game\InstabilityRules::class)) {
    fwrite(STDERR, "ARRET : App\\Game\\InstabilityRules ne se charge pas\n");
    exit(2);
}

use App\Game\EnergyModel;
use App\Game\InstabilityRules as R;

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

echo "=== Tests unitaires de l'evenement d'instabilite (PHP " . PHP_VERSION . ")\n";

// Constantes fixees par la specification (etat 8B, section 5)
$check('duree : 24 h', 86400, R::DURATION);
$check('cible entre 1 et 7', [1, 7], [R::TARGET_MIN, R::TARGET_MAX]);
$check('3 essais a 5 metal chacun', [3, 5], [R::ATTEMPTS, R::ATTEMPT_COST]);
$check('prime de reussite : 10 metal', 10, R::BONUS);
$check('ouverture automatique : extracteur lance depuis 2 h au moins, un evenement par semaine', [7200, 604800], [R::AUTO_MIN_RUNNING, R::AUTO_INTERVAL]);
$check('la batterie pleine du modele d\'energie est 1800', 1800, EnergyModel::BATTERY_CAPACITY);

// Validation de la valeur envoyee par le client : entier strict de 1 a 7, rien d'autre
foreach ([1, 2, 3, 4, 5, 6, 7] as $v) {
    $check("valeur $v : valide", true, R::validValue($v));
}
$invalid = [
    '0 (entier)' => 0, '8' => 8, '-1' => -1, '100' => 100, 'PHP_INT_MAX' => PHP_INT_MAX,
    'texte "3"' => '3', 'texte "abc"' => 'abc', 'texte vide' => '', 'decimal 3.5' => 3.5, 'decimal 3.0' => 3.0,
    'vrai' => true, 'faux' => false, 'null' => null, 'liste' => [3], 'objet' => new stdClass(),
];
foreach ($invalid as $label => $v) {
    $check("valeur $label : refusee", false, R::validValue($v));
}

// Indices : la comparaison est faite par le serveur
foreach ([1, 2, 3, 4, 5, 6, 7] as $t) {
    foreach ([1, 2, 3, 4, 5, 6, 7] as $v) {
        $exp = $v === $t ? 'ok' : ($v < $t ? 'low' : 'high');
        if (R::hint($v, $t) !== $exp) {
            $check("indice (essai $v, cible $t)", $exp, R::hint($v, $t));
        }
    }
}
$check('indice : 49 couples (essai, cible) tous exacts', true, (function () {
    for ($t = 1; $t <= 7; $t++) {
        for ($v = 1; $v <= 7; $v++) {
            $exp = $v === $t ? 'ok' : ($v < $t ? 'low' : 'high');
            if (R::hint($v, $t) !== $exp) {
                return false;
            }
        }
    }
    return true;
})());
$check('codes d\'indice du journal : low=1, high=2, ok=3 (et retour)', [1, 2, 3, 'low', 'high', 'ok', null, 0], [
    R::hintCode('low'), R::hintCode('high'), R::hintCode('ok'), R::hintFromCode(1), R::hintFromCode(2), R::hintFromCode(3), R::hintFromCode(9), R::hintCode('?'),
]);

// Fermeture : reussite sur « ok », echec au 3e essai rate, sinon ouvert
$check('1er essai juste : reussite', ['closed' => true, 'outcome' => 'success'], R::after(1, 'ok'));
$check('3e essai juste : reussite', ['closed' => true, 'outcome' => 'success'], R::after(3, 'ok'));
$check('1er essai rate : reste ouvert', ['closed' => false, 'outcome' => null], R::after(1, 'low'));
$check('2e essai rate : reste ouvert', ['closed' => false, 'outcome' => null], R::after(2, 'high'));
$check('3e essai rate : echec (essais epuises)', ['closed' => true, 'outcome' => 'attempts'], R::after(3, 'low'));

// Prime : plafonnee a la place restante du stockage, jamais negative
$cases = [[0, 200, 10], [190, 200, 10], [195, 200, 5], [198, 200, 2], [200, 200, 0], [205, 200, 0], [100, 200, 10]];
foreach ($cases as [$bal, $cap, $exp]) {
    $check("prime : solde $bal, capacite $cap -> $exp", $exp, R::bonus($bal, $cap));
}

// Effet sur la batterie
$check('effet « reussite » : batterie pleine (1800)', 1800, R::batteryAfter('success'));
$check('effet « echec » : batterie videe (0)', 0, R::batteryAfter('failure'));

// Dichotomie : gagne pour LES 7 cibles, en 3 essais au plus (la bonne strategie ne perd jamais)
$maxTries = 0;
$allWin = true;
$byTarget = [];
for ($t = 1; $t <= 7; $t++) {
    $history = [];
    $won = false;
    for ($n = 1; $n <= R::ATTEMPTS; $n++) {
        $g = R::bisect($history);
        $h = R::hint($g, $t);
        $history[] = [$g, $h];
        if ($h === 'ok') {
            $won = true;
            $maxTries = max($maxTries, $n);
            $byTarget[$t] = $n;
            break;
        }
    }
    $allWin = $allWin && $won;
}
$check('dichotomie : les 7 cibles sont trouvees', true, $allWin);
$check('dichotomie : 3 essais au plus', 3, $maxTries);
$check('dichotomie : essais necessaires par cible (1 : 3, 2 : 2, 3 : 3, 4 : 1, 5 : 3, 6 : 2, 7 : 3)', [1 => 3, 2 => 2, 3 => 3, 4 => 1, 5 => 3, 6 => 2, 7 => 3], $byTarget);
$check('dichotomie : cout total en metal sur les 7 cibles = 5 x 17 essais', 85, array_sum($byTarget) * 5);

// Au hasard (sans les indices) : probabilite exacte de trouver la cible en 3 essais = 1 - (6/7)^3 = 127/343 (~37 %)
$hit = 0;
$total = 0;
for ($a = 1; $a <= 7; $a++) {
    for ($b = 1; $b <= 7; $b++) {
        for ($c = 1; $c <= 7; $c++) {
            $total++;
            if (in_array(4, [$a, $b, $c], true)) {
                $hit++;
            }
        }
    }
}
$check('au hasard : 127 suites gagnantes sur 343 (~37 %)', [127, 343], [$hit, $total]);

// Tirage de la cible : toujours entre 1 et 7, et les 7 valeurs sortent
$seen = [];
$inRange = true;
for ($i = 0; $i < 3000; $i++) {
    $d = R::drawTarget();
    $inRange = $inRange && is_int($d) && $d >= 1 && $d <= 7;
    $seen[$d] = ($seen[$d] ?? 0) + 1;
}
ksort($seen);
$check('tirage : 3000 tirages tous entre 1 et 7', true, $inRange);
$check('tirage : les 7 valeurs sortent (aucune cible impossible)', [1, 2, 3, 4, 5, 6, 7], array_keys($seen));
$check('tirage : repartition grossierement uniforme (chaque valeur entre 300 et 560 sur 3000)', true, min($seen) >= 300 && max($seen) <= 560);

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
