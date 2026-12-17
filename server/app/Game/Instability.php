<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use App\Core\Logger;
use RuntimeException;
use Throwable;

/**
 * Événement d'instabilité énergétique (Alpha 0.1b-8C) : ouverture, calibration, fermeture, effet, vue du joueur.
 *
 * - TOUT passe par Station::run, sous le verrou de la station (ordre unique : station, puis événement, puis portefeuille).
 *   Cette classe ne verrouille jamais la station elle-même : elle reçoit l'événement déjà verrouillé et les valeurs lues sous
 *   le verrou. Les règles pures sont dans InstabilityRules.
 * - Le serveur décide de tout : cible cachée (jamais envoyée avant la fin), coût, durée, résultat, effet. Le client ne propose
 *   qu'une valeur.
 * - Une fermeture pose l'EFFET (batterie pleine + prime, ou batterie vidée). L'effet n'est appliqué que HORS PANNE (la batterie
 *   d'une panne est recalculée depuis sa batterie de départ) ; il reste en attente jusqu'à la fin de la panne, puis est appliqué
 *   une seule fois (effect_applied_at, et clé d'idempotence du registre pour la prime).
 * - Journal (jamais bloquant) : event_opened, calibration, event_succeeded / event_failed, event_effect. Les essais ne sont pas des
 *   « résultats » du rapport de retour.
 */
final class Instability
{
    private const COLS = 'id, user_id, origin, status, is_open, target, attempts, try1, try2, try3, outcome, effect,
        UNIX_TIMESTAMP(opened_at) AS opened_ts, UNIX_TIMESTAMP(expires_at) AS expires_ts,
        UNIX_TIMESTAMP(closed_at) AS closed_ts, UNIX_TIMESTAMP(effect_applied_at) AS applied_ts';

    private const TRY_COLUMN = [1 => 'try1', 2 => 'try2', 3 => 'try3'];

    /**
     * Événement courant du joueur (ouvert, ou fermé avec un effet encore en attente), VERROUILLÉ. Appelé au tout début de
     * Station::locked, avant tout verrou du portefeuille (ordre : station, événement, portefeuille).
     * Lecture sans verrou d'abord : pas d'événement, pas de verrou (aucun verrou d'intervalle sur l'index pour chaque lecture).
     * @return array<string,mixed>|null
     */
    public static function lockCurrent(int $userId): ?array
    {
        $id = Db::val(
            'SELECT id FROM station_events WHERE user_id = ? AND (is_open = 1 OR (effect IS NOT NULL AND effect_applied_at IS NULL))
             ORDER BY id DESC LIMIT 1',
            [$userId]
        );
        if ($id === null) {
            return null;
        }
        return Db::one('SELECT ' . self::COLS . ' FROM station_events WHERE id = ? FOR UPDATE', [(int) $id]);
    }

    /**
     * Délai dépassé : l'événement se ferme en ÉCHEC, daté de son expiration exacte (jamais de l'heure de la lecture). Visible dès
     * la première lecture après le délai, même avant le passage du cron.
     * @param array<string,mixed> $ev événement ouvert, verrouillé
     * @return array<string,mixed> l'événement fermé
     */
    public static function expire(array $ev, int $now): array
    {
        if ($ev['status'] !== 'open' || $now < (int) $ev['expires_ts']) {
            return $ev;
        }
        $at = (int) $ev['expires_ts'];
        $n = Db::exec(
            "UPDATE station_events SET status = 'failed', is_open = NULL, closed_at = FROM_UNIXTIME(?), outcome = 'timeout', effect = 'failure'
             WHERE id = ? AND is_open = 1",
            [$at, (int) $ev['id']]
        );
        if ($n !== 1) {
            throw new RuntimeException('event_conflict');
        }
        $ev['status'] = 'failed';
        $ev['is_open'] = null;
        $ev['outcome'] = 'timeout';
        $ev['effect'] = 'failure';
        $ev['closed_ts'] = $at;
        self::journalEnd((int) $ev['user_id'], (int) $ev['id'], false, (int) $ev['attempts'], 2, $at);
        return $ev;
    }

    /**
     * Ouvre un événement. Appelé par Station::run('event_open'), sous le verrou de la station.
     * @param array<string,mixed>|null $current événement courant (ouvert, ou effet en attente), null si aucun
     * @param array<string,mixed>|null $fault   panne en cours, null si aucune
     * @throws GameException event_active | event_not_eligible
     * @return array<string,mixed> l'événement ouvert (sans la cible : elle reste côté serveur)
     */
    public static function open(
        int $userId, string $origin, int $now, ?array $current, ?array $fault, bool $extractorActive, ?int $startedTs
    ): array {
        if (!in_array($origin, ['auto', 'manual'], true)) {
            throw new GameException('invalid_value');
        }
        if ($current !== null) {
            throw new GameException('event_active'); // un seul événement ouvert, et pas d'ouverture tant qu'un effet est en attente
        }
        if ($origin === 'auto') {
            // Déclenchement automatique : extracteur lancé depuis 2 h au moins, pas pendant une panne, au plus un par semaine
            $running = $extractorActive && $startedTs !== null && $now - $startedTs >= InstabilityRules::AUTO_MIN_RUNNING;
            $recent = (int) Db::val(
                'SELECT COUNT(*) FROM station_events WHERE user_id = ? AND opened_at > FROM_UNIXTIME(?)',
                [$userId, $now - InstabilityRules::AUTO_INTERVAL]
            );
            if (!$running || $fault !== null || $recent > 0) {
                throw new GameException('event_not_eligible');
            }
        }
        $until = $now + InstabilityRules::DURATION;
        try {
            Db::exec(
                "INSERT INTO station_events (user_id, kind, origin, opened_at, expires_at, target)
                 VALUES (?, 'instability', ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?), ?)",
                [$userId, $origin, $now, $until, InstabilityRules::drawTarget()]
            );
        } catch (\PDOException $ex) {
            if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                throw new GameException('event_active'); // défense en profondeur : l'index unique refuse un second événement ouvert
            }
            throw $ex;
        }
        $id = (int) Db::pdo()->lastInsertId();
        $hours = intdiv(InstabilityRules::DURATION, 3600);
        Journal::fact($userId, 'event_opened', 'event:' . $id . ':open', $now, [$id, $hours]);
        Journal::notify($userId, 'event_opened', 'event:' . $id . ':open', $now, [$hours]);
        return Db::one('SELECT ' . self::COLS . ' FROM station_events WHERE id = ?', [$id]) ?? throw new RuntimeException('event_missing');
    }

    /**
     * Un essai de calibration. Appelé par Station::run('calibrate'), sous le verrou de la station, APRÈS le règlement de
     * l'extraction en attente (le joueur est toujours « réglé » avant l'essai).
     * Débite 5 métal au registre dans la MÊME transaction : un solde insuffisant annule tout (insufficient_funds), l'essai n'est
     * alors pas compté. La clé du registre est « calib:<événement>:<n> » (au moins 8 caractères).
     * @param array<string,mixed>|null $ev événement courant verrouillé (déjà expiré s'il y avait lieu)
     * @throws GameException invalid_value | no_event | event_closed | attempts_exhausted ; LedgerException insufficient_funds
     * @return array{event: array<string,mixed>, hint: string, attempt: int, closed: bool}
     */
    public static function calibrate(int $userId, ?array $ev, mixed $value, int $now): array
    {
        if (!InstabilityRules::validValue($value)) {
            throw new GameException('invalid_value');
        }
        if ($ev === null || $ev['status'] !== 'open') {
            throw new GameException(self::closedCode($userId, $ev));
        }
        $id = (int) $ev['id'];
        $n = (int) $ev['attempts'] + 1;
        if ($n > InstabilityRules::ATTEMPTS) {
            throw new GameException('attempts_exhausted'); // inatteignable (la 3e erreur ferme l'événement) : défense en profondeur
        }
        $hint = InstabilityRules::hint($value, (int) $ev['target']);

        Ledger::apply($userId, -InstabilityRules::ATTEMPT_COST, 'calibration', 'calib:' . $id . ':' . $n, 'event', (string) $id);

        $after = InstabilityRules::after($n, $hint);
        $col = self::TRY_COLUMN[$n];
        if ($after['closed']) {
            $success = $after['outcome'] === 'success';
            $rows = Db::exec(
                "UPDATE station_events SET attempts = ?, $col = ?, status = ?, is_open = NULL, closed_at = FROM_UNIXTIME(?),
                        outcome = ?, effect = ?
                 WHERE id = ? AND is_open = 1 AND attempts = ?",
                [$n, $value, $success ? 'succeeded' : 'failed', $now, $after['outcome'], $success ? 'success' : 'failure', $id, $n - 1]
            );
        } else {
            $rows = Db::exec("UPDATE station_events SET attempts = ?, $col = ? WHERE id = ? AND is_open = 1 AND attempts = ?", [$n, $value, $id, $n - 1]);
        }
        if ($rows !== 1) {
            throw new RuntimeException('event_conflict'); // inatteignable sous le verrou de la station : tout est annulé
        }

        // Journal : un fait par essai (clé = clé du registre : « historique exact » vérifiable par jointure)
        Journal::fact($userId, 'calibration', 'calib:' . $id . ':' . $n, $now, [$value, $n, InstabilityRules::hintCode($hint), InstabilityRules::ATTEMPT_COST]);
        $ev[$col] = $value;
        $ev['attempts'] = $n;
        if ($after['closed']) {
            $success = $after['outcome'] === 'success';
            self::journalEnd($userId, $id, $success, $n, 1, $now);
            $ev['status'] = $success ? 'succeeded' : 'failed';
            $ev['is_open'] = null;
            $ev['closed_ts'] = $now;
            $ev['outcome'] = $after['outcome'];
            $ev['effect'] = $success ? 'success' : 'failure';
        }
        return ['event' => $ev, 'hint' => $hint, 'attempt' => $n, 'closed' => $after['closed']];
    }

    /**
     * Applique l'effet en attente d'un événement fermé : UNE SEULE fois, sous le verrou de la station, hors panne (l'appelant le
     * garantit). Réussite : batterie pleine + prime plafonnée à la place restante. Échec : batterie vidée.
     * Le point de réglage de la batterie passe à « maintenant » : la recharge normale repart exactement de cet instant.
     * @param array<string,mixed> $ev événement fermé, verrouillé, effet non encore appliqué
     * @return array{battery:int, bonus:int}
     */
    public static function applyEffect(int $userId, array $ev, int $now, int $capacity): array
    {
        $effect = (string) $ev['effect'];
        $id = (int) $ev['id'];
        $battery = InstabilityRules::batteryAfter($effect);
        $bonus = 0;
        if ($effect === 'success') {
            // Le registre est verrouillé ici (après la station et l'événement) ; la prime ne dépasse jamais la capacité
            $balance = (int) Db::val('SELECT metal FROM wallets WHERE user_id = ? FOR UPDATE', [$userId]);
            $bonus = InstabilityRules::bonus($balance, $capacity);
            if ($bonus > 0) {
                Ledger::apply($userId, $bonus, 'event_bonus', 'evbonus:' . $id, 'event', (string) $id);
            }
        }
        Db::exec('UPDATE stations SET battery = ?, battery_at = FROM_UNIXTIME(?) WHERE user_id = ?', [$battery, $now, $userId]);
        $n = Db::exec(
            'UPDATE station_events SET effect_applied_at = FROM_UNIXTIME(?) WHERE id = ? AND effect IS NOT NULL AND effect_applied_at IS NULL',
            [$now, $id]
        );
        if ($n !== 1) {
            throw new RuntimeException('event_conflict'); // l'effet ne s'applique qu'une fois : tout est annulé
        }
        Journal::fact(
            $userId, 'event_effect', 'event:' . $id . ':effect', $now,
            [$id, $effect === 'success' ? 1 : 2, $bonus, intdiv($battery * 100, EnergyModel::BATTERY_CAPACITY)]
        );
        return ['battery' => $battery, 'bonus' => $bonus];
    }

    /**
     * Résumé joint à l'état de la station (aucune cible, jamais) : le front y voit qu'un événement existe, et relit alors
     * GET /api/event. Noms de clés uniques dans la réponse de la station (les tests lisent des valeurs par motif).
     * @param array<string,mixed>|null $ev événement courant (verrouillé) ou null
     * @return array{open:bool, closes_in:int, effect_pending:bool}
     */
    public static function summary(?array $ev, int $now): array
    {
        $open = $ev !== null && $ev['status'] === 'open';
        return [
            'open' => $open,
            'closes_in' => $open ? max(0, (int) $ev['expires_ts'] - $now) : 0,
            'effect_pending' => $ev !== null && $ev['effect'] !== null && $ev['applied_ts'] === null,
        ];
    }

    /**
     * Vue de l'événement pour le joueur (GET /api/event) : le plus récent s'il est ouvert, si son effet est en attente, ou
     * s'il s'est fermé depuis moins d'une heure. La cible n'est révélée qu'APRÈS la fermeture. Les réponses « trop bas / trop
     * haut » sont recalculées ici par le serveur : le client ne les calcule ni ne les conserve.
     * @return array<string,mixed>|null
     */
    public static function view(int $userId): ?array
    {
        $r = Db::one(
            'SELECT ' . self::COLS . ', UNIX_TIMESTAMP() AS now_ts FROM station_events WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$userId]
        );
        if ($r === null) {
            return null;
        }
        $now = (int) $r['now_ts'];
        $open = $r['status'] === 'open';
        $pending = $r['effect'] !== null && $r['applied_ts'] === null;
        $closedAgo = $r['closed_ts'] === null ? null : $now - (int) $r['closed_ts'];
        if (!$open && !$pending && ($closedAgo === null || $closedAgo >= InstabilityRules::RESULT_VISIBLE)) {
            return null;
        }
        $tries = [];
        for ($i = 1; $i <= (int) $r['attempts']; $i++) {
            $v = (int) $r[self::TRY_COLUMN[$i]];
            $tries[] = ['value' => $v, 'hint' => InstabilityRules::hint($v, (int) $r['target'])];
        }
        $bonus = 0;
        if ($r['status'] === 'succeeded' && $r['applied_ts'] !== null) {
            $bonus = (int) Db::val("SELECT delta FROM ledger_entries WHERE user_id = ? AND idem_key = ? AND reason = 'event_bonus'", [$userId, 'evbonus:' . (int) $r['id']]);
        }
        return [
            'id' => (int) $r['id'],
            'status' => (string) $r['status'],
            'ends_in' => $open ? max(0, (int) $r['expires_ts'] - $now) : 0,
            'attempts_used' => (int) $r['attempts'],
            'attempts_max' => InstabilityRules::ATTEMPTS,
            'attempt_cost' => InstabilityRules::ATTEMPT_COST,
            'range_min' => InstabilityRules::TARGET_MIN,
            'range_max' => InstabilityRules::TARGET_MAX,
            'tries' => $tries,
            'outcome' => $r['outcome'],
            'effect' => $r['effect'],
            'effect_pending' => $pending,
            'bonus' => $bonus,
            'bonus_max' => InstabilityRules::BONUS, // affiché tel quel : le front ne fige aucune règle du jeu
            // La cible n'est jamais envoyée avant la fin
            'target' => $open ? null : (int) $r['target'],
        ];
    }

    /**
     * Cron (sous le verrou « voidstation_cron ») : ferme les événements dont le délai est dépassé, applique les effets dont la
     * panne est terminée, et, si le déclenchement automatique est activé (EVENTS_AUTO=1, désactivé par défaut), ouvre des événements.
     * Chaque joueur passe par Station::run (verrou de la station) : rien n'est modifié hors de ce chemin.
     * @param list<int>|null $only restreint l'OUVERTURE automatique à ces joueurs (tests) ; null = tous (cron de production)
     * @return array{closed:int, applied:int, opened:int}
     */
    public static function cron(bool $auto, int $limit = 50, ?array $only = null): array
    {
        $out = ['closed' => 0, 'applied' => 0, 'opened' => 0];
        $limit = max(1, min(200, $limit));

        foreach (Db::col('SELECT user_id FROM station_events WHERE is_open = 1 AND expires_at <= UTC_TIMESTAMP() ORDER BY expires_at LIMIT ' . $limit) as $uid) {
            if (self::settle((int) $uid)) {
                $out['closed']++;
            }
        }
        // Effets en attente dont aucune panne n'est plus en cours : appliqués à la prochaine lecture ; le cron n'attend pas le joueur
        foreach (Db::col(
            "SELECT DISTINCT e.user_id FROM station_events e
             WHERE e.effect IS NOT NULL AND e.effect_applied_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM station_faults f WHERE f.user_id = e.user_id AND f.status = 'approved'
                               AND f.fault_from IS NOT NULL AND f.fault_until > UTC_TIMESTAMP())
             LIMIT " . $limit
        ) as $uid) {
            if (self::settle((int) $uid)) {
                $out['applied']++;
            }
        }
        if ($auto) {
            $filter = $only === null ? '' : ' AND s.user_id IN (' . implode(',', array_map('intval', $only ?: [0])) . ')';
            foreach (Db::col(
                "SELECT s.user_id FROM stations s JOIN users u ON u.id = s.user_id AND u.status = 'active'
                 WHERE s.extractor_active = 1 AND s.extractor_started_at <= UTC_TIMESTAMP() - INTERVAL " . InstabilityRules::AUTO_MIN_RUNNING . " SECOND
                   AND NOT EXISTS (SELECT 1 FROM station_events e WHERE e.user_id = s.user_id
                                   AND (e.is_open = 1 OR e.opened_at > UTC_TIMESTAMP() - INTERVAL " . InstabilityRules::AUTO_INTERVAL . " SECOND
                                        OR (e.effect IS NOT NULL AND e.effect_applied_at IS NULL)))
                   AND NOT EXISTS (SELECT 1 FROM station_faults f WHERE f.user_id = s.user_id AND f.status = 'approved'
                                   AND (f.fault_from IS NULL OR f.fault_until > UTC_TIMESTAMP()))" . $filter . "
                 ORDER BY s.user_id LIMIT " . $limit
            ) as $uid) {
                try {
                    Station::run((int) $uid, 'event_open', 'auto');
                    $out['opened']++;
                } catch (GameException $ex) {
                    // Plus éligible sous le verrou (panne, événement déjà ouvert…) : normal, rien à signaler
                } catch (Throwable $ex) {
                    Logger::error('event_auto_open_failed', ['user' => (int) $uid, 'err' => $ex->getMessage()]);
                }
            }
        }
        return $out;
    }

    /** Règle un joueur (clôture par délai, application d'un effet) ; une erreur d'un joueur n'arrête pas les autres. */
    private static function settle(int $userId): bool
    {
        try {
            Station::settle($userId);
            return true;
        } catch (Throwable $ex) {
            Logger::error('event_settle_failed', ['user' => $userId, 'err' => $ex->getMessage()]);
            return false;
        }
    }

    /** Code d'erreur d'un essai sur un événement qui n'est pas ouvert : aucun événement, essais épuisés, ou événement clos. */
    private static function closedCode(int $userId, ?array $ev): string
    {
        $outcome = $ev !== null
            ? ($ev['outcome'] ?? null)
            : Db::val('SELECT IFNULL(outcome, \'\') FROM station_events WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$userId]);
        if ($ev === null && $outcome === null) {
            return 'no_event';
        }
        return $outcome === 'attempts' ? 'attempts_exhausted' : 'event_closed';
    }

    /** Fin d'un événement : fait et notification (un code : 1 = essais épuisés ou réussite par essai, 2 = délai dépassé). */
    private static function journalEnd(int $userId, int $id, bool $success, int $attempts, int $code, int $at): void
    {
        $key = 'event:' . $id . ':end';
        if ($success) {
            Journal::fact($userId, 'event_succeeded', $key, $at, [$id, $attempts]);
            Journal::notify($userId, 'event_succeeded', $key, $at, [$attempts]);
        } else {
            Journal::fact($userId, 'event_failed', $key, $at, [$id, $attempts, $code]);
            Journal::notify($userId, 'event_failed', $key, $at, [$code]);
        }
    }
}
