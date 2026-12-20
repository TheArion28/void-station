<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;
use App\Core\Logger;
use App\Core\Req;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Journal d'audit du HQ : ajout seul, chaîné, signé (B10, H6, H15).
 * - Droits MariaDB : INSERT sans UPDATE ni DELETE sur hq_audit_log, pour tous les comptes applicatifs.
 * - Chaque entrée porte HMAC-SHA256(clé HQ_AUDIT_KEY, entrée + empreinte de la précédente).
 * - L'en-tête hq_audit_head est verrouillé (FOR UPDATE) : les ajouts sont sérialisés, donc la chaîne est unique.
 * - Les actions réussies (result = ok) sont inscrites de façon STRICTE : si l'audit échoue, l'action échoue.
 * - Aucun secret n'est journalisé : les appelants ne passent que des identifiants et des motifs.
 */
final class Audit
{
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';
    private const RESULTS = ['ok', 'denied', 'error'];

    private static ?string $requestId = null;

    /** Identifiant de requête : relie les entrées d'une même requête (corrélation). */
    public static function requestId(): string
    {
        return self::$requestId ??= bin2hex(random_bytes(8));
    }

    /**
     * @param array{staff_id?:int|null, actor?:string|null, role?:string|null, target_type?:string|null, target_id?:string|null, details?:array<string,mixed>} $ctx
     */
    public static function record(string $action, string $result, array $ctx = [], ?bool $strict = null): void
    {
        $strict ??= $result === 'ok';
        try {
            self::append($action, $result, $ctx);
        } catch (Throwable $ex) {
            Logger::error('audit_failed', ['action' => $action, 'err' => $ex->getMessage()]);
            if ($strict) {
                throw $ex;
            }
        }
    }

    /** Vérifie toute la chaîne. Retourne la liste des anomalies (vide = intègre). */
    public static function verify(): array
    {
        $errors = [];
        $prev = self::GENESIS;
        $seq = 0;
        $after = 0;

        while (true) {
            $rows = Db::all('SELECT * FROM hq_audit_log WHERE seq > ? ORDER BY seq LIMIT 500', [$after]);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $r) {
                $seq++;
                if ((int) $r['seq'] !== $seq) {
                    $errors[] = 'seq_gap@' . $r['seq'];
                    $seq = (int) $r['seq'];
                }
                if ((string) $r['prev_hash'] !== $prev) {
                    $errors[] = 'prev_hash@' . $r['seq'];
                }
                $calc = self::seal((string) $r['prev_hash'], self::normalize($r));
                if (!hash_equals($calc, (string) $r['entry_hash'])) {
                    $errors[] = 'hmac@' . $r['seq'];
                }
                $prev = (string) $r['entry_hash'];
                $after = (int) $r['seq'];
            }
        }

        $head = Db::one('SELECT seq, last_hash FROM hq_audit_head WHERE id = 1');
        if ($head === null) {
            $errors[] = 'head_missing';
        } else {
            if ((int) $head['seq'] !== $seq) {
                $errors[] = 'head_seq';
            }
            if ((string) $head['last_hash'] !== $prev) {
                $errors[] = 'head_hash';
            }
        }
        return $errors;
    }

    // --- Interne

    private static function append(string $action, string $result, array $ctx): void
    {
        if (!in_array($result, self::RESULTS, true)) {
            throw new InvalidArgumentException('audit_result');
        }
        $name = self::clean($action, 60);
        if ($name === null) {
            throw new InvalidArgumentException('audit_action');
        }

        $pdo = Db::pdo();
        $join = $pdo->inTransaction();
        for ($try = 1; ; $try++) {
            try {
                if (!$join) {
                    $pdo->beginTransaction();
                }
                self::appendLocked($name, $result, $ctx);
                if (!$join) {
                    $pdo->commit();
                }
                return;
            } catch (Throwable $ex) {
                if (!$join && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (!$join && $try < 3 && $ex instanceof PDOException && in_array((int) ($ex->errorInfo[1] ?? 0), [1213, 1205, 1020], true)) { // 0.2-6 : 1020 aussi
                    usleep(random_int(20000, 80000) * $try);
                    continue;
                }
                throw $ex;
            }
        }
    }

    private static function appendLocked(string $action, string $result, array $ctx): void
    {
        $head = Db::one('SELECT seq, last_hash FROM hq_audit_head WHERE id = 1 FOR UPDATE');
        if ($head === null) {
            throw new RuntimeException('audit_head_missing');
        }
        $prev = (string) $head['last_hash'];

        $details = null;
        if (isset($ctx['details']) && is_array($ctx['details']) && $ctx['details'] !== []) {
            $json = json_encode($ctx['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $details = strlen($json) <= 2000 ? $json : '{"truncated":true}';
        }

        $row = [
            'seq' => (int) $head['seq'] + 1,
            'created_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
            'staff_id' => isset($ctx['staff_id']) ? (int) $ctx['staff_id'] : null,
            'actor' => self::clean($ctx['actor'] ?? null, 40),
            'role' => self::clean($ctx['role'] ?? null, 40),
            'ip' => ip_bin(),
            'ua' => self::clean(Req::ua(), 255),
            'request_id' => self::requestId(),
            'action' => $action,
            'target_type' => self::clean($ctx['target_type'] ?? null, 40),
            'target_id' => self::clean($ctx['target_id'] ?? null, 64),
            'result' => $result,
            'details' => $details,
        ];
        $hash = self::seal($prev, $row);

        Db::exec(
            'INSERT INTO hq_audit_log (seq, created_at, staff_id, actor, role, ip, ua, request_id, action, target_type, target_id, result, details, prev_hash, entry_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$row['seq'], $row['created_at'], $row['staff_id'], $row['actor'], $row['role'], $row['ip'], $row['ua'], $row['request_id'],
             $row['action'], $row['target_type'], $row['target_id'], $row['result'], $row['details'], $prev, $hash]
        );
        Db::exec('UPDATE hq_audit_head SET seq = ?, last_hash = ? WHERE id = 1', [$row['seq'], $hash]);
    }

    /** Valeurs d'une ligne lue en base, dans la même forme que celles qui ont été signées à l'écriture. */
    private static function normalize(array $r): array
    {
        return [
            'seq' => (int) $r['seq'],
            'created_at' => (string) $r['created_at'],
            'staff_id' => $r['staff_id'] === null ? null : (int) $r['staff_id'],
            'actor' => $r['actor'] === null ? null : (string) $r['actor'],
            'role' => $r['role'] === null ? null : (string) $r['role'],
            'ip' => (string) $r['ip'],
            'ua' => $r['ua'] === null ? null : (string) $r['ua'],
            'request_id' => (string) $r['request_id'],
            'action' => (string) $r['action'],
            'target_type' => $r['target_type'] === null ? null : (string) $r['target_type'],
            'target_id' => $r['target_id'] === null ? null : (string) $r['target_id'],
            'result' => (string) $r['result'],
            'details' => $r['details'] === null ? null : (string) $r['details'],
        ];
    }

    /** Signature : le JSON d'un tableau ordonné est non ambigu (pas de séparateur à falsifier). */
    private static function seal(string $prev, array $r): string
    {
        $payload = json_encode([
            $prev, $r['seq'], $r['created_at'], $r['staff_id'], $r['actor'], $r['role'], bin2hex((string) $r['ip']), $r['ua'],
            $r['request_id'], $r['action'], $r['target_type'], $r['target_id'], $r['result'], $r['details'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return hash_hmac('sha256', $payload, self::key());
    }

    /** Texte libre -> valeur sûre à stocker : UTF-8 valide, sans caractère de contrôle (anti-injection de journaux), tronqué. */
    public static function clean(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = mb_scrub((string) $value, 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        $text = trim(mb_substr($text, 0, $max));
        return $text === '' ? null : $text;
    }

    private static function key(): string
    {
        $hex = cfg('HQ_AUDIT_KEY', '');
        if (!is_string($hex) || preg_match('/^[a-f0-9]{64}$/', $hex) !== 1) {
            throw new RuntimeException('audit_key_missing');
        }
        return (string) hex2bin($hex);
    }
}
