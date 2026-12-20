<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;

/**
 * Rapport de retour (cahier V1.5 9.2) : calculé UNIQUEMENT à partir de game_events, depuis le dernier acquittement
 * (sinon depuis la création du compte, ou la mise en service du journal si elle est plus récente). Il n'invente rien.
 *
 * - Borne haute : l'heure de la base au début du calcul. Le client la renvoie telle quelle à l'acquittement.
 * - Avant de compter, le joueur est « réglé » : l'extraction en attente est inscrite au registre et les fins de réparation
 *   ou de panne sont constatées. Le métal du rapport inclut donc l'extraction en attente, et tout ce qui s'est passé
 *   jusqu'à la borne est un fait daté avant elle : rien n'est jamais compté deux fois d'un rapport à l'autre.
 * - Acquittement monotone : il ne recule jamais ; une borne future, ou antérieure à la création du compte, est refusée.
 * - Pas de rapport si l'absence couvre moins de 5 minutes, ou si rien de notable ne s'est passé.
 */
final class ReturnReport
{
    public const MIN_AWAY = 300;

    /** @return array{report: array|null, until: int} */
    public static function build(int $userId): array
    {
        $until = (int) Db::val('SELECT UNIX_TIMESTAMP()');
        $state = Station::run($userId, 'settle');
        $since = self::since($userId);
        if ($until - $since < self::MIN_AWAY) {
            return ['report' => null, 'until' => $until];
        }
        $sum = [];
        $count = [];
        foreach (Db::all(
            'SELECT type, COUNT(*) AS n, COALESCE(SUM(v1), 0) AS s FROM game_events
             WHERE user_id = ? AND occurred_at > FROM_UNIXTIME(?) AND occurred_at <= FROM_UNIXTIME(?) GROUP BY type',
            [$userId, $since, $until]
        ) as $r) {
            $count[(string) $r['type']] = (int) $r['n'];
            $sum[(string) $r['type']] = (int) $r['s'];
        }
        $report = [
            'away_seconds' => $until - $since,
            'metal' => $sum['extraction'] ?? 0,
            'relay_repaired' => $count['relay_repaired'] ?? 0,
            'faults' => $count['fault_started'] ?? 0,
            'faults_ended' => $count['fault_ended'] ?? 0,
            'shed_minutes' => $sum['shed'] ?? 0,
            'storage_full' => $count['storage_full'] ?? 0,
            // 0.2-7 : travaux du stock finis pendant l'absence (nombre)
            'storage_upgraded' => $count['storage_upgraded'] ?? 0,
            // 0.1b-8C : seuls les RÉSULTATS de l'événement comptent (ouvert, réussi, raté). Les essais de calibration (type
            // « calibration ») n'en sont pas : ils ne sont volontairement jamais lus ici.
            'events_opened' => $count['event_opened'] ?? 0,
            'events_succeeded' => $count['event_succeeded'] ?? 0,
            'events_failed' => $count['event_failed'] ?? 0,
            'battery_percent' => (int) $state['energy']['battery']['percent'],
        ];
        $notable = $report['metal'] > 0 || $report['relay_repaired'] > 0 || $report['faults'] > 0
            || $report['faults_ended'] > 0 || $report['shed_minutes'] > 0 || $report['storage_full'] > 0 || $report['storage_upgraded'] > 0
            || $report['events_opened'] > 0 || $report['events_succeeded'] > 0 || $report['events_failed'] > 0;
        return ['report' => $notable ? $report : null, 'until' => $until];
    }

    /** Début de la période couverte : dernier acquittement, sinon création du compte (ou mise en service du journal). */
    public static function since(int $userId): int
    {
        $ack = Db::val('SELECT UNIX_TIMESTAMP(report_ack_at) FROM notification_prefs WHERE user_id = ?', [$userId]);
        if ($ack !== null) {
            return (int) $ack;
        }
        $created = (int) Db::val('SELECT UNIX_TIMESTAMP(created_at) FROM users WHERE id = ?', [$userId]);
        $cutoff = Db::val("SELECT UNIX_TIMESTAMP(STR_TO_DATE(value, '%Y-%m-%d %H:%i:%s')) FROM game_settings WHERE name = 'journal_cutoff'");
        return $cutoff === null ? $created : max($created, (int) $cutoff);
    }

    /**
     * Acquitte le rapport jusqu'à la borne reçue. Ne touche QUE report_ack_at, et ne le fait jamais reculer.
     * @return int borne d'acquittement enregistrée @throws GameException invalid_value
     */
    public static function ack(int $userId, mixed $until): int
    {
        if (!is_int($until)) {
            throw new GameException('invalid_value');
        }
        $b = Db::one('SELECT UNIX_TIMESTAMP() AS now_ts, UNIX_TIMESTAMP(created_at) AS created_ts FROM users WHERE id = ?', [$userId]);
        if ($b === null || $until > (int) $b['now_ts'] || $until < (int) $b['created_ts']) {
            throw new GameException('invalid_value');
        }
        // Ne touche QUE report_ack_at ; la condition garantit qu'il ne recule jamais (même en cas de requêtes simultanées)
        Inbox::ensurePrefs($userId);
        Db::exec(
            'UPDATE notification_prefs SET report_ack_at = FROM_UNIXTIME(?)
             WHERE user_id = ? AND (report_ack_at IS NULL OR report_ack_at < FROM_UNIXTIME(?))',
            [$until, $userId, $until]
        );
        return (int) Db::val('SELECT UNIX_TIMESTAMP(report_ack_at) FROM notification_prefs WHERE user_id = ?', [$userId]);
    }
}
