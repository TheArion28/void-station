<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use App\Core\Logger;
use Throwable;

/**
 * Rapprochement du registre : revérifie TOUTES les chaînes (signatures, soldes, continuité) et recoupe les ajustements.
 * Exécuté côté jeu (seul à détenir la clé du registre), une fois par jour (après 03:00 UTC), ou à la demande.
 * Le résultat est lu par le HQ (table reconciliation_runs : le jeu y écrit, le HQ lit).
 */
final class Reconciliation
{
    public static function dueNow(): bool
    {
        if ((int) gmdate('G') < 3) {
            return false;
        }
        return !Db::val('SELECT 1 FROM reconciliation_runs WHERE started_at >= UTC_DATE() LIMIT 1');
    }

    /** @return array{status:string, wallets:int, entries:int, anomalies:int, summary:string} */
    public static function run(): array
    {
        $started = gmdate('Y-m-d H:i:s');
        $host = mb_substr((string) gethostname(), 0, 60);
        $wallets = 0;
        $entries = 0;
        $anomalies = 0;
        $metalWallets = 0;
        $metalLedger = 0;
        $detail = [];
        $status = 'ok';

        try {
            foreach (Db::col('SELECT user_id FROM wallets ORDER BY user_id') as $uid) {
                $errors = Ledger::verify((int) $uid);
                $wallets++;
                if ($errors !== []) {
                    $anomalies += count($errors);
                    $detail[] = 'u' . $uid . ':' . implode('|', array_slice($errors, 0, 3));
                }
            }
            $entries = (int) Db::val('SELECT COUNT(*) FROM ledger_entries');
            $metalWallets = (int) Db::val('SELECT COALESCE(SUM(metal), 0) FROM wallets');
            $metalLedger = (int) Db::val('SELECT COALESCE(SUM(delta), 0) FROM ledger_entries');
            if ($metalWallets !== $metalLedger) {
                $anomalies++;
                $detail[] = 'total:' . $metalWallets . '!=' . $metalLedger;
            }

            // Toute écriture « adjustment » doit venir d'une demande appliquée, de même joueur et de même montant
            $unbacked = (int) Db::val(
                "SELECT COUNT(*) FROM ledger_entries e
                 LEFT JOIN hq_adjustments a ON a.id = CAST(SUBSTRING_INDEX(e.idem_key, ':', -1) AS UNSIGNED)
                 WHERE e.reason = 'adjustment'
                   AND (e.idem_key NOT LIKE 'adj:req:%' OR a.id IS NULL OR a.status <> 'applied' OR a.delta <> e.delta OR a.user_id <> e.user_id)"
            );
            if ($unbacked > 0) {
                $anomalies += $unbacked;
                $detail[] = 'ajustements_sans_demande:' . $unbacked;
            }
            // Toute demande appliquée doit avoir son écriture dans le registre
            $unbooked = (int) Db::val(
                "SELECT COUNT(*) FROM hq_adjustments a
                 LEFT JOIN ledger_entries e ON e.user_id = a.user_id AND e.idem_key = CONCAT('adj:req:', a.id)
                 WHERE a.status = 'applied' AND e.id IS NULL"
            );
            if ($unbooked > 0) {
                $anomalies += $unbooked;
                $detail[] = 'ajustements_non_inscrits:' . $unbooked;
            }
            $status = $anomalies === 0 ? 'ok' : 'anomalies';
        } catch (Throwable $ex) {
            $status = 'error';
            $detail[] = 'exception:' . $ex::class;
            Logger::error('reconciliation_failed', ['err' => $ex->getMessage()]);
        }

        $summary = mb_substr(implode('; ', $detail), 0, 1000);
        Db::insert('reconciliation_runs', [
            'started_at' => $started, 'finished_at' => gmdate('Y-m-d H:i:s'), 'host' => $host, 'status' => $status,
            'wallets_checked' => $wallets, 'entries_checked' => $entries, 'anomalies' => $anomalies,
            'metal_wallets' => $metalWallets, 'metal_ledger' => $metalLedger, 'summary' => $summary === '' ? null : $summary,
        ]);
        return ['status' => $status, 'wallets' => $wallets, 'entries' => $entries, 'anomalies' => $anomalies, 'summary' => $summary];
    }
}
