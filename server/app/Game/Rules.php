<?php
declare(strict_types=1);

namespace App\Game;

/**
 * Règles de l'Alpha 0.1a. VALEURS DE TEST (§21.2 de la V1.5, feuille d'économie) : non équilibrées, à régler après mesures.
 * Le client ne fournit jamais un coût, une durée ou une production : tout vient d'ici (G2, G3).
 */
final class Rules
{
    public const REPAIR_COST = 20;               // métal
    public const REPAIR_SECONDS = 180;           // 3 min
    public const EXTRACT_RATE_PER_MIN = 2;       // métal par minute
    public const EXTRACT_SECONDS_PER_UNIT = 30;  // 60 / EXTRACT_RATE_PER_MIN : à garder cohérent
    public const EXTRACT_BLOCK_UNITS = 20;       // inscription au registre par blocs de 20 unités (10 min) au plus tard

    public const POWER_REACTOR = 30;             // UP produites (0.1a : puissance constante)
    public const POWER_COMMAND = 8;              // UP, relais inclus
    public const POWER_EXTRACTOR = 12;           // UP quand l'extracteur est actif

    /**
     * Faut-il inscrire l'extraction due au registre maintenant ? (DEC-047)
     * Une simple lecture n'écrit rien tant que l'extraction due est inférieure à un bloc : le joueur la voit
     * quand même (« en attente »), mais elle n'encombre pas le registre. On inscrit :
     *   - à toute action du joueur (ou règlement avant un ajustement du personnel) ;
     *   - quand le stock se remplit (l'extraction due atteint la place restante, y compris place nulle : l'extracteur repart de maintenant) ;
     *   - dès qu'un bloc complet est dû (retour après une absence, onglet resté ouvert).
     */
    public static function mustBook(string $action, int $units, int $room): bool
    {
        if ($units <= 0) {
            return false;
        }
        return $action !== 'state' || $units >= $room || $units >= self::EXTRACT_BLOCK_UNITS;
    }
}
