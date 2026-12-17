<?php
declare(strict_types=1);

namespace App\Game;

/**
 * Règles de l'événement d'instabilité énergétique (Alpha 0.1b-8C, cahier V1.5 7.2). VALEURS DE TEST : non équilibrées.
 * Module PUR : aucune base de données, aucune horloge. Le client ne fournit jamais un coût, une durée, une cible ni un résultat :
 * il propose une VALEUR, et le serveur répond « trop bas », « trop haut » ou « trouvé ».
 *
 * Calibration : le serveur tire une cible cachée de 1 à 7. Le joueur a 3 essais, chacun coûte 5 métal. Avec 3 essais, la
 * dichotomie (4, puis le milieu de ce qui reste) réussit TOUJOURS : 7 valeurs = 1 + 2 + 4 possibilités par essai.
 */
final class InstabilityRules
{
    public const DURATION = 86400;          // 24 h (valeur de test du cahier)
    public const TARGET_MIN = 1;
    public const TARGET_MAX = 7;
    public const ATTEMPTS = 3;
    public const ATTEMPT_COST = 5;          // métal par essai
    public const BONUS = 10;                // métal, plafonné à la place restante
    public const AUTO_MIN_RUNNING = 7200;   // déclenchement automatique : extracteur lancé depuis au moins 2 h
    public const AUTO_INTERVAL = 604800;    // au plus un par joueur et par semaine (automatique)
    public const RESULT_VISIBLE = 3600;     // un événement clos reste visible 1 h dans l'interface (puis le journal le garde)

    public const HINTS = ['low', 'high', 'ok'];

    /** Une valeur essayée valide : un ENTIER de 1 à 7 (ni texte, ni décimal, ni booléen). */
    public static function validValue(mixed $value): bool
    {
        return is_int($value) && $value >= self::TARGET_MIN && $value <= self::TARGET_MAX;
    }

    /** Réponse à un essai : « low » (valeur trop basse), « high » (trop haute) ou « ok » (cible trouvée). */
    public static function hint(int $value, int $target): string
    {
        return $value === $target ? 'ok' : ($value < $target ? 'low' : 'high');
    }

    /** Code entier d'une réponse, pour le journal (qui n'enregistre que des entiers) : 1 low, 2 high, 3 ok. */
    public static function hintCode(string $hint): int
    {
        return match ($hint) {
            'low' => 1,
            'high' => 2,
            'ok' => 3,
            default => 0,
        };
    }

    public static function hintFromCode(int $code): ?string
    {
        return match ($code) {
            1 => 'low',
            2 => 'high',
            3 => 'ok',
            default => null,
        };
    }

    /**
     * Suite d'un essai : l'événement se ferme sur une réussite, ou quand les 3 essais sont épuisés sans succès.
     * @return array{closed: bool, outcome: ?string} outcome : 'success' ou 'attempts' (essais épuisés) ; null tant qu'il est ouvert
     */
    public static function after(int $attemptsDone, string $hint): array
    {
        if ($hint === 'ok') {
            return ['closed' => true, 'outcome' => 'success'];
        }
        if ($attemptsDone >= self::ATTEMPTS) {
            return ['closed' => true, 'outcome' => 'attempts'];
        }
        return ['closed' => false, 'outcome' => null];
    }

    /** Prime de réussite : 10 métal au plus, jamais au-delà de la place restante (le stock ne dépasse jamais sa capacité). */
    public static function bonus(int $balance, int $capacity): int
    {
        return max(0, min(self::BONUS, $capacity - $balance));
    }

    /** Batterie après l'effet : pleine en cas de réussite, vide en cas d'échec (elle se recharge ensuite normalement). */
    public static function batteryAfter(string $effect): int
    {
        return $effect === 'success' ? EnergyModel::BATTERY_CAPACITY : 0;
    }

    /** Cible cachée, tirée par le SERVEUR (générateur cryptographique). */
    public static function drawTarget(): int
    {
        return random_int(self::TARGET_MIN, self::TARGET_MAX);
    }

    /**
     * Valeur qu'une stratégie par dichotomie propose, connaissant les réponses déjà reçues (pour les tests : prouver que 3 essais
     * suffisent toujours). @param list<array{0:int,1:string}> $history essais passés : [valeur, réponse]
     */
    public static function bisect(array $history): int
    {
        $lo = self::TARGET_MIN;
        $hi = self::TARGET_MAX;
        foreach ($history as [$value, $hint]) {
            if ($hint === 'low') {
                $lo = max($lo, $value + 1);
            } elseif ($hint === 'high') {
                $hi = min($hi, $value - 1);
            }
        }
        return intdiv($lo + $hi, 2);
    }
}
