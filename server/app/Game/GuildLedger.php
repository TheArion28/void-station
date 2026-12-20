<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Registre du métal d'une guilde (lot 0.2-2), sur le modèle du registre des joueurs (Ledger) :
 * - ajout seul (droits : INSERT sans UPDATE ni DELETE), solde de la guilde verrouillé (FOR UPDATE) pendant l'écriture ;
 * - idempotent : une même clé pour une même guilde ne s'applique qu'une fois ;
 * - chaîne HMAC-SHA256 avec LEDGER_KEY, domaine séparé (« guild| » en tête) : une écriture de guilde ne peut jamais passer
 *   pour une écriture de joueur, ni l'inverse.
 * Toujours appelé DANS une transaction ouverte (le don débite le joueur et crédite la guilde ensemble).
 */
final class GuildLedger
{
    public const REASONS = ['donation', 'reactor_install', 'dissolution']; // 0.2-5 : stock vidé à la dissolution
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /** Crée le stock de la guilde s'il manque (droit d'insertion seulement ; INSERT IGNORE est compatible avec les droits). */
    public static function open(int $gid): void
    {
        Db::exec('INSERT IGNORE INTO guild_wallets (guild_id, metal, seq, last_hash) VALUES (?, 0, 0, ?)', [$gid, self::GENESIS]);
    }

    public static function balance(int $gid): int
    {
        return (int) (Db::val('SELECT metal FROM guild_wallets WHERE guild_id = ?', [$gid]) ?? 0);
    }

    /** @return array{seq:int, balance:int, replayed:bool} */
    public static function applyLocked(int $gid, int $delta, string $reason, string $idemKey, ?int $actorId, int $cap): array
    {
        if (!Db::pdo()->inTransaction()) {
            throw new LedgerException('no_transaction');
        }
        if ($delta === 0 || !in_array($reason, self::REASONS, true) || preg_match('/^[A-Za-z0-9:_.-]{8,64}$/', $idemKey) !== 1) {
            throw new LedgerException('invalid_amount');
        }
        $w = Db::one('SELECT metal, seq, last_hash FROM guild_wallets WHERE guild_id = ? FOR UPDATE', [$gid]);
        if ($w === null) {
            throw new LedgerException('no_wallet');
        }
        $dup = Db::one('SELECT seq, delta, reason FROM guild_ledger_entries WHERE guild_id = ? AND idem_key = ?', [$gid, $idemKey]);
        if ($dup !== null) {
            if ((int) $dup['delta'] !== $delta || $dup['reason'] !== $reason) {
                throw new LedgerException('idempotency_conflict');
            }
            return ['seq' => (int) $dup['seq'], 'balance' => (int) $w['metal'], 'replayed' => true];
        }
        $balance = (int) $w['metal'] + $delta;
        if ($balance < 0) {
            throw new LedgerException('insufficient_funds');
        }
        if ($delta > 0 && $balance > $cap) {
            throw new GameException('guild_storage_full');
        }
        $seq = (int) $w['seq'] + 1;
        $prev = (string) $w['last_hash'];
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $hash = self::seal($prev, $gid, $seq, $delta, $balance, $reason, $idemKey, $actorId, $now);
        Db::exec(
            'INSERT INTO guild_ledger_entries (guild_id, seq, delta, balance_after, reason, idem_key, actor_id, prev_hash, entry_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$gid, $seq, $delta, $balance, $reason, $idemKey, $actorId, $prev, $hash, $now]
        );
        Db::exec('UPDATE guild_wallets SET metal = ?, seq = ?, last_hash = ?, updated_at = UTC_TIMESTAMP() WHERE guild_id = ?', [$balance, $seq, $hash, $gid]);
        return ['seq' => $seq, 'balance' => $balance, 'replayed' => false];
    }

    /** Vérifie une guilde de bout en bout (chaîne, soldes, solde final). @return list<string> anomalies (vide = intègre) */
    public static function verify(int $gid): array
    {
        $w = Db::one('SELECT metal, seq, last_hash FROM guild_wallets WHERE guild_id = ?', [$gid]);
        if ($w === null) {
            return (int) Db::val('SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id = ?', [$gid]) > 0 ? ['no_wallet'] : [];
        }
        $errors = [];
        $prev = self::GENESIS;
        $balance = 0;
        $seq = 0;
        foreach (Db::all('SELECT * FROM guild_ledger_entries WHERE guild_id = ? ORDER BY seq', [$gid]) as $e) {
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
            $calc = self::seal((string) $e['prev_hash'], $gid, (int) $e['seq'], (int) $e['delta'], (int) $e['balance_after'], (string) $e['reason'],
                (string) $e['idem_key'], $e['actor_id'] === null ? null : (int) $e['actor_id'], (string) $e['created_at']);
            if (!hash_equals($calc, (string) $e['entry_hash'])) {
                $errors[] = 'hmac@' . $e['seq'];
            }
            $prev = (string) $e['entry_hash'];
        }
        if ((int) $w['metal'] !== $balance) {
            $errors[] = 'wallet_balance';
        }
        if ((int) $w['seq'] !== $seq || (string) $w['last_hash'] !== $prev) {
            $errors[] = 'wallet_head';
        }
        return $errors;
    }

    /** Toutes les guildes qui ont un stock. @return array{guilds:int, bad:int} */
    public static function verifyAll(): array
    {
        $bad = 0;
        $ids = Db::col('SELECT guild_id FROM guild_wallets UNION SELECT DISTINCT guild_id FROM guild_ledger_entries');
        foreach ($ids as $gid) {
            if (self::verify((int) $gid) !== []) {
                $bad++;
            }
        }
        return ['guilds' => count($ids), 'bad' => $bad];
    }

    private static function seal(string $prev, int $gid, int $seq, int $delta, int $balance, string $reason, string $idemKey, ?int $actorId, string $createdAt): string
    {
        $hex = (string) cfg('LEDGER_KEY', '');
        if (preg_match('/^[a-f0-9]{64}$/', $hex) !== 1) {
            throw new LedgerException('ledger_key_missing');
        }
        $data = implode('|', ['guild', $prev, $gid, $seq, $delta, $balance, $reason, $idemKey, $actorId === null ? '' : (string) $actorId, $createdAt]);
        return hash_hmac('sha256', $data, (string) hex2bin($hex));
    }
}
