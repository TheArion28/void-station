<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;

/**
 * Purge des périodes de veille devenues inutiles (DEC-096, DEC-097). Appelée par le cron, sous le verrou 'voidstation_cron'.
 *
 * Station::locked ne charge que les périodes qui se terminent APRÈS la plus ancienne de deux dates : le dernier réglage de la
 * batterie (stations.battery_at) et la dernière inscription d'extraction (stations.last_extracted_at). Ces deux dates ne font
 * qu'avancer : une période fermée avant elles ne sera plus jamais lue, et la supprimer ne change aucun calcul.
 *
 * Garde-fous supplémentaires (aucun n'est nécessaire au calcul actuel, tous coûtent peu) :
 *   - seules les périodes FERMÉES depuis plus de RETENTION_DAYS jours sont concernées ;
 *   - une marge d'un jour sous la borne de lecture ;
 *   - une période n'est jamais purgée si une panne activée de ce joueur la précède et se termine après la borne de lecture
 *     (le rejeu d'une panne part de son début : DEC-098) ;
 *   - deux temps : sélection SANS verrou, puis suppression par identifiant (aucun verrou pris sur stations ni station_faults,
 *     donc aucune attente imposée aux joueurs) ; au plus BATCH lignes par passage.
 */
final class PausePurge
{
    public const RETENTION_DAYS = 30;
    public const BATCH = 500;

    /** @return int nombre de périodes supprimées */
    public static function run(): int
    {
        $ids = Db::col(
            'SELECT p.id
             FROM station_pauses p
             JOIN stations s ON s.user_id = p.user_id
             WHERE p.paused_until IS NOT NULL
               AND p.paused_until < UTC_TIMESTAMP() - INTERVAL ' . self::RETENTION_DAYS . ' DAY
               AND p.paused_until < LEAST(s.battery_at, COALESCE(s.last_extracted_at, s.battery_at)) - INTERVAL 1 DAY
               AND NOT EXISTS (
                 SELECT 1 FROM station_faults f
                 WHERE f.user_id = p.user_id
                   AND f.status IN (\'approved\', \'done\')
                   AND f.fault_from IS NOT NULL
                   AND f.fault_from <= p.paused_until
                   AND f.fault_until > LEAST(s.battery_at, COALESCE(s.last_extracted_at, s.battery_at)) - INTERVAL 1 DAY
               )
             ORDER BY p.id
             LIMIT ' . self::BATCH
        );
        if ($ids === []) {
            return 0;
        }
        $ids = array_map('intval', $ids);
        $in = implode(',', array_fill(0, count($ids), '?'));
        // Revérifié à la suppression : une période rouverte ou modifiée entre-temps n'est jamais touchée
        return Db::exec(
            "DELETE FROM station_pauses WHERE id IN ($in) AND paused_until IS NOT NULL
               AND paused_until < UTC_TIMESTAMP() - INTERVAL " . self::RETENTION_DAYS . ' DAY',
            $ids
        );
    }
}
