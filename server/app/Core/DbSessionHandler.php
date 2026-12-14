<?php
declare(strict_types=1);

namespace App\Core;

use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;

/**
 * Sessions stockées en base partagée : survivent à la bascule VM1 <-> VM2 (G9).
 * Une table par profil : `sessions` (jeu) et `hq_sessions` (HQ). Chaque compte MariaDB n'a accès qu'à la sienne :
 * un accès SQL au jeu ne permet donc jamais de lire (ni de voler) un identifiant de session du HQ (H2, H3).
 * La purge des sessions expirées est faite par le cron (jeu) et par la connexion HQ, pas par PHP.
 */
final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function __construct(private readonly string $profile, private readonly int $ttl) {}

    /** Nom de table fixé par le code (jamais par une valeur de la requête). */
    private function table(): string
    {
        return $this->profile === 'hq' ? 'hq_sessions' : 'sessions';
    }

    public function open(string $path, string $name): bool { return true; }

    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $data = Db::val(
            'SELECT data FROM ' . $this->table() . ' WHERE id = ? AND profile = ? AND last_activity > ?',
            [$id, $this->profile, time() - $this->ttl]
        );
        return is_string($data) ? $data : '';
    }

    public function write(string $id, string $data): bool
    {
        Db::exec(
            'INSERT INTO ' . $this->table() . ' (id, profile, data, last_activity) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE data = VALUES(data), last_activity = VALUES(last_activity)',
            [$id, $this->profile, $data, time()]
        );
        return true;
    }

    public function destroy(string $id): bool
    {
        Db::exec('DELETE FROM ' . $this->table() . ' WHERE id = ?', [$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false { return 0; }

    /** use_strict_mode : un identifiant inconnu ou expiré est refusé et remplacé. */
    public function validateId(string $id): bool
    {
        return (bool) Db::val(
            'SELECT 1 FROM ' . $this->table() . ' WHERE id = ? AND profile = ? AND last_activity > ?',
            [$id, $this->profile, time() - $this->ttl]
        );
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        Db::exec('UPDATE ' . $this->table() . ' SET last_activity = ? WHERE id = ?', [time(), $id]);
        return true;
    }
}
