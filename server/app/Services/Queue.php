<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/** File de tâches en base (partagée par les deux VM). Un seul consommateur à la fois : le cron, sous verrou. */
final class Queue
{
    private const MAX_ATTEMPTS = 5;

    public static function push(string $type, array $payload, int $delaySeconds = 0): void
    {
        Db::insert('jobs', [
            'type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'run_after' => gmdate('Y-m-d H:i:s', time() + $delaySeconds),
        ]);
    }

    /** Réserve jusqu'à $limit tâches prêtes. */
    public static function claim(int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $rows = Db::all("SELECT id, type, payload, attempts FROM jobs WHERE status = 'pending' AND run_after <= UTC_TIMESTAMP() ORDER BY id LIMIT " . $limit);
        $claimed = [];
        foreach ($rows as $row) {
            $n = Db::exec(
                "UPDATE jobs SET status = 'sending', locked_at = UTC_TIMESTAMP(), attempts = attempts + 1 WHERE id = ? AND status = 'pending'",
                [$row['id']]
            );
            if ($n === 1) {
                $row['attempts'] = (int) $row['attempts'] + 1;
                $claimed[] = $row;
            }
        }
        return $claimed;
    }

    /** Succès : le contenu (qui peut contenir un jeton) est effacé. */
    public static function done(int $id): void
    {
        Db::exec("UPDATE jobs SET status = 'sent', payload = NULL, sent_at = UTC_TIMESTAMP(), locked_at = NULL, last_error = NULL WHERE id = ?", [$id]);
    }

    /** Échec : nouvel essai dans (essais x 5) minutes, abandon définitif après 5 essais. */
    public static function fail(int $id, int $attempts, string $error): void
    {
        $final = $attempts >= self::MAX_ATTEMPTS;
        Db::exec(
            'UPDATE jobs SET status = ?, run_after = ?, locked_at = NULL, last_error = ? WHERE id = ?',
            [$final ? 'failed' : 'pending', gmdate('Y-m-d H:i:s', time() + $attempts * 300), mb_substr($error, 0, 250), $id]
        );
    }
}
