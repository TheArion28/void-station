<?php
declare(strict_types=1);

namespace App\Game;

/**
 * Modèle d'énergie de la station (Alpha 0.1b) : scénario de référence de la V1.5 et de la feuille d'économie.
 * Module PUR : aucune base de données, aucune horloge. Il rend l'état de la station à un instant donné.
 *
 * L'état est une FONCTION PURE de l'historique (batterie au début de la panne, début, fin, instant, extracteur lancé,
 * périodes de pause) : aucun état intermédiaire n'est persisté, donc le résultat ne dépend pas des moments où l'on a lu la
 * station. On rejoue les pas ENTIERS écoulés depuis le début de la panne (18 au plus).
 *
 * Le temps est découpé en PAS de 10 minutes alignés sur le début de la panne ; la décision est CONSTANTE sur un pas.
 * (Un modèle continu oscillerait à chaque seconde autour de la batterie vide et donnerait un résultat différent selon la cadence
 * des lectures.) Unités entières : batterie en UP.minute (1 UE = 60 UP.min, 30 UE = 1 800), aucun flottant.
 *
 * Règles (V1.5, DEC-014 : délestage en deux temps) :
 *   - Commandement (relais inclus) et survie ne sont JAMAIS délestés.
 *   - La batterie comble l'écart de production, jusqu'à 10 UP, tant qu'elle contient de l'énergie.
 *   - L'éclairage est délesté en premier ; l'extracteur ne l'est que lorsque la batterie ne suffit plus.
 *   - La batterie se recharge avec l'excédent, jusqu'à 10 UP et dans la limite de sa capacité.
 *   - Pas de rattrapage : l'extracteur ne produit que pendant les pas où il est alimenté.
 *   - PAUSE (DEC-087) : un extracteur lancé dont le stock est plein est EN VEILLE et ne consomme rien (comme un extracteur arrêté).
 *     Les périodes de pause sont ENREGISTRÉES (table station_pauses) et passées au modèle : l'historique reste ainsi une donnée,
 *     et le calcul reste déterministe. Sur un pas de panne, la pause compte si elle est en cours au DÉBUT du pas ;
 *     hors panne, à chaque minute entière.
 */
final class EnergyModel
{
    public const TICK = 600;                  // secondes : un pas
    public const TICK_MIN = 10;               // minutes

    public const REACTOR_NOMINAL = 30;        // UP
    public const REACTOR_DEGRADED = 15;       // UP en panne

    public const COMMAND = 8;                 // UP, relais inclus
    public const SURVIVAL = 5;                // UP
    public const EXTRACTOR = 12;              // UP
    public const LIGHTING = 3;                // UP

    public const BATTERY_CAPACITY = 1800;     // UP.minute (30 UE)
    public const BATTERY_START = 600;         // UP.minute (10 UE à l'arrivée du joueur)
    public const BATTERY_MAX_CHARGE = 10;     // UP
    public const BATTERY_MAX_DISCHARGE = 10;  // UP

    public const FAULT_MIN_MINUTES = 10;
    public const FAULT_MAX_MINUTES = 180;
    public const FAULT_STEP_MINUTES = 10;

    /** Production du réacteur selon son état. */
    public static function production(bool $degraded): int
    {
        return $degraded ? self::REACTOR_DEGRADED : self::REACTOR_NOMINAL;
    }

    /** Durée de panne valide : multiple de 10 minutes, de 10 à 180. */
    public static function validDuration(int $minutes): bool
    {
        return $minutes >= self::FAULT_MIN_MINUTES && $minutes <= self::FAULT_MAX_MINUTES && $minutes % self::FAULT_STEP_MINUTES === 0;
    }

    /**
     * Le stock est-il plein à l'instant $t ? $pauses : intervalles [début, fin[ en secondes UNIX (fin null : pause en cours).
     * @param list<array{0:int,1:int|null}> $pauses
     */
    public static function inPause(array $pauses, int $t): bool
    {
        foreach ($pauses as [$a, $b]) {
            if ($t >= $a && ($b === null || $t < $b)) {
                return true;
            }
        }
        return false;
    }

    /** L'extracteur consomme-t-il à l'instant $t ? Lancé ET pas en pause. */
    public static function consuming(bool $active, array $pauses, int $t): bool
    {
        return $active && !self::inPause($pauses, $t);
    }

    /**
     * Un pas de 10 minutes. $battery en UP.minute au début du pas ; $wanted : l'extracteur consomme.
     * @return array{battery:int, extractor:bool, lighting:bool, demand:int}
     */
    public static function step(int $battery, int $production, bool $wanted): array
    {
        $dt = self::TICK_MIN;
        $base = self::COMMAND + self::SURVIVAL;
        $x = $wanted ? self::EXTRACTOR : 0;
        $drawable = min(self::BATTERY_MAX_DISCHARGE * $dt, $battery);
        $supply = $production * $dt + $drawable;

        // Éclairage délesté en premier : on ne le garde que si l'extracteur voulu ET l'éclairage sont couverts
        $lighting = $supply >= ($base + $x + self::LIGHTING) * $dt;
        $extractor = $wanted && $supply >= ($base + $x + ($lighting ? self::LIGHTING : 0)) * $dt;
        $demand = $base + ($extractor ? self::EXTRACTOR : 0) + ($lighting ? self::LIGHTING : 0);

        $discharge = max(0, min($demand * $dt - $production * $dt, $drawable));
        $charge = max(0, min($production * $dt - $demand * $dt, self::BATTERY_MAX_CHARGE * $dt, self::BATTERY_CAPACITY - $battery));
        return [
            'battery' => $battery - $discharge + $charge,
            'extractor' => $extractor, 'lighting' => $lighting, 'demand' => $demand,
        ];
    }

    /** Recharge nominale, en UP.minute par minute : excédent de production après les charges alimentées, borné à 10 UP. */
    public static function rechargePerMinute(bool $wanted): int
    {
        $w = self::COMMAND + self::SURVIVAL + ($wanted ? self::EXTRACTOR : 0) + self::LIGHTING;
        return max(0, min(self::REACTOR_NOMINAL - $w, self::BATTERY_MAX_CHARGE));
    }

    /** Batterie après $minutes minutes ENTIÈRES hors panne, l'extracteur voulu étant constant sur la période (sans pause). */
    public static function nominalBattery(int $battery, int $minutes, bool $wanted): int
    {
        return max(0, min(self::BATTERY_CAPACITY, $battery + max(0, $minutes) * self::rechargePerMinute($wanted)));
    }

    /**
     * Batterie après les minutes ENTIÈRES de $from à $to hors panne, en tenant compte des pauses : chaque minute se recharge
     * selon que l'extracteur consomme à son début. La boucle s'arrête dès que la batterie est pleine (au plus 900 tours).
     * Sans pause, le résultat est identique à nominalBattery().
     */
    public static function nominalBatteryPaused(int $battery, int $from, int $to, bool $active, array $pauses): int
    {
        $b = max(0, min(self::BATTERY_CAPACITY, $battery));
        $minutes = intdiv(max(0, $to - $from), 60);
        for ($i = 0; $i < $minutes && $b < self::BATTERY_CAPACITY; $i++) {
            $b = min(self::BATTERY_CAPACITY, $b + self::rechargePerMinute(self::consuming($active, $pauses, $from + $i * 60)));
        }
        return $b;
    }

    /**
     * État à l'instant $now d'une station dont la panne court de $faultFrom à $faultUntil (secondes UNIX).
     * @param int $startBattery batterie (UP.minute) au début de la panne
     * @param bool $wanted      l'extracteur est lancé (il consomme sauf pendant une pause)
     * @param list<array{0:int,1:int|null}> $pauses
     * @return array{battery:int, degraded:bool, consuming:bool, extractor:bool, lighting:bool, demand:int, outageTicks:list<int>}
     *   outageTicks : débuts (secondes UNIX) des pas ENTIERS écoulés où l'extracteur CONSOMMANT était délesté
     *   consuming   : l'extracteur consomme à l'instant $now (lancé et pas en pause)
     */
    public static function replay(int $startBattery, int $faultFrom, int $faultUntil, int $now, bool $wanted, array $pauses = []): array
    {
        $battery = max(0, min(self::BATTERY_CAPACITY, $startBattery));
        $t = $faultFrom;
        $outages = [];

        // Pas entiers de panne écoulés : décision prise au début de chaque pas
        while ($t + self::TICK <= min($now, $faultUntil)) {
            $w = self::consuming($wanted, $pauses, $t);
            $r = self::step($battery, self::REACTOR_DEGRADED, $w);
            if ($w && !$r['extractor']) {
                $outages[] = $t;
            }
            $battery = $r['battery'];
            $t += self::TICK;
        }

        $consuming = self::consuming($wanted, $pauses, $now);
        $degraded = $now >= $faultFrom && $now < $faultUntil;
        if ($degraded) {
            // Pas en cours (incomplet) : l'état affiché est celui que ce pas appliquera, avec la pause d'AUJOURD'HUI
            $r = self::step($battery, self::REACTOR_DEGRADED, $consuming);
            return ['battery' => $battery, 'degraded' => true, 'consuming' => $consuming, 'extractor' => $r['extractor'], 'lighting' => $r['lighting'], 'demand' => $r['demand'], 'outageTicks' => $outages];
        }

        // Réparation : la batterie se recharge en production nominale depuis la fin de la panne (minutes entières)
        if ($now > $faultUntil) {
            $battery = self::nominalBatteryPaused($battery, $faultUntil, $now, $wanted, $pauses);
        }
        $r = self::step($battery, self::REACTOR_NOMINAL, $consuming);
        return ['battery' => $battery, 'degraded' => false, 'consuming' => $consuming, 'extractor' => $r['extractor'], 'lighting' => $r['lighting'], 'demand' => $r['demand'], 'outageTicks' => $outages];
    }

    /**
     * Intervalles [début, fin[ (secondes UNIX) où l'extracteur CONSOMMANT était DÉLESTÉ, d'une panne, jusqu'à l'instant $now.
     * Inclut le pas en cours (incomplet), limité à $now. Fusionnés et triés. Un extracteur en pause ne consomme pas : jamais délesté.
     * @param int $startBattery batterie (UP.minute) au début de la panne
     * @return list<array{0:int,1:int}>
     */
    public static function outages(int $startBattery, int $faultFrom, int $faultUntil, int $now, bool $wanted, array $pauses = []): array
    {
        if (!$wanted || $now <= $faultFrom) {
            return [];
        }
        $r = self::replay($startBattery, $faultFrom, $faultUntil, $now, true, $pauses);
        $list = [];
        foreach ($r['outageTicks'] as $t) {
            $list[] = [$t, $t + self::TICK];
        }
        if ($r['degraded'] && $r['consuming'] && !$r['extractor']) {
            $cur = $faultFrom + intdiv($now - $faultFrom, self::TICK) * self::TICK;
            if ($now > $cur) {
                $list[] = [$cur, $now];
            }
        }
        $merged = [];
        foreach ($list as [$a, $b]) {
            $n = count($merged);
            if ($n > 0 && $merged[$n - 1][1] >= $a) {
                $merged[$n - 1][1] = max($merged[$n - 1][1], $b);
            } else {
                $merged[] = [$a, $b];
            }
        }
        return $merged;
    }

    /** Secondes ALIMENTÉES entre $from et $to : le temps écoulé moins les intervalles délestés qui le recouvrent. */
    public static function poweredSeconds(int $from, int $to, array $outages): int
    {
        $total = max(0, $to - $from);
        foreach ($outages as [$a, $b]) {
            $lo = max($a, $from);
            $hi = min($b, $to);
            if ($hi > $lo) {
                $total -= $hi - $lo;
            }
        }
        return max(0, $total);
    }

    /**
     * Instant atteint en consommant $powered secondes alimentées à partir de $from : saute les intervalles délestés.
     * (Inverse de poweredSeconds : le temps alimenté entre $from et le résultat vaut exactement $powered.)
     * @param list<array{0:int,1:int}> $outages triés et disjoints
     */
    public static function advanceWindow(int $from, int $powered, array $outages): int
    {
        $t = $from;
        $need = max(0, $powered);
        foreach ($outages as [$a, $b]) {
            if ($b <= $t) {
                continue;
            }
            if ($a > $t) {
                $free = $a - $t;
                if ($need <= $free) {
                    return $t + $need;
                }
                $need -= $free;
            }
            $t = $b;
        }
        return $t + $need;
    }

    /** État sans panne : production nominale, batterie telle quelle. $wanted : l'extracteur consomme (lancé et pas en pause). */
    public static function nominal(int $battery, bool $wanted): array
    {
        $b = max(0, min(self::BATTERY_CAPACITY, $battery));
        $r = self::step($b, self::REACTOR_NOMINAL, $wanted);
        return ['battery' => $b, 'degraded' => false, 'consuming' => $wanted, 'extractor' => $r['extractor'], 'lighting' => $r['lighting'], 'demand' => $r['demand'], 'outageTicks' => []];
    }
}
