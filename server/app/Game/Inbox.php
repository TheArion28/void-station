<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;

/**
 * Centre de notifications du joueur (cahier V1.5 9.3). Contenu immuable : seule la date de lecture change.
 * « Masquer les informatives » ne cache JAMAIS une notification critique ou importante et ne supprime rien.
 * Préférences : mute_info et report_ack_at sont modifiées par des requêtes SÉPARÉES qui ne touchent que leur colonne.
 */
final class Inbox
{
    public const LIST_MAX = 30;
    public const READ_MAX = 50;

    public static function muted(int $userId): bool
    {
        return (int) Db::val('SELECT mute_info FROM notification_prefs WHERE user_id = ?', [$userId]) === 1;
    }

    /** @return array{items: list<array>, unread: int, mute_info: bool} */
    public static function list(int $userId): array
    {
        $mute = self::muted($userId);
        $filter = $mute ? " AND priority <> 'info'" : '';
        $items = [];
        foreach (Db::all(
            'SELECT id, kind, priority, p1, p2, p3, p4, UNIX_TIMESTAMP(created_at) AS at, read_at IS NOT NULL AS is_read
             FROM notifications WHERE user_id = ?' . $filter . ' ORDER BY created_at DESC, id DESC LIMIT ' . self::LIST_MAX,
            [$userId]
        ) as $r) {
            $items[] = [
                'id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'priority' => (string) $r['priority'],
                'params' => [(int) $r['p1'], (int) $r['p2'], (int) $r['p3'], (int) $r['p4']],
                'at' => (int) $r['at'], 'read' => (int) $r['is_read'] === 1,
            ];
        }
        $unread = (int) Db::val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL' . $filter, [$userId]);
        return ['items' => $items, 'unread' => $unread, 'mute_info' => $mute];
    }

    /**
     * Marque lues des notifications du joueur (ses propres identifiants seulement : les autres sont ignorés).
     * @param list<mixed> $ids @throws GameException invalid_value
     */
    public static function markRead(int $userId, array $ids): int
    {
        if ($ids === [] || count($ids) > self::READ_MAX || !array_is_list($ids)) {
            throw new GameException('invalid_value');
        }
        $clean = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new GameException('invalid_value');
            }
            $clean[$id] = true;
        }
        $list = array_keys($clean);
        return Db::exec(
            'UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = ? AND read_at IS NULL AND id IN ('
            . implode(',', array_fill(0, count($list), '?')) . ')',
            array_merge([$userId], $list)
        );
    }

    /** Tout marquer lu, hors informatives masquées (elles restent non lues, et visibles si on les réaffiche). */
    public static function markAllRead(int $userId): int
    {
        $filter = self::muted($userId) ? " AND priority <> 'info'" : '';
        return Db::exec('UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = ? AND read_at IS NULL' . $filter, [$userId]);
    }

    /**
     * Réglage « masquer les informatives » : ne touche QUE mute_info (jamais l'acquittement du rapport).
     * Deux requêtes plutôt qu'un INSERT … ON DUPLICATE KEY UPDATE : avec des droits par colonne, MariaDB exigerait le droit de
     * modifier user_id (la clé), que le jeu n'a volontairement pas.
     */
    public static function setMute(int $userId, bool $mute): void
    {
        self::ensurePrefs($userId);
        Db::exec('UPDATE notification_prefs SET mute_info = ? WHERE user_id = ?', [$mute ? 1 : 0, $userId]);
    }

    /** Crée la ligne de préférences du joueur si elle manque (valeurs par défaut ; droit d'insertion seulement). */
    public static function ensurePrefs(int $userId): void
    {
        Db::exec('INSERT IGNORE INTO notification_prefs (user_id) VALUES (?)', [$userId]);
    }
}
