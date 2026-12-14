<?php
declare(strict_types=1);

namespace App\Security;

use App\Core\Db;

/**
 * Jetons à usage unique (vérification d'e-mail, réinitialisation du mot de passe).
 * En base : uniquement l'empreinte SHA-256. Le jeton brut n'existe que dans l'e-mail
 * (et dans la file `jobs` jusqu'à l'envoi, puis il est effacé).
 */
final class Tokens
{
    public static function issue(int $userId, string $type, int $ttlSeconds): string
    {
        $raw = bin2hex(random_bytes(32));
        // Un seul jeton valide à la fois par compte et par type
        Db::exec('UPDATE user_tokens SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND type = ? AND used_at IS NULL', [$userId, $type]);
        Db::insert('user_tokens', [
            'user_id' => $userId, 'type' => $type, 'token_hash' => hash('sha256', $raw),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttlSeconds),
        ]);
        return $raw;
    }

    /** Lecture sans consommation : sert à valider les autres champs avant d'utiliser le jeton. */
    public static function peek(string $raw, string $type): ?int
    {
        if (preg_match('/^[a-f0-9]{64}$/', $raw) !== 1) {
            return null;
        }
        $id = Db::val(
            'SELECT user_id FROM user_tokens WHERE token_hash = ? AND type = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [hash('sha256', $raw), $type]
        );
        return $id === null || $id === false ? null : (int) $id;
    }

    /** Consommation atomique : un seul appel concurrent peut réussir (G1). */
    public static function consume(string $raw, string $type): ?int
    {
        if (preg_match('/^[a-f0-9]{64}$/', $raw) !== 1) {
            return null;
        }
        $hash = hash('sha256', $raw);
        $n = Db::exec(
            'UPDATE user_tokens SET used_at = UTC_TIMESTAMP() WHERE token_hash = ? AND type = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [$hash, $type]
        );
        if ($n !== 1) {
            return null;
        }
        $id = Db::val('SELECT user_id FROM user_tokens WHERE token_hash = ?', [$hash]);
        return $id === null || $id === false ? null : (int) $id;
    }
}
