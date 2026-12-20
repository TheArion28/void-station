<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Throwable;

/**
 * Registre du métal (ledger). Seule porte d'entrée pour modifier un solde (G1, G2, H5, H6).
 *
 * - Chaque modification est une écriture en ajout seul (droits MariaDB : INSERT sans UPDATE ni DELETE).
 * - Le solde du joueur (wallets) est verrouillé (SELECT ... FOR UPDATE) pendant toute la transaction.
 * - Idempotence : une même clé pour un même joueur ne s'applique qu'une fois ; le rejeu renvoie le résultat.
 * - Journal chaîné : chaque écriture porte un HMAC-SHA256 qui inclut l'empreinte de la précédente.
 *   La clé (LEDGER_KEY) n'est connue que du pool du jeu : un accès SQL seul ne permet pas de réécrire l'historique.
 * - Les montants sont décidés par le serveur. Le client n'envoie jamais un montant.
 */
final class Ledger
{
    // 0.1b-8C : « calibration » (essai de l'événement d'instabilité, débit) et « event_bonus » (prime de réussite, crédit).
    // Liste blanche PHP : le motif est un VARCHAR en base, aucune migration.
    // 0.2-1 : « guild_create » (creation d'une guilde, debit ; ref = guild/<numero>).
    // 0.2-2 : « guild_donation » (don a la guilde, debit ; meme cle que le credit du registre de la guilde).
    public const REASONS = ['initial_grant', 'repair_relay', 'extraction', 'adjustment', 'calibration', 'event_bonus', 'guild_create', 'guild_donation',
        // 0.2-5 : part du stock d'une guilde dissoute (ref guild:<numéro>, une écriture par joueur et par guilde)
        'guild_dissolve_share',
        // 0.2-7 : agrandissement du stock (débit ; clé « stor:<joueur>:<niveau visé> », ref station/storage)
        'storage_upgrade'];
    public const ACTORS = ['system', 'player', 'staff'];

    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';
    private const MAX_DELTA = 1000000;

    /**
     * Capacité du stock D'UN JOUEUR (0.2-7) : celle de son niveau effectif (travaux finis compris, même si aucune lecture de la
     * station ne les a encore constatés). Sans station : niveau 1. METAL_CAP n'est plus lu (DEC-183).
     * Lecture simple (sans verrou) : le niveau ne fait que monter, une lecture en retard donne au pire une capacité plus petite.
     */
    public static function capacity(int $userId): int
    {
        $s = Db::one(
            'SELECT storage_level, storage_target, UNIX_TIMESTAMP(storage_ready_at) AS ready_ts, UNIX_TIMESTAMP() AS now_ts
             FROM stations WHERE user_id = ?',
            [$userId]
        );
        if ($s === null) {
            return StorageRules::capacity(1);
        }
        return StorageRules::capacity(StorageRules::effectiveLevel(
            (int) $s['storage_level'],
            $s['storage_target'] === null ? null : (int) $s['storage_target'],
            $s['ready_ts'] === null ? null : (int) $s['ready_ts'],
            (int) $s['now_ts']
        ));
    }

    public static function initialGrant(): int
    {
        return max(0, (int) cfg('METAL_INITIAL', 40));
    }

    public static function balance(int $userId): ?int
    {
        $v = Db::val('SELECT metal FROM wallets WHERE user_id = ?', [$userId]);
        return ($v === null || $v === false) ? null : (int) $v;
    }

    /** Ouvre le portefeuille d'un compte ACTIF et crédite le métal initial. Idempotent. */
    public static function openAccount(int $userId): int
    {
        if (!Db::val("SELECT 1 FROM users WHERE id = ? AND status = 'active'", [$userId])) {
            throw new LedgerException('no_user');
        }
        Db::exec(
            'INSERT INTO wallets (user_id, metal, seq, last_hash) VALUES (?, 0, 0, ?) ON DUPLICATE KEY UPDATE user_id = user_id',
            [$userId, self::GENESIS]
        );
        $grant = self::initialGrant();
        if ($grant > 0) {
            self::apply($userId, $grant, 'initial_grant', 'initial_grant', 'account', (string) $userId);
        }
        return (int) self::balance($userId);
    }

    /**
     * Applique une écriture. Retourne ['seq', 'delta', 'balance', 'replayed'].
     * Lève LedgerException : invalid_amount, invalid_reason, invalid_actor, idempotency_key_invalid,
     * no_wallet, idempotency_conflict, insufficient_funds, over_capacity, ledger_key_missing.
     */
    public static function apply(
        int $userId,
        int $delta,
        string $reason,
        string $idemKey,
        ?string $refType = null,
        ?string $refId = null,
        string $actor = 'system',
        ?int $actorId = null
    ): array {
        if ($delta === 0 || abs($delta) > self::MAX_DELTA) {
            throw new LedgerException('invalid_amount');
        }
        if (!in_array($reason, self::REASONS, true)) {
            throw new LedgerException('invalid_reason');
        }
        if (!in_array($actor, self::ACTORS, true)) {
            throw new LedgerException('invalid_actor');
        }
        if (preg_match('/^[A-Za-z0-9:_.-]{8,64}$/', $idemKey) !== 1) {
            throw new LedgerException('idempotency_key_invalid');
        }
        $refType = $refType === null ? null : mb_substr($refType, 0, 30);
        $refId = $refId === null ? null : mb_substr($refId, 0, 64);
        self::key(); // échoue tout de suite si la clé est absente (fail-closed)

        $pdo = Db::pdo();
        // Appelé depuis une transaction déjà ouverte (ex. Station) : on s'y insère, l'appelant gère commit et reprise.
        if ($pdo->inTransaction()) {
            return self::applyLocked($userId, $delta, $reason, $idemKey, $refType, $refId, $actor, $actorId);
        }
        for ($try = 1; ; $try++) {
            try {
                $pdo->beginTransaction();
                $result = self::applyLocked($userId, $delta, $reason, $idemKey, $refType, $refId, $actor, $actorId);
                $pdo->commit();
                return $result;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($try < 5 && self::retryable($ex)) {
                    usleep(random_int(20000, 80000) * $try);
                    continue;
                }
                throw $ex;
            }
        }
    }

    private static function applyLocked(
        int $userId, int $delta, string $reason, string $idemKey,
        ?string $refType, ?string $refId, string $actor, ?int $actorId
    ): array {
        $w = Db::one('SELECT metal, seq, last_hash FROM wallets WHERE user_id = ? FOR UPDATE', [$userId]);
        if ($w === null) {
            throw new LedgerException('no_wallet');
        }

        $dup = Db::one(
            'SELECT seq, delta, reason FROM ledger_entries WHERE user_id = ? AND idem_key = ? FOR UPDATE',
            [$userId, $idemKey]
        );
        if ($dup !== null) {
            if ((int) $dup['delta'] !== $delta || $dup['reason'] !== $reason) {
                throw new LedgerException('idempotency_conflict');
            }
            return ['seq' => (int) $dup['seq'], 'delta' => $delta, 'balance' => (int) $w['metal'], 'replayed' => true];
        }

        $balance = (int) $w['metal'] + $delta;
        if ($balance < 0) {
            throw new LedgerException('insufficient_funds');
        }
        if ($delta > 0 && $balance > self::capacity($userId)) {
            throw new LedgerException('over_capacity');
        }

        $seq = (int) $w['seq'] + 1;
        $prev = (string) $w['last_hash'];
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $hash = self::seal($prev, $userId, $seq, $delta, $balance, $reason, $refType, $refId, $idemKey, $actor, $actorId, $now);

        Db::exec(
            'INSERT INTO ledger_entries (user_id, seq, delta, balance_after, reason, ref_type, ref_id, idem_key, actor, actor_id, prev_hash, entry_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$userId, $seq, $delta, $balance, $reason, $refType, $refId, $idemKey, $actor, $actorId, $prev, $hash, $now]
        );
        Db::exec(
            'UPDATE wallets SET metal = ?, seq = ?, last_hash = ?, updated_at = UTC_TIMESTAMP() WHERE user_id = ?',
            [$balance, $seq, $hash, $userId]
        );
        return ['seq' => $seq, 'delta' => $delta, 'balance' => $balance, 'replayed' => false];
    }

    /** Vérifie un compte de bout en bout. Retourne la liste des anomalies (vide = intègre). */
    public static function verify(int $userId): array
    {
        $w = Db::one('SELECT metal, seq, last_hash FROM wallets WHERE user_id = ?', [$userId]);
        if ($w === null) {
            return ['no_wallet'];
        }
        $errors = [];
        $prev = self::GENESIS;
        $balance = 0;
        $seq = 0;
        foreach (Db::all('SELECT * FROM ledger_entries WHERE user_id = ? ORDER BY seq', [$userId]) as $e) {
            $seq++;
            if ((int) $e['seq'] !== $seq) {
                $errors[] = 'seq_gap@' . $e['seq'];
                $seq = (int) $e['seq'];
            }
            if ($e['prev_hash'] !== $prev) {
                $errors[] = 'prev_hash@' . $e['seq'];
            }
            $balance += (int) $e['delta'];
            if ($balance !== (int) $e['balance_after']) {
                $errors[] = 'balance@' . $e['seq'];
                $balance = (int) $e['balance_after'];
            }
            $calc = self::seal(
                (string) $e['prev_hash'], (int) $e['user_id'], (int) $e['seq'], (int) $e['delta'], (int) $e['balance_after'],
                (string) $e['reason'], $e['ref_type'], $e['ref_id'], (string) $e['idem_key'], (string) $e['actor'],
                $e['actor_id'] === null ? null : (int) $e['actor_id'], (string) $e['created_at']
            );
            if (!hash_equals($calc, (string) $e['entry_hash'])) {
                $errors[] = 'hmac@' . $e['seq'];
            }
            $prev = (string) $e['entry_hash'];
        }
        if ((int) $w['metal'] !== $balance) {
            $errors[] = 'wallet_balance';
        }
        if ((int) $w['seq'] !== $seq) {
            $errors[] = 'wallet_seq';
        }
        if ((string) $w['last_hash'] !== $prev) {
            $errors[] = 'wallet_hash';
        }
        return $errors;
    }

    private static function seal(
        string $prev, int $userId, int $seq, int $delta, int $balance, string $reason,
        ?string $refType, ?string $refId, string $idemKey, string $actor, ?int $actorId, string $createdAt
    ): string {
        $data = implode('|', [
            $prev, $userId, $seq, $delta, $balance, $reason,
            $refType ?? '', $refId ?? '', $idemKey, $actor, $actorId === null ? '' : (string) $actorId, $createdAt,
        ]);
        return hash_hmac('sha256', $data, self::key());
    }

    private static function key(): string
    {
        $hex = (string) cfg('LEDGER_KEY', '');
        if (preg_match('/^[a-f0-9]{64}$/', $hex) !== 1) {
            throw new LedgerException('ledger_key_missing');
        }
        return (string) hex2bin($hex);
    }

    private static function retryable(Throwable $ex): bool
    {
        if (!$ex instanceof PDOException) {
            return false;
        }
        // 0.2-6 : 1020 (« record has changed since last read », MariaDB 11.6+ avec innodb_snapshot_isolation) se rejoue comme un interblocage
        return in_array((int) ($ex->errorInfo[1] ?? 0), [1213, 1205, 1062, 1020], true);
    }
}
