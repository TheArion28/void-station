<?php
declare(strict_types=1);

namespace App\Game;

/**
 * Limites des pannes de réacteur déclenchées par le staff. Partagées : le HQ les applique à la demande,
 * et le JEU les revérifie à l'activation (il ne fait pas confiance au HQ).
 */
final class FaultRules
{
    public const MAX_ACTIVE = 10;       // pannes actives en même temps, tous joueurs confondus
    public const REQUEST_TTL = 86400;   // secondes : une demande non traitée expire
    public const APPLY_WINDOW = 86400;  // secondes : une approbation non activée dans ce délai est périmée
}
