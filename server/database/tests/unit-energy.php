<?php
declare(strict_types=1);

/**
 * Tests unitaires du modele d'energie (Alpha 0.1b-1), sans base de donnees.
 * Les valeurs attendues viennent de la feuille d'economie VOID_STATION_Economie_Etape0.xlsx (onglet Energie_0.1b),
 * recalculee : panne du reacteur a t=0, batterie de depart 10 UE, panne reparee a t=90 min.
 * Usage (n'importe quelle machine avec PHP 8.4) : php unit-energy.php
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

echo "=== Tests unitaires du modele d'energie (PHP " . PHP_VERSION . ")\n";

// --- Constantes : valeurs de la feuille d'economie et coherence interne
$check('Charges a pleine puissance : 28 UP (8 + 5 + 12 + 3)', 28, E::COMMAND + E::SURVIVAL + E::EXTRACTOR + E::LIGHTING);
$check('Reacteur nominal 30 UP, degrade 15 UP', [30, 15], [E::REACTOR_NOMINAL, E::REACTOR_DEGRADED]);
$check('Batterie : 30 UE = 1 800 UP.minute, depart 10 UE = 600', [1800, 600], [E::BATTERY_CAPACITY, E::BATTERY_START]);
$check('Marge nominale : 30 - 28 = 2 UP', 2, E::REACTOR_NOMINAL - (E::COMMAND + E::SURVIVAL + E::EXTRACTOR + E::LIGHTING));
$check('Un pas = 10 minutes = 600 s', [600, 10], [E::TICK, E::TICK_MIN]);

// --- Scenario de reference, ligne par ligne (feuille d'economie)
$sheetBattery = [10.0, 8.333333, 6.666667, 5.0, 3.333333, 1.666667, 0.0, 0.333333, 0.666667, 1.0, 1.333333, 1.666667, 2.0, 2.333333, 2.666667, 3.0, 3.333333, 3.666667, 4.0];
$sheetExtractor = [1, 1, 1, 1, 1, 1, 0, 0, 0, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1];
$sheetLighting = [0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1];
$sheetDemand = [25, 25, 25, 25, 25, 25, 13, 13, 13, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28];
for ($k = 0; $k <= 18; $k++) {
    $r = E::replay(E::BATTERY_START, 0, 90 * 60, $k * 600, true);
    $got = [round($r['battery'] / 60, 6), (int) $r['extractor'], (int) $r['lighting'], $r['demand']];
    $check('Feuille, t = ' . ($k * 10) . ' min : batterie, extracteur, eclairage, demande', [$sheetBattery[$k], $sheetExtractor[$k], $sheetLighting[$k], $sheetDemand[$k]], $got);
}

// --- Tests obligatoires du cahier (§21.2)
$at = fn (int $min) => E::replay(E::BATTERY_START, 0, 90 * 60, $min * 60, true);
$check('t=0 : eclairage delesté, extracteur actif, demande 25 UP', [false, true, 25], [$at(0)['lighting'], $at(0)['extractor'], $at(0)['demand']]);
$check('t=30 : batterie 5 UE, extracteur actif', [5.0, true], [round($at(30)['battery'] / 60, 6), $at(30)['extractor']]);
$check('t=60 : batterie vide, extracteur delesté, demande 13 UP', [0, false, 13], [$at(60)['battery'], $at(60)['extractor'], $at(60)['demand']]);
$count = 0;
for ($k = 0; $k < 6; $k++) {
    $count += E::replay(E::BATTERY_START, 0, 90 * 60, $k * 600, true)['extractor'] ? 20 : 0;
}
$check('Metal produit de t=0 a t=60 : 120 (6 pas x 20)', 120, $count);

// --- Pas isole
$check('Pas : batterie vide, production nominale : tout alimente, recharge de 2 UP pendant 10 min (20 UP.minute)', [true, true, 28, 20], (function (): array {
    $r = E::step(0, E::REACTOR_NOMINAL, true);
    return [$r['extractor'], $r['lighting'], $r['demand'], $r['battery']];
})());
$check('Pas : batterie vide, panne : extracteur delesté, commandement et survie maintenus', [false, false, 13], (function (): array {
    $r = E::step(0, E::REACTOR_DEGRADED, true);
    return [$r['extractor'], $r['lighting'], $r['demand']];
})());
$check('Pas : extracteur non lance, panne, batterie pleine : eclairage alimente (demande 16)', [true, 16], (function (): array {
    $r = E::step(1800, E::REACTOR_DEGRADED, false);
    return [$r['lighting'], $r['demand']];
})());
$check('Pas : la batterie ne depasse jamais sa capacite', true, E::step(1790, E::REACTOR_NOMINAL, true)['battery'] <= E::BATTERY_CAPACITY);
$check('Pas : la batterie ne descend jamais sous zero', true, E::step(5, E::REACTOR_DEGRADED, true)['battery'] >= 0);

// --- Fonction pure : memes entrees, meme sortie ; independante de la cadence de lecture
$a = E::replay(900, 1000, 1000 + 3600, 1000 + 2500, true);
$b = E::replay(900, 1000, 1000 + 3600, 1000 + 2500, true);
$check('Fonction pure : deux appels identiques donnent le meme etat', $a, $b);
$check('Decalage de l\'origine des temps : etat identique (seule la duree ecoulee compte)', E::replay(600, 0, 5400, 3000, true)['battery'], E::replay(600, 777777, 777777 + 5400, 777777 + 3000, true)['battery']);

// --- Invariants sur toutes les durees de panne et toutes les minutes
$viol = 0;
for ($d = 10; $d <= 180; $d += 10) {
    for ($m = 0; $m < $d + 400; $m++) {
        $r = E::replay(E::BATTERY_START, 0, $d * 60, $m * 60, true);
        if ($r['battery'] < 0 || $r['battery'] > E::BATTERY_CAPACITY) {
            $viol++;
        }
        if ($r['demand'] < E::COMMAND + E::SURVIVAL) {
            $viol++;
        }
        if ($r['lighting'] && !$r['extractor']) {
            $viol++;
        }
        $expected = E::COMMAND + E::SURVIVAL + ($r['extractor'] ? E::EXTRACTOR : 0) + ($r['lighting'] ? E::LIGHTING : 0);
        if ($r['demand'] !== $expected) {
            $viol++;
        }
        if ($r['degraded'] !== ($m >= 0 && $m < $d)) {
            $viol++;
        }
    }
}
$check('Invariants (18 durees x toutes les minutes) : batterie bornee, commandement et survie jamais delestes, coherence de la demande', 0, $viol);

// --- Pas de panne courte : V1.5 « la batterie maintient l'extracteur une heure »
$cut = static function (int $dur): int {
    $n = 0;
    for ($k = 0; $k < intdiv($dur, 10); $k++) {
        if (!E::replay(E::BATTERY_START, 0, $dur * 60, $k * 600, true)['extractor']) {
            $n++;
        }
    }
    return $n;
};
$check('Panne de 10 a 60 min : l\'extracteur n\'est jamais delesté', [0, 0, 0, 0], [$cut(10), $cut(30), $cut(50), $cut(60)]);
$check('Panne de 90 min : 3 pas delestes ; de 180 min : 10 pas', [3, 10], [$cut(90), $cut(180)]);
$check('Batterie vide au debut : extracteur delesté des le premier pas', false, E::replay(0, 0, 3600, 0, true)['extractor']);
$check('Extracteur non lance : jamais compte parmi les pas delestes', [], E::replay(600, 0, 5400, 5400, false)['outageTicks']);

// --- Duree de panne valide
$check('Durees valides : 10, 90, 180', [true, true, true], [E::validDuration(10), E::validDuration(90), E::validDuration(180)]);
$check('Durees refusees : 0, 5, 15, 185, 190, -10', [false, false, false, false, false, false], [E::validDuration(0), E::validDuration(5), E::validDuration(15), E::validDuration(185), E::validDuration(190), E::validDuration(-10)]);

// --- 0.1b-2 : recharge hors panne
$check('Recharge nominale par minute : 10 UP.min extracteur arrete, 2 extracteur en marche', [10, 2], [E::rechargePerMinute(false), E::rechargePerMinute(true)]);
$check('Batterie hors panne : 5 minutes, extracteur en marche : +10', 610, E::nominalBattery(600, 5, true));
$check('Batterie hors panne : 5 minutes, extracteur arrete : +50', 650, E::nominalBattery(600, 5, false));
$check('Batterie hors panne : plafonnee a la capacite', E::BATTERY_CAPACITY, E::nominalBattery(1790, 10, false));
$check('Batterie hors panne : 0 minute ou duree negative : inchangee', [600, 600], [E::nominalBattery(600, 0, true), E::nominalBattery(600, -5, true)]);
$check('Production du reacteur : 30 nominal, 15 degrade', [30, 15], [E::production(false), E::production(true)]);

// --- 0.1b-2 : intervalles delestes (scenario de la feuille : panne de 90 min, batterie de depart 10 UE)
$out = fn (int $now) => E::outages(E::BATTERY_START, 0, 5400, $now, true);
$check('Delestage : rien avant la 60e minute', [], $out(3600));
$check('Delestage : pas en cours (incomplet), limite a l\'instant', [[3600, 3900]], $out(3900));
$check('Delestage : un pas complet', [[3600, 4200]], $out(4200));
$check('Delestage : toute la fin de panne, intervalles fusionnes', [[3600, 5400]], $out(5400));
$check('Delestage : apres la fin de la panne, inchange', [[3600, 5400]], $out(9000));
$check('Delestage : extracteur non voulu : aucun', [], E::outages(E::BATTERY_START, 0, 5400, 5400, false));
$check('Delestage : instant avant la panne : aucun', [], E::outages(E::BATTERY_START, 1000, 6400, 500, true));
$check('Delestage : panne decalee dans le temps : memes intervalles decales', [[10000 + 3600, 10000 + 5400]], E::outages(E::BATTERY_START, 10000, 10000 + 5400, 10000 + 5400, true));
$check('Delestage : panne courte (50 min) : jamais de delestage', [], E::outages(E::BATTERY_START, 0, 3000, 3000, true));

// --- 0.1b-2 : secondes alimentees
$o = [[3600, 5400]];
$check('Secondes alimentees : fenetre entierement hors delestage', 3600, E::poweredSeconds(0, 3600, $o));
$check('Secondes alimentees : fenetre recouvrant tout le delestage', 5400, E::poweredSeconds(0, 7200, $o));
$check('Secondes alimentees : fenetre entierement dans le delestage', 0, E::poweredSeconds(4000, 5000, $o));
$check('Secondes alimentees : fenetre a cheval sur le debut du delestage', 600, E::poweredSeconds(3000, 4000, $o));
$check('Secondes alimentees : sans delestage', 1234, E::poweredSeconds(100, 1334, []));
$check('Secondes alimentees : fenetre inversee : zero', 0, E::poweredSeconds(500, 100, $o));
$check('Metal produit pendant toute la panne de 90 min : 120 unites de 30 s (feuille : 120)', 120, intdiv(E::poweredSeconds(0, 5400, [[3600, 5400]]), 30));

// --- 0.1b-2 : avancer la fenetre d'extraction en sautant les delestages
$check('Fenetre : consommer 3600 s alimentes arrive au debut du delestage', 3600, E::advanceWindow(0, 3600, $o));
$check('Fenetre : une seconde de plus saute tout le delestage', 5401, E::advanceWindow(0, 3601, $o));
$check('Fenetre : 5400 s alimentes = 3600 avant + 1800 apres le delestage', 7200, E::advanceWindow(0, 5400, $o));
$check('Fenetre : zero seconde consomme : inchangee', 0, E::advanceWindow(0, 0, $o));
$check('Fenetre : depart au milieu du delestage : saute la fin', 5410, E::advanceWindow(4000, 10, $o));
$check('Fenetre : sans delestage : depart + duree', 1500, E::advanceWindow(1000, 500, []));
$check('Fenetre : deux delestages successifs : 3200 s alimentes depuis 0 arrivent a 3800', 3800, E::advanceWindow(0, 3200, [[1000, 1400], [2000, 2200]]));
$inv = 0;
for ($p = 0; $p <= 9000; $p += 37) {
    if (E::poweredSeconds(0, E::advanceWindow(0, $p, $o), $o) !== $p) {
        $inv++;
    }
}
$check('Fenetre : le temps alimente entre l\'origine et le resultat vaut exactement la demande (244 valeurs)', 0, $inv);
$inv = 0;
$multi = [[500, 900], [1500, 2100], [4000, 4600]];
for ($p = 0; $p <= 9000; $p += 41) {
    if (E::poweredSeconds(0, E::advanceWindow(0, $p, $multi), $multi) !== $p) {
        $inv++;
    }
}
$check('Fenetre : meme propriete avec trois delestages (220 valeurs)', 0, $inv);

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
