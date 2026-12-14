<?php
declare(strict_types=1);

namespace App\Game;

/**
 * Limites des ajustements de métal décidés par le staff (H5).
 * Partagées : le HQ les applique à la demande, et le JEU les revérifie à l'application (il ne fait pas confiance au HQ).
 */
final class AdjustmentRules
{
    public const MAX = 100;            // métal par ajustement, en valeur absolue
    public const DAILY_MAX = 500;      // total appliqué en valeur absolue sur 24 h glissantes, tous joueurs confondus
    public const REQUEST_TTL = 86400;  // secondes : une demande non traitée expire
    public const APPLY_WINDOW = 86400; // secondes : une approbation non appliquée dans ce délai est périmée
    public const WINDOW = 86400;       // fenêtre glissante du plafond quotidien

    /** Code d'erreur si le montant est refusé, sinon null. */
    public static function amountError(int $delta): ?string
    {
        return ($delta === 0 || abs($delta) > self::MAX) ? 'delta_invalid' : null;
    }
}
