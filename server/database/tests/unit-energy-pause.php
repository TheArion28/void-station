<?php
declare(strict_types=1);

/**
 * Tests unitaires de la veille de l'extracteur (DEC-087), sans base de donnees : un extracteur lance dont le stock est plein
 * ne consomme rien. Complete unit-energy.php (73 controles, inchange : il doit continuer a passer).
 * Les valeurs attendues viennent d'un modele de reference ecrit a part et verifie contre la feuille d'economie.
 * Usage (n'importe quelle machine avec PHP 8.4) : php unit-energy-pause.php
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';

use App\Game\EnergyModel as E;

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

echo "=== Tests unitaires de la veille de l'extracteur (PHP " . PHP_VERSION . ")\n";

// --- Pauses : lecture des intervalles
$check('Pause : instant dans un intervalle ferme', [true, true, false], [E::inPause([[100, 200]], 100), E::inPause([[100, 200]], 199), E::inPause([[100, 200]], 200)]);
$check('Pause : intervalle ouvert (en cours)', [false, true, true], [E::inPause([[100, null]], 99), E::inPause([[100, null]], 100), E::inPause([[100, null]], 999999)]);
$check('Pause : plusieurs intervalles', [false, true, false, true], [E::inPause([[10, 20], [50, 60]], 5), E::inPause([[10, 20], [50, 60]], 15), E::inPause([[10, 20], [50, 60]], 30), E::inPause([[10, 20], [50, 60]], 55)]);
$check('Pause : aucun intervalle : jamais en pause', false, E::inPause([], 12345));
$check('Consommation : lance et pas en pause', [true, false, false, false], [E::consuming(true, [], 5), E::consuming(true, [[0, null]], 5), E::consuming(false, [], 5), E::consuming(false, [[0, null]], 5)]);

// --- Un pas en veille : commandement + survie + eclairage seulement (16 UP)
$check('Pas en veille, panne, batterie 100 : extracteur non alimente, eclairage alimente, demande 16, batterie 90', [90, false, true, 16], (function (): array {
    $r = E::step(100, E::REACTOR_DEGRADED, false);
    return [$r['battery'], $r['extractor'], $r['lighting'], $r['demand']];
})());
$check('Pas en veille, production nominale, batterie vide : demande 16, batterie +100 (marge 10 UP)', [100, true, 16], (function (): array {
    $r = E::step(0, E::REACTOR_NOMINAL, false);
    return [$r['battery'], $r['lighting'], $r['demand']];
})());
$check('Demande en veille (16) contre en marche (28)', [16, 28], [E::step(1800, E::REACTOR_NOMINAL, false)['demand'], E::step(1800, E::REACTOR_NOMINAL, true)['demand']]);

// --- Panne de 180 min, extracteur lance, stock plein des le debut (pause ouverte) : la batterie ne perd que 10 UP.minute par pas
foreach ([[0, 600], [60, 540], [120, 480], [179, 430], [180, 420]] as [$min, $bat]) {
    $r = E::replay(E::BATTERY_START, 0, 180 * 60, $min * 60, true, [[0, null]]);
    $check("Panne de 180 min, veille continue, t = $min min : batterie $bat, extracteur en veille, eclairage alimente, demande 16, rien de delesté", [$bat, false, true, 16, false, []], [$r['battery'], $r['extractor'], $r['lighting'], $r['demand'], $r['consuming'], $r['outageTicks']]);
}

// --- Panne de 90 min : le delestage de l'extracteur depend de la pause
$check('Sans pause : delestage de t = 3600 a la fin de la panne', [[3600, 5400]], E::outages(E::BATTERY_START, 0, 5400, 5400, true, []));
$check('Pause ouverte a t = 3000 : aucun delestage (l\'extracteur ne consomme plus)', [], E::outages(E::BATTERY_START, 0, 5400, 5400, true, [[3000, null]]));
$check('Pause de t = 3000 a 4200 : delestage seulement apres la reprise (4200 a 4800)', [[4200, 4800]], E::outages(E::BATTERY_START, 0, 5400, 5400, true, [[3000, 4200]]));
$check('Pause de t = 3000 a 4200 : batterie vide a la fin de la panne', 0, E::replay(E::BATTERY_START, 0, 5400, 5400, true, [[3000, 4200]])['battery']);
$check('Sans argument de pause : meme resultat que la liste vide (compatibilite avec la 0.1b deployee)', E::replay(600, 0, 5400, 3300, true), E::replay(600, 0, 5400, 3300, true, []));
$check('Sans argument de pause : delestages identiques', E::outages(600, 0, 5400, 5000, true), E::outages(600, 0, 5400, 5000, true, []));

// --- Pause pendant le pas en cours : l'affichage la prend en compte tout de suite, la batterie validee ne bouge pas
$r = E::replay(E::BATTERY_START, 0, 5400, 3300, true, [[3200, null]]);
$check('Pas en cours (t = 3300) avec pause depuis 3200 : extracteur en veille, demande 16, batterie des 5 pas entiers inchangee (100)', [false, 16, 100], [$r['consuming'], $r['demand'], $r['battery']]);
$r = E::replay(E::BATTERY_START, 0, 5400, 3300, true, []);
$check('Meme instant sans pause : extracteur en marche, demande 25', [true, 25], [$r['consuming'], $r['demand']]);

// --- Recharge hors panne
$check('Recharge hors panne, 5 minutes, extracteur en marche : +10', 10, E::nominalBatteryPaused(0, 0, 300, true, []));
$check('Recharge hors panne, 5 minutes, extracteur en veille depuis le debut : +50', 50, E::nominalBatteryPaused(0, 0, 300, true, [[0, null]]));
$check('Recharge hors panne, pause qui commence a 120 s : 2 minutes en marche (+4), 3 en veille (+30) = 34', 34, E::nominalBatteryPaused(0, 0, 300, true, [[120, null]]));
$check('Recharge hors panne, pause qui se termine a 180 s : 3 minutes en veille (+30), 2 en marche (+4) = 34', 34, E::nominalBatteryPaused(0, 0, 300, true, [[0, 180]]));
$check('Recharge hors panne : plafonnee a la capacite', E::BATTERY_CAPACITY, E::nominalBatteryPaused(1790, 0, 6000, true, [[0, null]]));
$check('Recharge hors panne : duree negative ou nulle : inchangee', [600, 600], [E::nominalBatteryPaused(600, 500, 100, true, []), E::nominalBatteryPaused(600, 0, 59, true, [])]);
$same = 0;
foreach ([0, 60, 600, 1200, 1800] as $b0) {
    foreach ([0, 59, 60, 300, 3600, 90000] as $dur) {
        foreach ([true, false] as $w) {
            if (E::nominalBatteryPaused($b0, 1000, 1000 + $dur, $w, []) !== E::nominalBattery($b0, intdiv($dur, 60), $w)) {
                $same++;
            }
        }
    }
}
$check('Recharge sans pause = formule d\'origine (60 combinaisons)', 0, $same);
$check('Fin de panne (1 pas : batterie 0 -> 20) puis 5 minutes de veille : 20 + 5 x 10 = 70', 70, E::replay(0, 0, 600, 600 + 300, true, [[600, null]])['battery']);

// --- Invariants sur une grille de durees de panne, de pauses et d'instants
$viol = 0;
$cases = 0;
$pauseSets = [[], [[0, null]], [[1200, null]], [[3000, null]], [[3000, 4200]], [[600, 1800], [4200, null]], [[0, 600], [1200, 1800], [3000, 3600]]];
foreach ([10, 30, 60, 90, 120, 180] as $dur) {
    foreach ([0, 300, 600, 1800] as $start) {
        foreach ($pauseSets as $pz) {
            for ($t = 0; $t < $dur * 60 + 4000; $t += 100) {
                $cases++;
                $r = E::replay($start, 0, $dur * 60, $t, true, $pz);
                if ($r['battery'] < 0 || $r['battery'] > E::BATTERY_CAPACITY) {
                    $viol++;
                }
                if ($r['demand'] < E::COMMAND + E::SURVIVAL) {
                    $viol++;
                }
                if ($r['demand'] !== E::COMMAND + E::SURVIVAL + ($r['extractor'] ? E::EXTRACTOR : 0) + ($r['lighting'] ? E::LIGHTING : 0)) {
                    $viol++;
                }
                if ($r['extractor'] && !$r['consuming']) {
                    $viol++; // un extracteur en veille ne peut jamais etre « alimente »
                }
                foreach ($r['outageTicks'] as $tick) {
                    if (E::inPause($pz, $tick)) {
                        $viol++; // un pas delesté n'a jamais commence en pause
                    }
                }
            }
        }
    }
}
$check("Invariants ($cases cas) : batterie bornee, commandement et survie jamais delestes, demande coherente, veille jamais « alimentee », aucun delestage pendant une pause", 0, $viol);

// --- Metal : la fenetre d'extraction saute les delestages, jamais les pauses
$check('Veille continue : aucune seconde delestee, donc toute la fenetre est « alimentee » (la pause n\'ajoute aucun delestage)', 5400, E::poweredSeconds(0, 5400, E::outages(E::BATTERY_START, 0, 5400, 5400, true, [[3000, null]])));
$check('Sans pause : 3600 secondes alimentees sur 5400 (feuille : 60 min de production)', 3600, E::poweredSeconds(0, 5400, E::outages(E::BATTERY_START, 0, 5400, 5400, true, [])));

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
