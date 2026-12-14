<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use App\Core\Logger;
use Throwable;

/**
 * Cycle de vie des pannes cote jeu, appele par le cron (sous le verrou 'voidstation_cron') :
 *   - les demandes jamais traitees expirent ;
 *   - une approbation non activee depuis plus de 24 h est declaree perimee ;
 *   - les pannes approuvees sont ACTIVEES sans attendre que le joueur se connecte (Station::settle revérifie tout).
 */
final class FaultActivator
{
    /** @return array{processed:int, expired:int, stale:int} */
    public static function run(): array
    {
        $expired = Db::exec("UPDATE station_faults SET status = 'expired' WHERE status = 'pending' AND expires_at < UTC_TIMESTAMP()");
        $stale = Db::exec(
            "UPDATE station_faults SET status = 'failed', result_code = 'stale'
             WHERE status = 'approved' AND fault_from IS NULL AND decided_at < UTC_TIMESTAMP() - INTERVAL " . FaultRules::APPLY_WINDOW . ' SECOND'
        );

        $processed = 0;
        foreach (Db::col("SELECT DISTINCT user_id FROM station_faults WHERE status = 'approved' AND fault_from IS NULL LIMIT 50") as $uid) {
            try {
                Station::settle((int) $uid);
                $processed++;
            } catch (Throwable $ex) {
                Logger::error('fault_activation_failed', ['user' => (int) $uid, 'err' => $ex->getMessage()]);
            }
        }
        return ['processed' => $processed, 'expired' => $expired, 'stale' => $stale];
    }
}
