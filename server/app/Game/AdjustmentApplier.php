<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use App\Core\Logger;
use Throwable;

/**
 * Application des ajustements approuvés par le HQ. Seul le JEU détient la clé du registre : c'est donc lui, et lui seul,
 * qui inscrit le métal (acteur « staff »). Il REVÉRIFIE tout ce que le HQ lui transmet :
 *   - deux comptes distincts (demandeur et approbateur) ;
 *   - montant dans les limites, plafond quotidien global, approbation encore fraîche, joueur actif.
 * Aucun verrou SELECT ... FOR UPDATE sur la table du HQ : le verrou est l'UPDATE atomique du statut.
 * Appelé par le cron, sous le verrou MariaDB 'voidstation_cron' (une seule exécution à la fois).
 */
final class AdjustmentApplier
{
    /** @return array{applied:int, failed:int, expired:int} */
    public static function applyApproved(): array
    {
        $out = ['applied' => 0, 'failed' => 0, 'expired' => 0];

        // Demandes jamais traitées : elles expirent
        $out['expired'] = Db::exec("UPDATE hq_adjustments SET status = 'expired' WHERE status = 'pending' AND expires_at < UTC_TIMESTAMP()");

        $rows = Db::all(
            'SELECT id, user_id, delta, requested_by, decided_by,
                    (decided_at IS NULL OR decided_at < UTC_TIMESTAMP() - INTERVAL ' . AdjustmentRules::APPLY_WINDOW . " SECOND) AS stale
             FROM hq_adjustments WHERE status = 'approved' ORDER BY id LIMIT 20"
        );
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $code = self::refusal($r);
            if ($code !== null) {
                self::fail($id, $code);
                $out['failed']++;
                continue;
            }
            $result = self::apply($r);
            if ($result === 'applied') {
                $out['applied']++;
            } elseif ($result === 'failed') {
                $out['failed']++;
            }
        }
        return $out;
    }

    /** Raison de refus décidée par le jeu lui-même, ou null. */
    private static function refusal(array $r): ?string
    {
        if ($r['requested_by'] === null || $r['decided_by'] === null || (int) $r['requested_by'] === (int) $r['decided_by']) {
            return 'same_person';
        }
        if (AdjustmentRules::amountError((int) $r['delta']) !== null) {
            return 'amount';
        }
        if ((int) $r['stale'] === 1) {
            return 'stale';
        }
        if (!Db::val("SELECT 1 FROM users WHERE id = ? AND status = 'active'", [(int) $r['user_id']])) {
            return 'player_inactive';
        }
        $used = (int) Db::val(
            "SELECT COALESCE(SUM(ABS(delta)), 0) FROM hq_adjustments
             WHERE status = 'applied' AND applied_at > UTC_TIMESTAMP() - INTERVAL " . AdjustmentRules::WINDOW . ' SECOND'
        );
        if ($used + abs((int) $r['delta']) > AdjustmentRules::DAILY_MAX) {
            return 'daily_cap';
        }
        return null;
    }

    /**
     * Règle la station du joueur : inscrit son extraction en attente et constate la veille de l'extracteur. Un échec ne bloque
     * jamais l'ajustement (il est alors évalué sur le solde inscrit) mais est journalisé.
     */
    private static function settleStation(int $userId, int $id, string $when): void
    {
        try {
            Station::settle($userId);
        } catch (Throwable $ex) {
            Logger::error('adjustment_settle_failed', ['id' => $id, 'when' => $when, 'err' => $ex->getMessage()]);
        }
    }

    /** @return string applied | failed | skipped | error */
    private static function apply(array $r): string
    {
        $id = (int) $r['id'];
        // AVANT : le joueur voit son extraction « en attente » (pas encore inscrite au registre). On l'inscrit d'abord : un débit ne
        // doit pas être refusé pour solde insuffisant alors que le joueur dispose du métal qu'il voit.
        self::settleStation((int) $r['user_id'], $id, 'before');
        $pdo = Db::pdo();
        try {
            $pdo->beginTransaction();
            // Le statut sert de verrou : un seul exécutant peut passer de « approved » à « applied »
            $n = Db::exec("UPDATE hq_adjustments SET status = 'applied', applied_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'approved'", [$id]);
            if ($n !== 1) {
                $pdo->rollBack();
                return 'skipped';
            }
            // Clé d'idempotence propre à la demande : même en cas de reprise après incident, le métal n'est jamais inscrit deux fois
            $res = Ledger::apply((int) $r['user_id'], (int) $r['delta'], 'adjustment', 'adj:req:' . $id, 'adjustment', (string) $id, 'staff', (int) $r['decided_by']);
            Db::exec('UPDATE hq_adjustments SET ledger_seq = ? WHERE id = ?', [(int) $res['seq'], $id]);
            $pdo->commit();
            // APRÈS : si le débit a libéré de la place, la veille de l'extracteur se referme tout de suite (DEC-087)
            self::settleStation((int) $r['user_id'], $id, 'after');
            return 'applied';
        } catch (LedgerException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            self::fail($id, $ex->errorCode);
            return 'failed';
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Incident technique : la demande reste « approved » et sera reprise à la minute suivante (jusqu'à péremption)
            Logger::error('adjustment_apply_error', ['id' => $id, 'err' => $ex->getMessage()]);
            return 'error';
        }
    }

    private static function fail(int $id, string $code): void
    {
        Db::exec(
            "UPDATE hq_adjustments SET status = 'failed', result_code = ?, applied_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'approved'",
            [mb_substr($code, 0, 40), $id]
        );
    }
}
