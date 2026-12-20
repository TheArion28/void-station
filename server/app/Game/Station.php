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
 *   Stock plein : l'extracteur est EN VEILLE (DEC-013, DEC-087) : il ne produit rien et ne consomme rien.
 * - Énergie (EnergyModel) : fonction pure de l'historique. Seules sont persistées la batterie au dernier point réglé
 *   (stations.battery / battery_at), par panne la batterie à son début (station_faults.start_battery), et les périodes de
 *   veille de l'extracteur (station_pauses). Une panne approuvée par le HQ est ACTIVÉE par le jeu à la première lecture ou au
 *   passage du cron, après revérification.
 * - Veille : une période s'ouvre quand une lecture ou une action constate extracteur lancé ET stock plein, et se ferme quand
 *   elle constate le contraire. Elle est constatée au moment de la lecture, jamais rétroactive : l'historique enregistré
 *   reste intangible, donc le calcul reste déterministe.
 * - Chaque inscription utilise la clé « ext:<joueur>:<début de fenêtre> » : un même intervalle n'est jamais payé deux fois.
 * - Journal (0.1b-8B) : les faits (game_events) et notifications sont écrits ICI, sous le verrou de la station, dans la même
 *   transaction, avec des clés tirées de ce qui s'est passé. Un fait d'extraction reprend la clé de l'écriture du registre :
 *   la somme des faits d'extraction égale la somme du registre. Une erreur du journal ne bloque jamais la station.
 * - Événement d'instabilité (0.1b-8C) : ouverture, essai de calibration, fermeture par délai et EFFET (batterie) passent ICI, sous
 *   le verrou de la station. Ordre de verrouillage unique : station, puis événement, puis portefeuille (l'événement est verrouillé
 *   avant toute écriture du registre). L'effet n'est appliqué que hors panne : la batterie d'une panne est recalculée depuis sa
 *   batterie de départ ; pendant une panne il reste en attente, puis est appliqué une seule fois à la fin de la panne.
 */
final class Station
{
    /**
     * @param string $action state | repair | extract | calibrate | settle | event_open | storage_upgrade (0.2-7)
     *   settle et event_open sont RÉSERVÉS (règlement interne, cron, outil en ligne de commande) : jamais exposés en HTTP.
     * @param mixed $arg calibrate : la valeur essayée (entier de 1 à 7, seule donnée envoyée par le client) ; event_open : 'manual' | 'auto'
     */
    public static function run(int $userId, string $action, mixed $arg = null): array
    {
        if (!in_array($action, ['state', 'repair', 'extract', 'calibrate', 'settle', 'event_open', 'guild_create', 'guild_donate', 'storage_upgrade'], true)) {
            throw new GameException('invalid_action');
        }
        // Validé AVANT toute lecture ou écriture : une valeur invalide ne coûte rien et ne règle rien
        if ($action === 'calibrate' && !InstabilityRules::validValue($arg)) {
            throw new GameException('invalid_value');
        }
        if ($action === 'event_open' && !in_array($arg, ['manual', 'auto'], true)) {
            throw new GameException('invalid_value');
        }
        // 0.2-1 : création d'une guilde, arg = ['name' => ..., 'mode' => ...] (validés ici, avant tout verrou)
        if ($action === 'guild_create') {
            if (!is_array($arg) || !GuildRules::validName($arg['name'] ?? null)) {
                throw new GameException('guild_name_invalid');
            }
            if (!GuildRules::validMode($arg['mode'] ?? null)) {
                throw new GameException('invalid_value');
            }
        }
        // 0.2-2 : don à la guilde, arg = ['amount' => entier, 'id' => identifiant de requête]
        if ($action === 'guild_donate'
            && (!is_array($arg) || !GuildRules::validDonation($arg['amount'] ?? null) || !GuildRules::validDonationId($arg['id'] ?? null))) {
            throw new GameException('invalid_value');
        }
        self::prepare($userId);

        $pdo = Db::pdo();
        for ($try = 1; ; $try++) {
            try {
                $pdo->beginTransaction();
                $result = self::locked($userId, $action, $arg);
                $pdo->commit();
                return $result;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($try < 5 && self::retryable($ex)) { // 0.2-6 : 5 essais (rafales de membres d'une même guilde)
                    usleep(random_int(20000, 80000) * $try);
                    continue;
                }
                throw $ex;
            }
        }
    }

    /**
     * Inscrit l'extraction en attente d'un joueur au registre, constate la veille et active une panne approuvée. Appelé avant et
     * après un ajustement du personnel (un débit ne doit pas être refusé pour « solde insuffisant » alors que le joueur dispose du
     * métal qu'il voit, et la veille doit se refermer dès que le stock n'est plus plein) et par le cron pour activer les pannes
     * sans attendre que le joueur se connecte.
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

    private static function locked(int $userId, string $action, mixed $arg = null): array
    {
        $s = Db::one(
            'SELECT relay_state, extractor_active, battery, UNIX_TIMESTAMP(battery_at) AS bat_ts,
                    UNIX_TIMESTAMP(repair_ready_at) AS ready_ts, UNIX_TIMESTAMP(extractor_started_at) AS started_ts,
                    UNIX_TIMESTAMP(last_extracted_at) AS last_ts, UNIX_TIMESTAMP() AS now_ts,
                    storage_level, storage_target, UNIX_TIMESTAMP(storage_ready_at) AS stor_ts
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
        $storLevel = (int) $s['storage_level'];
        $storTarget = $s['storage_target'] === null ? null : (int) $s['storage_target'];
        $storReady = $s['stor_ts'] === null ? null : (int) $s['stor_ts'];
        $startedTs = $s['started_ts'] === null ? null : (int) $s['started_ts'];

        // 0. Événement d'instabilité courant (ouvert, ou fermé avec un effet en attente), verrouillé ICI : après la station, avant
        //    toute écriture du registre (ordre de verrouillage unique : station, événement, portefeuille).
        $ev = Instability::lockCurrent($userId);

        // 1. Fin de réparation (calculée à la lecture)
        if ($relay === 'repairing' && $ready !== null && $now >= $ready) {
            Db::exec("UPDATE stations SET relay_state = 'repaired' WHERE user_id = ?", [$userId]);
            $relay = 'repaired';
            // Journal : à l'instant EXACT de la fin de réparation, pas à celui de la lecture qui la constate
            Journal::fact($userId, 'relay_repaired', 'relay:' . $ready, $ready);
            Journal::notify($userId, 'relay_repaired', 'relay:' . $ready, $ready);
        }

        // 1b. Fin des travaux du stock (0.2-7), calculée à la lecture comme la réparation. La capacité de TOUT le reste de la
        //     transaction (extraction, veille, prime, ajustement) est celle du niveau atteint. Le journal est daté de la fin exacte.
        if ($storTarget !== null && $storReady !== null && $now >= $storReady) {
            Db::exec('UPDATE stations SET storage_level = ?, storage_target = NULL, storage_ready_at = NULL WHERE user_id = ?', [$storTarget, $userId]);
            $storLevel = $storTarget;
            $storTarget = null;
            $key = 'storf:' . $userId . ':' . $storLevel;
            Journal::fact($userId, 'storage_upgraded', $key, $storReady, [$storLevel, StorageRules::capacity($storLevel)]);
            Journal::notify($userId, 'storage_upgraded', $key, $storReady, [$storLevel, StorageRules::capacity($storLevel)]);
            $storReady = null;
        }
        $cap = StorageRules::capacity($storLevel);

        // 2. Énergie : batterie réglée jusqu'à maintenant, panne terminée repliée, panne approuvée activée.
        //    Les périodes de veille déjà ENREGISTRÉES sont celles qui comptent (la veille du moment est constatée plus bas).
        //    Borne basse : la plus ancienne des deux fenêtres qui en ont besoin (recharge de la batterie depuis $batAt, et fenêtre
        //    d'extraction depuis $last, qui peut remonter avant la fin d'une panne déjà terminée).
        //    DEC-098 : le rejeu d'une panne part de son DÉBUT. Si une panne recouvre cette borne (fenêtre d'extraction ouverte en
        //    pleine panne, panne déjà terminée), la borne descend à son début, sinon une veille fermée pendant la panne serait ignorée.
        $pauses = $active ? self::pauses($userId, self::pausesFrom($userId, $last !== null ? min($batAt, $last) : $batAt)) : [];
        $fault = self::settleEnergy($userId, $now, $active, $battery, $batAt, $pauses);

        // 2b. Délai de l'événement dépassé : fermé en échec, visible dès cette lecture (sans attendre le cron)
        if ($ev !== null && $ev['status'] === 'open') {
            $ev = Instability::expire($ev, $now);
        }

        // 3. Extraction due depuis la dernière inscription : secondes ALIMENTÉES seulement
        $pending = 0;
        if ($active && $last !== null) {
            $outs = self::outages($userId, $last, $now, $pauses);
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
                        $key = 'ext:' . $userId . ':' . $last;
                        Ledger::apply($userId, $credit, 'extraction', $key, 'station', 'extractor');
                        // Même clé que l'écriture du registre : un fait par inscription, jamais deux
                        Journal::fact($userId, 'extraction', $key, $now, [$credit]);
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
        $calibration = null;
        $guild = null;
        if ($action === 'guild_create') {
            // Relais réparé exigé ; le coût (game_tunables) est débité du registre DANS cette transaction, après l'extraction réglée
            if ($relay !== 'repaired') {
                throw new GameException('relay_not_ready');
            }
            $guild = Guild::createLocked($userId, (string) $arg['name'], (string) $arg['mode']);
        } elseif ($action === 'guild_donate') {
            // Extraction déjà inscrite (étape 3) : le stock du joueur est à jour avant le débit
            $guild = GuildBank::donateLocked($userId, (int) $arg['amount'], (string) $arg['id'], $now);
        } elseif ($action === 'storage_upgrade') {
            // 0.2-7 : relais réparé exigé (comme l'extracteur). Un seul agrandissement à la fois : un double clic ou un deuxième
            // onglet trouve les travaux commencés et ne débite rien. Le coût et la durée viennent de StorageRules, jamais du client.
            if ($relay !== 'repaired') {
                throw new GameException('relay_not_ready');
            }
            if ($storTarget !== null) {
                $already = true;
            } else {
                $next = StorageRules::next($storLevel);
                if ($next === null) {
                    throw new GameException('storage_max');
                }
                $key = StorageRules::key($userId, $next['level']);
                // Extraction déjà inscrite (étape 3) : le solde est à jour. Solde insuffisant : toute la transaction est annulée.
                Ledger::apply($userId, -$next['cost'], 'storage_upgrade', $key, 'station', 'storage');
                $storTarget = $next['level'];
                $storReady = $now + $next['seconds'];
                Db::exec(
                    'UPDATE stations SET storage_target = ?, storage_ready_at = FROM_UNIXTIME(?) WHERE user_id = ?',
                    [$storTarget, $storReady, $userId]
                );
                Journal::fact($userId, 'storage_upgrade', $key, $now, [$storTarget, $next['cost']]);
            }
        } elseif ($action === 'repair') {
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
        } elseif ($action === 'calibrate') {
            // Le joueur est déjà « réglé » (extraction en attente inscrite : tout action autre que « state » inscrit). L'essai débite
            // le registre dans cette même transaction : un solde insuffisant annule tout, l'essai n'est pas compté.
            $cal = Instability::calibrate($userId, $ev, $arg, $now);
            $ev = $cal['event'];
            $calibration = ['attempt' => $cal['attempt'], 'hint' => $cal['hint'], 'closed' => $cal['closed']];
        } elseif ($action === 'event_open') {
            $ev = Instability::open($userId, (string) $arg, $now, $ev, $fault, $active, $startedTs);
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

        // 4b. Effet d'un événement fermé : appliqué ICI, une seule fois, et seulement HORS panne. Pendant une panne il reste en
        //     attente (la batterie d'une panne est recalculée depuis sa batterie de départ) ; il est appliqué dès la panne finie.
        //     Après l'extraction et l'action : la prime se calcule sur le stock à jour, et la veille ci-dessous en tient compte.
        if ($ev !== null && $ev['effect'] !== null && $ev['applied_ts'] === null && $fault === null) {
            $applied = Instability::applyEffect($userId, $ev, $now, $cap);
            $battery = $applied['battery'];
            $batAt = $now;
            $ev['applied_ts'] = $now;
        }

        // 5. Veille de l'extracteur : constatée APRÈS l'extraction et l'action (le stock et l'état « lancé » sont à jour).
        //    Ouvre une période si l'extracteur est lancé et le stock plein ; la ferme dans le cas contraire.
        if ($active) {
            self::syncPause($userId, (int) Ledger::balance($userId) >= $cap, $now, $pauses, $cap);
        }
        // Délestage de l'extracteur pendant une panne : notifié dès qu'il est constaté, daté de son début exact
        if ($fault !== null && $active) {
            $o = EnergyModel::outages((int) $fault['start_battery'], (int) $fault['ff'], (int) $fault['fu'], $now, true, $pauses);
            if ($o !== []) {
                Journal::notify($userId, 'shed', 'fault:' . (int) $fault['id'] . ':shed', $o[0][0]);
            }
        }
        $paused = $active && EnergyModel::inPause($pauses, $now);

        // 6. État renvoyé au client : métal inscrit + extraction en attente ; énergie, veille et panne
        $e = $fault !== null
            ? EnergyModel::replay((int) $fault['start_battery'], (int) $fault['ff'], (int) $fault['fu'], $now, $active, $pauses)
            : EnergyModel::nominal($battery, $active && !$paused);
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
                // Délesté : il devrait consommer (lancé, pas en veille) et l'énergie ne suffit plus
                'shed' => $active && !$paused && !$e['extractor'],
                'paused' => $paused,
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
        // 0.2-7 : stock (noms de clés uniques dans la réponse, voir plus haut)
        $next = $storTarget === null ? StorageRules::next($storLevel) : null;
        $out['storage'] = [
            'tier' => $storLevel,
            'tier_max' => StorageRules::MAX_LEVEL,
            'next_tier' => $next['level'] ?? null,
            'next_capacity' => $next['capacity'] ?? null,
            'upgrade_cost' => $next['cost'] ?? null,
            'upgrade_seconds' => $next['seconds'] ?? null,
            'works_tier' => $storTarget,
            'works_capacity' => $storTarget === null ? null : StorageRules::capacity($storTarget),
            'works_left' => $storReady === null ? 0 : max(0, $storReady - $now),
        ];
        // Résumé de l'événement (jamais la cible) : le front relit GET /api/event quand il change
        $out['event'] = Instability::summary($ev, $now);
        if ($action !== 'state') {
            $out['already'] = $already;
        }
        if ($calibration !== null) {
            $out['calibration'] = $calibration;
        }
        if ($guild !== null) {
            $out[$action === 'guild_donate' ? 'donation' : 'guild_created'] = $guild;
        }
        return $out;
    }

    /**
     * Périodes de veille d'un joueur qui recouvrent [$from, +∞[ : intervalles [début, fin[ en secondes UNIX, fin null = en cours.
     * @return list<array{0:int,1:int|null}>
     */
    private static function pauses(int $userId, int $from): array
    {
        $out = [];
        foreach (Db::all(
            'SELECT UNIX_TIMESTAMP(paused_from) AS a, UNIX_TIMESTAMP(paused_until) AS b FROM station_pauses
             WHERE user_id = ? AND (paused_until IS NULL OR paused_until > FROM_UNIXTIME(?)) ORDER BY paused_from',
            [$userId, $from]
        ) as $r) {
            $out[] = [(int) $r['a'], $r['b'] === null ? null : (int) $r['b']];
        }
        return $out;
    }

    /**
     * Borne basse de lecture des veilles (DEC-098) : $from, abaissée au début de la plus ancienne panne activée de ce joueur qui se
     * termine après $from (son rejeu part de son début). Sans panne qui recouvre $from : $from inchangé.
     */
    private static function pausesFrom(int $userId, int $from): int
    {
        $ff = Db::val(
            "SELECT MIN(UNIX_TIMESTAMP(fault_from)) FROM station_faults
             WHERE user_id = ? AND status IN ('approved', 'done') AND fault_from IS NOT NULL AND fault_until > FROM_UNIXTIME(?)",
            [$userId, $from]
        );
        return $ff === null ? $from : min($from, (int) $ff);
    }

    /**
     * Ouvre ou ferme la période de veille selon que le stock est plein. Met à jour $pauses en mémoire (la période ouverte
     * commence maintenant ; la période fermée se termine maintenant). La station verrouillée par l'appelant sérialise tout.
     */
    private static function syncPause(int $userId, bool $shouldBePaused, int $now, array &$pauses, int $cap): void
    {
        $open = null;
        foreach ($pauses as $i => $p) {
            if ($p[1] === null) {
                $open = $i;
            }
        }
        if ($shouldBePaused && $open === null) {
            Db::exec('INSERT INTO station_pauses (user_id, paused_from) VALUES (?, FROM_UNIXTIME(?))', [$userId, $now]);
            $pauses[] = [$now, null];
            // Clé tirée de la période de veille enregistrée, jamais de l'heure de la lecture
            $key = 'pause:' . (int) Db::pdo()->lastInsertId();
            Journal::fact($userId, 'storage_full', $key, $now, [$cap]);
            Journal::notify($userId, 'storage_full', $key, $now, [$cap]);
        } elseif (!$shouldBePaused && $open !== null) {
            Db::exec('UPDATE station_pauses SET paused_until = FROM_UNIXTIME(?) WHERE user_id = ? AND paused_until IS NULL', [$now, $userId]);
            $pauses[$open][1] = $now;
        }
    }

    /**
     * Règle la batterie jusqu'à $now et gère le cycle de vie de la panne : repli d'une panne terminée, activation d'une panne
     * approuvée. Met à jour $battery et $batAt (passés par référence). Retourne la panne EN COURS (avec ses instants), ou null.
     * Aucun verrou supplémentaire : la ligne de la station, verrouillée par l'appelant, sérialise tout pour ce joueur.
     * @param list<array{0:int,1:int|null}> $pauses périodes de veille enregistrées
     * @return array{id:int, ff:int, fu:int, start_battery:int}|null
     */
    private static function settleEnergy(int $userId, int $now, bool $active, int &$battery, int &$batAt, array $pauses): ?array
    {
        $rows = Db::all(
            "SELECT id, user_id, duration_min, requested_by, decided_by, UNIX_TIMESTAMP(decided_at) AS decided_ts,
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
            $r = EnergyModel::replay((int) $current['start_battery'], (int) $current['ff'], $fu, $now, $active, $pauses);
            $battery = $r['battery'];
            $batAt = $fu + intdiv($now - $fu, 60) * 60;
            Db::exec("UPDATE station_faults SET status = 'done' WHERE id = ? AND status = 'approved'", [(int) $current['id']]);
            Db::exec('UPDATE stations SET battery = ?, battery_at = FROM_UNIXTIME(?) WHERE user_id = ?', [$battery, $batAt, $userId]);
            self::journalFaultEnd($userId, $current, $active, $pauses);
            $current = null;
        }

        if ($current !== null) {
            return [
                'id' => (int) $current['id'], 'ff' => (int) $current['ff'], 'fu' => (int) $current['fu'],
                'start_battery' => (int) $current['start_battery'],
            ];
        }

        // Hors panne : recharge nominale par minutes ENTIÈRES ; chaque minute compte selon que l'extracteur consomme à son début
        $minutes = intdiv(max(0, $now - $batAt), 60);
        if ($minutes > 0) {
            $battery = EnergyModel::nominalBatteryPaused($battery, $batAt, $batAt + $minutes * 60, $active, $pauses);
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
        if ($n !== 1) {
            return null;
        }
        $userId = (int) $f['user_id'];
        Journal::fact($userId, 'fault_started', 'fault:' . $id . ':start', $now, [$id, (int) $f['duration_min']]);
        Journal::notify($userId, 'fault_started', 'fault:' . $id . ':start', $now, [(int) $f['duration_min']]);
        return ['id' => $id, 'ff' => $now, 'fu' => $until, 'start_battery' => $battery];
    }

    /**
     * Fin de panne constatée : faits « fin de panne » et « délestage » (minutes EXACTES de délestage de l'extracteur, tirées du
     * même modèle que l'extraction), notifications associées. Datés de la fin exacte de la panne (début du délestage pour la
     * notification de délestage, si elle n'a pas déjà été déposée pendant la panne).
     * @param list<array{0:int,1:int|null}> $pauses
     */
    private static function journalFaultEnd(int $userId, array $f, bool $active, array $pauses): void
    {
        $id = (int) $f['id'];
        $ff = (int) $f['ff'];
        $fu = (int) $f['fu'];
        $outages = EnergyModel::outages((int) $f['start_battery'], $ff, $fu, $fu, $active, $pauses);
        $shed = 0;
        foreach ($outages as [$a, $b]) {
            $shed += max(0, min($b, $fu) - max($a, $ff));
        }
        Journal::fact($userId, 'fault_ended', 'fault:' . $id . ':end', $fu, [$id, intdiv($shed, 60)]);
        if ($shed > 0) {
            Journal::fact($userId, 'shed', 'fault:' . $id . ':shed', $fu, [intdiv($shed, 60), $shed]);
            Journal::notify($userId, 'shed', 'fault:' . $id . ':shed', $outages[0][0]);
        }
        Journal::notify($userId, 'fault_ended', 'fault:' . $id . ':end', $fu, [intdiv($shed, 60)]);
    }

    /**
     * Intervalles délestés (secondes UNIX) qui recouvrent la fenêtre d'extraction [$from, $now[ : ceux des pannes de ce joueur
     * actives ou terminées dont la fin est postérieure à $from. L'extracteur ne peut pas démarrer en pleine panne : il était donc
     * lancé pendant toute la fenêtre ; les périodes de veille, elles, n'entraînent aucun délestage.
     * @param list<array{0:int,1:int|null}> $pauses
     * @return list<array{0:int,1:int}>
     */
    private static function outages(int $userId, int $from, int $now, array $pauses): array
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
            foreach (EnergyModel::outages((int) $f['start_battery'], (int) $f['ff'], (int) $f['fu'], $now, true, $pauses) as $o) {
                $all[] = $o;
            }
        }
        usort($all, static fn (array $x, array $y): int => $x[0] <=> $y[0]);
        return $all;
    }

    private static function retryable(Throwable $ex): bool
    {
        // 0.2-6 : 1020 (« record has changed since last read », MariaDB 11.6+ avec innodb_snapshot_isolation) se rejoue comme un interblocage
        return $ex instanceof PDOException && in_array((int) ($ex->errorInfo[1] ?? 0), [1213, 1205, 1020], true);
    }
}
