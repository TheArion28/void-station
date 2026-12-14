<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/** Lectures de contrôle sur l'économie, affichées au tableau de bord et dans la page Économie. */
final class EconomyStats
{
    public static function lastReconciliation(): ?array
    {
        return Db::one(
            'SELECT id, started_at, finished_at, host, status, wallets_checked, entries_checked, anomalies, metal_wallets, metal_ledger, summary
             FROM reconciliation_runs ORDER BY id DESC LIMIT 1'
        );
    }

    public static function openCount(): int
    {
        return (int) Db::val("SELECT COUNT(*) FROM hq_adjustments WHERE status IN ('pending', 'approved')");
    }

    /**
     * Recoupement côté HQ : toute demande « appliquée » doit avoir une approbation journalisée (chaîne signée du HQ).
     * Un écart signifie qu'une ligne a été écrite en base sans passer par le HQ. Comparaison en PHP (pas de collation à mélanger).
     */
    public static function unbacked(): int
    {
        $applied = Db::col("SELECT id FROM hq_adjustments WHERE status = 'applied' ORDER BY id DESC LIMIT 5000");
        if ($applied === []) {
            return 0;
        }
        $audited = Db::col(
            "SELECT target_id FROM hq_audit_log WHERE action = 'economy.adjust.approve' AND result = 'ok' AND target_type = 'adjustment' ORDER BY seq DESC LIMIT 20000"
        );
        $known = array_flip(array_map('strval', $audited));
        $missing = 0;
        foreach ($applied as $id) {
            if (!isset($known[(string) $id])) {
                $missing++;
            }
        }
        return $missing;
    }
}
