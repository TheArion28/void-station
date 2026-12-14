<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use PDOException;
use Throwable;

/**
 * Station d'un joueur : relais à réparer, puis extracteur de métal (Alpha 0.1a).
 *
 * - Toute lecture et toute action passent par une transaction qui verrouille la station (puis le portefeuille).
 *   Ordre de verrouillage unique : station, puis wallet. Aucun interblocage possible avec Ledger::apply seul.
 * - Le temps vient UNIQUEMENT de MariaDB (UNIX_TIMESTAMP()), identique pour les deux VM (G3).
 * - L'extraction est « paresseuse » : due par unités entières de 30 s, depuis la dernière inscription.
 *   Elle n'est INSCRITE au registre que par blocs (Rules::mustBook) : une lecture ne crée pas d'écriture tant qu'un bloc
 *   complet n'est pas dû. Le métal « en attente » est ajouté à ce que le joueur voit (DEC-047, DEC-065).
 *   Stock plein : l'extracteur est en pause, rien ne s'accumule (DEC-013). Retour après 24 h : plafonné.
 * - Chaque inscription utilise la clé « ext:<joueur>:<début de fenêtre> » : un même intervalle n'est jamais payé deux fois.
 */
final class Station
{
    /** @param string $action state | repair | extract | settle (réservé : règlement interne, jamais exposé en HTTP) */
    public static function run(int $userId, string $action): array
    {
        if (!in_array($action, ['state', 'repair', 'extract', 'settle'], true)) {
            throw new GameException('invalid_action');
        }
        self::prepare($userId);

        $pdo = Db::pdo();
        for ($try = 1; ; $try++) {
            try {
                $pdo->beginTransaction();
                $result = self::locked($userId, $action);
                $pdo->commit();
                return $result;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($try < 3 && self::retryable($ex)) {
                    usleep(random_int(20000, 80000) * $try);
                    continue;
                }
                throw $ex;
            }
        }
    }

    /**
     * Inscrit l'extraction en attente d'un joueur au registre. Appelé avant un ajustement du personnel : un débit ne doit
     * pas être refusé pour « solde insuffisant » alors que le joueur dispose du métal qu'il voit.
     */
    public static function settle(int $userId): void
    {
        self::run($userId, 'settle');
    }

    private static function prepare(int $userId): void
    {
        if (!Db::val("SELECT 1 FROM users WHERE id = ? AND status = 'active'", [$userId])) {
            throw new GameException('no_user');
        }
        if (Ledger::balance($userId) === null) {
            Ledger::openAccount($userId);
        }
        Db::exec('INSERT INTO stations (user_id) VALUES (?) ON DUPLICATE KEY UPDATE user_id = user_id', [$userId]);
    }

    private static function locked(int $userId, string $action): array
    {
        $s = Db::one(
            'SELECT relay_state, extractor_active, UNIX_TIMESTAMP(repair_ready_at) AS ready_ts,
                    UNIX_TIMESTAMP(last_extracted_at) AS last_ts, UNIX_TIMESTAMP() AS now_ts
             FROM stations WHERE user_id = ? FOR UPDATE',
            [$userId]
        );
        if ($s === null) {
            throw new GameException('no_station');
        }
        $now = (int) $s['now_ts'];
        $relay = (string) $s['relay_state'];
        $ready = $s['ready_ts'] === null ? null : (int) $s['ready_ts'];
        $active = (int) $s['extractor_active'] === 1;
        $last = $s['last_ts'] === null ? null : (int) $s['last_ts'];
        $cap = Ledger::capacity();

        // 1. Fin de réparation (calculée à la lecture)
        if ($relay === 'repairing' && $ready !== null && $now >= $ready) {
            Db::exec("UPDATE stations SET relay_state = 'repaired' WHERE user_id = ?", [$userId]);
            $relay = 'repaired';
        }

        // 2. Extraction due depuis la dernière inscription
        $pending = 0;
        if ($active && $last !== null) {
            $units = intdiv(max(0, $now - $last), Rules::EXTRACT_SECONDS_PER_UNIT);
            if ($units > 0) {
                // Lecture simple : le verrou du portefeuille n'est pris que si l'on va écrire
                $balance = (int) Db::val('SELECT metal FROM wallets WHERE user_id = ?', [$userId]);
                if (Rules::mustBook($action, $units, max(0, $cap - $balance))) {
                    $balance = (int) Db::val('SELECT metal FROM wallets WHERE user_id = ? FOR UPDATE', [$userId]);
                    $room = max(0, $cap - $balance);
                    if ($units <= $room) {
                        $credit = $units;
                        $newLast = $last + $units * Rules::EXTRACT_SECONDS_PER_UNIT;
                    } else {
                        // Stock plein ou presque : on crédite ce qui rentre et l'extracteur repart de maintenant
                        $credit = $room;
                        $newLast = $now;
                    }
                    if ($credit > 0) {
                        Ledger::apply($userId, $credit, 'extraction', 'ext:' . $userId . ':' . $last, 'station', 'extractor');
                    }
                    Db::exec('UPDATE stations SET last_extracted_at = FROM_UNIXTIME(?) WHERE user_id = ?', [$newLast, $userId]);
                    $last = $newLast;
                } else {
                    // Pas d'écriture : mustBook garantit ici units < place restante et units < un bloc
                    $pending = $units;
                }
            }
        }

        // 3. Action demandée
        $already = false;
        if ($action === 'repair') {
            if ($relay === 'broken') {
                // Lève insufficient_funds : toute la transaction est annulée, rien n'est débité ni modifié
                Ledger::apply($userId, -Rules::REPAIR_COST, 'repair_relay', 'repair_relay:' . $userId, 'station', 'relay');
                $ready = $now + Rules::REPAIR_SECONDS;
                Db::exec(
                    "UPDATE stations SET relay_state = 'repairing', repair_started_at = FROM_UNIXTIME(?), repair_ready_at = FROM_UNIXTIME(?) WHERE user_id = ?",
                    [$now, $ready, $userId]
                );
                $relay = 'repairing';
            } else {
                $already = true; // double clic, deuxième onglet : aucun second débit
            }
        } elseif ($action === 'extract') {
            if ($relay !== 'repaired') {
                throw new GameException('relay_not_ready');
            }
            if ($active) {
                $already = true;
            } else {
                Db::exec(
                    'UPDATE stations SET extractor_active = 1, extractor_started_at = FROM_UNIXTIME(?), last_extracted_at = FROM_UNIXTIME(?) WHERE user_id = ?',
                    [$now, $now, $userId]
                );
                $active = true;
            }
        }

        // 4. État renvoyé au client : métal inscrit + extraction en attente
        $metal = (int) Ledger::balance($userId) + $pending;
        $demand = Rules::POWER_COMMAND + ($active ? Rules::POWER_EXTRACTOR : 0);
        $out = [
            'metal' => $metal,
            'capacity' => $cap,
            'relay' => [
                'state' => $relay,
                'seconds_left' => ($relay === 'repairing' && $ready !== null) ? max(0, $ready - $now) : 0,
                'cost' => Rules::REPAIR_COST,
            ],
            'extractor' => [
                'active' => $active,
                'rate_per_min' => Rules::EXTRACT_RATE_PER_MIN,
                'full' => $active && $metal >= $cap,
                'pending' => $pending,
            ],
            'energy' => [
                'production' => Rules::POWER_REACTOR,
                'demand' => $demand,
                'margin' => Rules::POWER_REACTOR - $demand,
            ],
        ];
        if ($action !== 'state') {
            $out['already'] = $already;
        }
        return $out;
    }

    private static function retryable(Throwable $ex): bool
    {
        return $ex instanceof PDOException && in_array((int) ($ex->errorInfo[1] ?? 0), [1213, 1205], true);
    }
}
