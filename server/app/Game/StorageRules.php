<?php
declare(strict_types=1);

namespace App\Game;

/**
 * Niveaux du stock de métal (Alpha 0.2-7). VALEURS DE TEST (§21.2 de la V1.5, feuille d'économie) : à régler après mesures.
 * Le client ne fournit jamais un niveau, un coût ou une durée : tout vient d'ici (G2, G3). Fonctions pures, sans base.
 *
 * - Niveau 1 : capacité de départ (200, l'ancienne valeur METAL_CAP, qui n'est plus lue).
 * - Un agrandissement à la fois, d'un seul niveau, payé au registre (motif « storage_upgrade », clé « stor:<joueur>:<niveau> »),
 *   puis des travaux d'une durée fixe. La capacité ne change qu'à la FIN des travaux.
 */
final class StorageRules
{
    public const MAX_LEVEL = 4;

    /** Niveau -> capacité du stock (métal) */
    public const CAPACITY = [1 => 200, 2 => 400, 3 => 700, 4 => 1000];

    /** Niveau visé -> [coût en métal, durée des travaux en secondes] */
    public const UPGRADE = [2 => [150, 1800], 3 => [350, 7200], 4 => [650, 21600]];

    public static function validLevel(int $level): bool
    {
        return $level >= 1 && $level <= self::MAX_LEVEL;
    }

    public static function capacity(int $level): int
    {
        return self::CAPACITY[self::validLevel($level) ? $level : 1];
    }

    /**
     * Prochain niveau depuis $level, ou null au niveau maximal.
     * @return array{level:int, capacity:int, cost:int, seconds:int}|null
     */
    public static function next(int $level): ?array
    {
        $to = $level + 1;
        if (!self::validLevel($level) || !isset(self::UPGRADE[$to])) {
            return null;
        }
        return ['level' => $to, 'capacity' => self::CAPACITY[$to], 'cost' => self::UPGRADE[$to][0], 'seconds' => self::UPGRADE[$to][1]];
    }

    /** Clé d'idempotence du débit (une seule écriture par joueur et par niveau, jamais deux) */
    public static function key(int $userId, int $toLevel): string
    {
        return 'stor:' . $userId . ':' . $toLevel;
    }

    /** Niveau effectif à l'instant $now : les travaux finis comptent, même si aucune lecture ne les a encore constatés. */
    public static function effectiveLevel(int $level, ?int $target, ?int $readyTs, int $now): int
    {
        return ($target !== null && $readyTs !== null && $now >= $readyTs) ? $target : $level;
    }
}
