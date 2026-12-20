<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use App\Core\Logger;
use PDOException;
use Throwable;

/**
 * Journal du joueur (game_events) et notifications internes (inbox), cahier V1.5 9.2 et 9.3.
 *
 * - Faits CONSTATÉS par le serveur, écrits sous le verrou de la station, dans sa transaction.
 * - Idempotent : la clé de déduplication décrit ce qui s'est passé (la clé du registre pour une extraction, l'identifiant
 *   d'une panne ou d'une période de veille…), jamais l'heure de la lecture. Un doublon (1062) est ignoré.
 * - JAMAIS BLOQUANT : toute autre erreur d'écriture est journalisée puis avalée ; la station répond quand même. Une ligne
 *   manquante allège le rapport, elle ne l'invente jamais. EXCEPTION : un interblocage (1213) ou une attente de verrou (1205)
 *   est relancé, car MariaDB a déjà annulé la transaction de l'appelant (qui la rejoue).
 * - Aucun texte venant du serveur : un type et au plus 4 entiers (positifs pour une notification). Le front choisit le texte.
 */
final class Journal
{
    public const TYPES = [
        'extraction', 'relay_repaired', 'fault_started', 'fault_ended', 'shed', 'storage_full',
        // 0.1b-8C
        'event_opened', 'event_succeeded', 'event_failed', 'calibration', 'event_effect',
        // 0.2-2 : don a la guilde (v1 = montant, v2 = numero de la guilde ; cle = cle du registre)
        'guild_donation',
        // 0.2-5 : part du stock d'une guilde dissoute (v1 = montant versé, v2 = numéro de la guilde ; clé = clé du registre)
        'guild_share',
        // 0.2-7 : stock. Agrandissement commencé (v1 = niveau visé, v2 = coût ; clé = clé du registre « stor:… ») ; travaux
        // finis (v1 = niveau atteint, v2 = nouvelle capacité ; clé « storf:<joueur>:<niveau> », datée de la fin exacte des travaux)
        'storage_upgrade', 'storage_upgraded',
    ];

    /** Type de notification -> priorité (liste fermée). */
    public const PRIORITY = [
        'fault_started' => 'critical',
        'shed' => 'important', 'fault_ended' => 'important', 'event_opened' => 'important',
        'storage_full' => 'info', 'relay_repaired' => 'info', 'event_succeeded' => 'info', 'event_failed' => 'important',
        // 0.2-1 : guildes (p1 = numero de la guilde)
        'guild_invite' => 'important', 'guild_accepted' => 'important', 'guild_kicked' => 'important', 'guild_request' => 'info',
        // 0.2-3 : événement de guilde (p1 = numéro de la guilde, p2 = numéro de l'événement)
        'guild_event_opened' => 'important', 'guild_event_succeeded' => 'info', 'guild_event_failed' => 'important',
        // 0.2-5 : succession (p1 = guilde) ; dissolution (p1 = guilde, p2 = métal versé, p3 = métal perdu faute de place)
        'guild_founder_succeeded' => 'important', 'guild_founder_replaced' => 'important', 'guild_dissolved' => 'important',
        // 0.2-7 : fin des travaux du stock (p1 = niveau atteint, p2 = nouvelle capacité)
        'storage_upgraded' => 'info',
    ];

    public const EVENTS_DAYS = 90;
    public const NOTIFICATIONS_DAYS = 60;
    private const KEY = '/^[A-Za-z0-9:_.-]{3,80}$/';

    /** Enregistre un fait. @param list<int> $values au plus 4 entiers (les valeurs invalides sont écartées AVANT de couper) */
    public static function fact(int $userId, string $type, string $key, int $at, array $values = []): void
    {
        if (!in_array($type, self::TYPES, true) || preg_match(self::KEY, $key) !== 1) {
            Logger::error('journal_invalid', ['type' => $type]);
            return;
        }
        $v = self::cleanValues($values, false);
        self::write(
            'INSERT INTO game_events (user_id, type, dedupe_key, occurred_at, v1, v2, v3, v4) VALUES (?, ?, ?, FROM_UNIXTIME(?), ?, ?, ?, ?)',
            [$userId, $type, $key, $at, $v[0], $v[1], $v[2], $v[3]]
        );
    }

    /** Dépose une notification (priorité fixée par le type). @param list<int> $params au plus 4 entiers positifs */
    public static function notify(int $userId, string $kind, string $key, int $at, array $params = []): void
    {
        $priority = self::PRIORITY[$kind] ?? null;
        if ($priority === null || preg_match(self::KEY, $key) !== 1) {
            Logger::error('notification_invalid', ['kind' => $kind]);
            return;
        }
        $p = self::cleanValues($params, true);
        self::write(
            'INSERT INTO notifications (user_id, kind, priority, dedupe_key, p1, p2, p3, p4, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, FROM_UNIXTIME(?))',
            [$userId, $kind, $priority, $key, $p[0], $p[1], $p[2], $p[3], $at]
        );
    }

    /**
     * 4 entiers : les valeurs non entières ou hors bornes sont ÉCARTÉES d'abord, puis la liste est coupée à 4 et complétée
     * par des zéros (défaut 0.1b-8 n°2 : couper avant de filtrer faisait disparaître des valeurs valides).
     * @return array{0:int,1:int,2:int,3:int}
     */
    public static function cleanValues(array $values, bool $positive): array
    {
        $min = $positive ? 0 : -2147483648;
        $max = $positive ? 4294967295 : 2147483647;
        $ok = array_values(array_filter($values, static fn (mixed $x): bool => is_int($x) && $x >= $min && $x <= $max));
        return array_pad(array_slice($ok, 0, 4), 4, 0);
    }

    /** Purge (cron, toutes les 10 min) : faits de plus de 90 jours, notifications de plus de 60 jours. */
    public static function purge(int $limit = 10000): int
    {
        $limit = max(1, min(50000, $limit));
        return Db::exec('DELETE FROM game_events WHERE occurred_at < UTC_TIMESTAMP() - INTERVAL ' . self::EVENTS_DAYS . ' DAY LIMIT ' . $limit)
            + Db::exec('DELETE FROM notifications WHERE created_at < UTC_TIMESTAMP() - INTERVAL ' . self::NOTIFICATIONS_DAYS . ' DAY LIMIT ' . $limit);
    }

    private static function write(string $sql, array $params): void
    {
        try {
            Db::exec($sql, $params);
        } catch (PDOException $ex) {
            $code = (int) ($ex->errorInfo[1] ?? 0);
            if ($code === 1062) {
                return; // déjà enregistré : idempotent
            }
            // 0.2-6 : 1020 aussi (instantané dépassé) : l'avaler laisserait une écriture du registre sans son fait
            if ($code === 1213 || $code === 1205 || $code === 1020) {
                throw $ex; // transaction déjà annulée par MariaDB (ou instantané dépassé) : l'appelant rejoue
            }
            Logger::error('journal_write_failed', ['code' => $code, 'err' => mb_substr($ex->getMessage(), 0, 200)]);
        } catch (Throwable $ex) {
            Logger::error('journal_write_failed', ['err' => mb_substr($ex->getMessage(), 0, 200)]);
        }
    }
}
