<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use PDOException;
use Throwable;

/**
 * Station d'un joueur : relais à réparer, puis extracteur de métal (Alpha 0.1a), avec énergie et pannes (Alpha 0.1b).
 *
 * - Toute lecture et toute action passent par une transaction qui verrouille la station (puis le portefeuille).
 *   Ordre de verrouillage unique : station, puis wallet. Aucun interblocage possible avec Ledger::apply seul.
 * - Le temps vient UNIQUEMENT de MariaDB (UNIX_TIMESTAMP()), identique pour les deux VM (G3).
 * - L'extraction est « paresseuse » : due par unités entières de 30 s ALIMENTÉES, depuis la dernière inscription.
 *   Les secondes où l'extracteur est délesté par une panne ne comptent pas (pas de rattrapage, feuille d'économie).
 *   Elle n'est INSCRITE au registre que par blocs (Rules::mustBook) ; le métal « en attente » est ajouté à ce que le joueur voit.
 *   Stock plein : l'extracteur est en pause (DEC-013). Retour après 24 h : plafonné.
 * - Énergie (EnergyModel) : fonction pure de l'historique. Seules sont persistées la batterie au dernier point réglé
 *   (stations.battery / battery_at) et, par panne, la batterie à son début (station_faults.start_battery).
 *   Une panne approuvée par le HQ est ACTIVÉE par le jeu à la première lecture ou au passage du cron, après revérification.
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
     * Inscrit l'extraction en attente d'un joueur au registre et active une panne approuvée. Appelé avant un ajustement du
     * personnel (un débit ne doit pas être refusé pour « solde insuffisant » alors que le joueur dispose du métal qu'il voit)
     * et par le cron pour activer les pannes sans attendre que le joueur se connecte.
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
            'SELECT relay_state, extractor_active, battery, UNIX_TIMESTAMP(battery_at) AS bat_ts,
                    UNIX_TIMESTAMP(repair_ready_at) AS ready_ts,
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
        $battery = (int) $s['battery'];
        $batAt = (int) $s['bat_ts'];
        $cap = Ledger::capacity();

        // 1. Fin de réparation (calculée à la lecture)
        if ($relay === 'repairing' && $ready !== null && $now >= $ready) {
            Db::exec("UPDATE stations SET relay_state = 'repaired' WHERE user_id = ?", [$userId]);
            $relay = 'repaired';
        }

        // 2. Énergie : batterie réglée jusqu'à maintenant, panne terminée repliée, panne approuvée activée
        $fault = self::settleEnergy($userId, $now, $active, $battery, $batAt);

        // 3. Extraction due depuis la dernière inscription : secondes ALIMENTÉES seulement
        $pending = 0;
        if ($active && $last !== null) {
            $outs = self::outages($userId, $last, $now);
            $units = intdiv(EnergyModel::poweredSeconds($last, $now, $outs), Rules::EXTRACT_SECONDS_PER_UNIT);
            if ($units > 0) {
                // Lecture simple : le verrou du portefeuille n'est pris que si l'on va écrire
                $balance = (int) Db::val('SELECT metal FROM wallets WHERE user_id = ?', [$userId]);
                if (Rules::mustBook($action, $units, max(0, $cap - $balance))) {
                    $balance = (int) Db::val('SELECT metal FROM wallets WHERE user_id = ? FOR UPDATE', [$userId]);
                    $room = max(0, $cap - $balance);
                    if ($units <= $room) {
                        $credit = $units;
                        // La fenêtre avance du temps ALIMENTÉ consommé : elle saute les intervalles délestés
                        $newLast = EnergyModel::advanceWindow($last, $units * Rules::EXTRACT_SECONDS_PER_UNIT, $outs);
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

        // 4. Action demandée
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
            } elseif ($fault !== null) {
                // Pas de démarrage en pleine panne : la batterie changerait de régime au milieu du calcul
                throw new GameException('fault_active');
            } else {
                // La batterie est réglée jusqu'à maintenant avec l'ancien régime ; le nouveau part de cet instant exact
                Db::exec(
                    'UPDATE stations SET extractor_active = 1, extractor_started_at = FROM_UNIXTIME(?), last_extracted_at = FROM_UNIXTIME(?),
                            battery_at = FROM_UNIXTIME(?) WHERE user_id = ?',
                    [$now, $now, $now, $userId]
                );
                $active = true;
            }
        }

        // 5. État renvoyé au client : métal inscrit + extraction en attente ; énergie et panne
        $e = $fault !== null
            ? EnergyModel::replay((int) $fault['start_battery'], (int) $fault['ff'], (int) $fault['fu'], $now, $active)
            : EnergyModel::nominal($battery, $active);
        $production = EnergyModel::production($e['degraded']);
        $metal = (int) Ledger::balance($userId) + $pending;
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
                'shed' => $active && !$e['extractor'],
            ],
            'energy' => [
                'production' => $production,
                'demand' => $e['demand'],
                'margin' => $production - $e['demand'],
                'lighting' => $e['lighting'],
                // Noms de cles UNIQUES dans toute la reponse : les tests extraient les valeurs par motif, sur la derniere occurrence
                'battery' => [
                    'stored' => $e['battery'],
                    'max' => EnergyModel::BATTERY_CAPACITY,
                    'percent' => intdiv($e['battery'] * 100, EnergyModel::BATTERY_CAPACITY),
                ],
                'fault' => [
                    'ongoing' => $e['degraded'],
                    'ends_in' => $fault !== null ? max(0, (int) $fault['fu'] - $now) : 0,
                ],
            ],
        ];
        if ($action !== 'state') {
            $out['already'] = $already;
        }
        return $out;
    }

    /**
     * Règle la batterie jusqu'à $now et gère le cycle de vie de la panne : repli d'une panne terminée, activation d'une panne
     * approuvée. Met à jour $battery et $batAt (passés par référence). Retourne la panne EN COURS (avec ses instants), ou null.
     * Aucun verrou supplémentaire : la ligne de la station, verrouillée par l'appelant, sérialise tout pour ce joueur.
     * @return array{id:int, ff:int, fu:int, start_battery:int}|null
     */
    private static function settleEnergy(int $userId, int $now, bool $active, int &$battery, int &$batAt): ?array
    {
        $rows = Db::all(
            "SELECT id, duration_min, requested_by, decided_by, UNIX_TIMESTAMP(decided_at) AS decided_ts,
                    UNIX_TIMESTAMP(fault_from) AS ff, UNIX_TIMESTAMP(fault_until) AS fu, start_battery
             FROM station_faults WHERE user_id = ? AND status = 'approved' ORDER BY id",
            [$userId]
        );
        $current = null;
        $toActivate = null;
        foreach ($rows as $f) {
            if ($f['ff'] === null) {
                $toActivate ??= $f;
            } else {
                $current = $f;
            }
        }

        // Panne terminée : la batterie est repliée (recharge nominale incluse) et la panne marquée « terminée »
        if ($current !== null && $now >= (int) $current['fu']) {
            $fu = (int) $current['fu'];
            $r = EnergyModel::replay((int) $current['start_battery'], (int) $current['ff'], $fu, $now, $active);
            $battery = $r['battery'];
            $batAt = $fu + intdiv($now - $fu, 60) * 60;
            Db::exec("UPDATE station_faults SET status = 'done' WHERE id = ? AND status = 'approved'", [(int) $current['id']]);
            Db::exec('UPDATE stations SET battery = ?, battery_at = FROM_UNIXTIME(?) WHERE user_id = ?', [$battery, $batAt, $userId]);
            $current = null;
        }

        if ($current !== null) {
            return [
                'id' => (int) $current['id'], 'ff' => (int) $current['ff'], 'fu' => (int) $current['fu'],
                'start_battery' => (int) $current['start_battery'],
            ];
        }

        // Hors panne : recharge nominale par minutes ENTIÈRES (l'extracteur voulu est constant depuis batAt)
        $minutes = intdiv(max(0, $now - $batAt), 60);
        if ($minutes > 0) {
            $battery = EnergyModel::nominalBattery($battery, $minutes, $active);
            $batAt += $minutes * 60;
            Db::exec('UPDATE stations SET battery = ?, battery_at = FROM_UNIXTIME(?) WHERE user_id = ?', [$battery, $batAt, $userId]);
        }

        return $toActivate === null ? null : self::activate($toActivate, $now, $battery);
    }

    /** Active une panne approuvée par le HQ, après avoir REVÉRIFIÉ ce qu'il transmet. Retourne la panne en cours, ou null (refus). */
    private static function activate(array $f, int $now, int $battery): ?array
    {
        $id = (int) $f['id'];
        $refusal = null;
        if ($f['requested_by'] === null || $f['decided_by'] === null || (int) $f['requested_by'] === (int) $f['decided_by']) {
            $refusal = 'same_person';
        } elseif (!EnergyModel::validDuration((int) $f['duration_min'])) {
            $refusal = 'duration';
        } elseif ($f['decided_ts'] === null || $now - (int) $f['decided_ts'] > FaultRules::APPLY_WINDOW) {
            $refusal = 'stale';
        } elseif ((int) Db::val(
            "SELECT COUNT(*) FROM station_faults WHERE status = 'approved' AND fault_from IS NOT NULL AND fault_until > FROM_UNIXTIME(?)",
            [$now]
        ) >= FaultRules::MAX_ACTIVE) {
            $refusal = 'cap';
        }

        if ($refusal !== null) {
            Db::exec(
                "UPDATE station_faults SET status = 'failed', result_code = ? WHERE id = ? AND status = 'approved' AND fault_from IS NULL",
                [$refusal, $id]
            );
            return null;
        }

        $until = $now + (int) $f['duration_min'] * 60;
        $n = Db::exec(
            "UPDATE station_faults SET fault_from = FROM_UNIXTIME(?), fault_until = FROM_UNIXTIME(?), start_battery = ?
             WHERE id = ? AND status = 'approved' AND fault_from IS NULL",
            [$now, $until, $battery, $id]
        );
        return $n === 1 ? ['id' => $id, 'ff' => $now, 'fu' => $until, 'start_battery' => $battery] : null;
    }

    /**
     * Intervalles délestés (secondes UNIX) qui recouvrent la fenêtre d'extraction [$from, $now[ : ceux des pannes de ce joueur
     * actives ou terminées dont la fin est postérieure à $from. L'extracteur ne peut pas démarrer en pleine panne : il était donc
     * voulu pendant toute la fenêtre.
     * @return list<array{0:int,1:int}>
     */
    private static function outages(int $userId, int $from, int $now): array
    {
        $rows = Db::all(
            "SELECT UNIX_TIMESTAMP(fault_from) AS ff, UNIX_TIMESTAMP(fault_until) AS fu, start_battery
             FROM station_faults
             WHERE user_id = ? AND status IN ('approved', 'done') AND fault_from IS NOT NULL
               AND fault_until > FROM_UNIXTIME(?) AND fault_from < FROM_UNIXTIME(?)
             ORDER BY fault_from",
            [$userId, $from, $now]
        );
        $all = [];
        foreach ($rows as $f) {
            foreach (EnergyModel::outages((int) $f['start_battery'], (int) $f['ff'], (int) $f['fu'], $now, true) as $o) {
                $all[] = $o;
            }
        }
        usort($all, static fn (array $x, array $y): int => $x[0] <=> $y[0]);
        return $all;
    }

    private static function retryable(Throwable $ex): bool
    {
        return $ex instanceof PDOException && in_array((int) ($ex->errorInfo[1] ?? 0), [1213, 1205], true);
    }
}
