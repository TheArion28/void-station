<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * Accès MariaDB via PDO — requêtes préparées natives uniquement (EMULATE_PREPARES = false).
 * Les noms de tables/colonnes dynamiques sont validés par liste de caractères stricte.
 */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                cfg('DB_HOST', '127.0.0.1'), (int) cfg('DB_PORT', 3306), (cfg('DB_NAME') ?? throw new \RuntimeException('DB_NAME manquant'))
            );
            self::$pdo = new PDO($dsn, (string) cfg('DB_USER'), (string) cfg('DB_PASS'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            self::$pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
        }
        return self::$pdo;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        foreach (array_values(array_is_list($params) ? $params : []) as $i => $v) {
            $st->bindValue($i + 1, $v, self::type($v));
        }
        if (!array_is_list($params)) {
            foreach ($params as $k => $v) {
                $st->bindValue(':' . ltrim((string) $k, ':'), $v, self::type($v));
            }
        }
        $st->execute();
        return $st;
    }

    private static function type(mixed $v): int
    {
        return match (true) {
            is_int($v) => PDO::PARAM_INT,
            is_bool($v) => PDO::PARAM_INT,
            $v === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
    }

    public static function all(string $sql, array $p = []): array { return self::run($sql, $p)->fetchAll(); }

    public static function one(string $sql, array $p = []): ?array
    {
        $r = self::run($sql, $p)->fetch();
        return $r === false ? null : $r;
    }

    public static function val(string $sql, array $p = []): mixed
    {
        $r = self::run($sql, $p)->fetchColumn();
        return $r === false ? null : $r;
    }

    public static function col(string $sql, array $p = []): array { return self::run($sql, $p)->fetchAll(PDO::FETCH_COLUMN); }

    public static function exec(string $sql, array $p = []): int { return self::run($sql, $p)->rowCount(); }

    public static function ident(string $name): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException('Identifiant SQL invalide : ' . $name);
        }
        return '`' . $name . '`';
    }

    public static function insert(string $table, array $data): int
    {
        $cols = array_map([self::class, 'ident'], array_keys($data));
        $sql = 'INSERT INTO ' . self::ident($table) . ' (' . implode(',', $cols) . ') VALUES ('
            . implode(',', array_fill(0, count($data), '?')) . ')';
        self::run($sql, array_values(array_map(fn($v) => is_bool($v) ? (int) $v : $v, $data)));
        return (int) self::pdo()->lastInsertId();
    }

    /** @param array $where colonne => valeur (égalité, ET) */
    public static function update(string $table, array $data, array $where): int
    {
        if (!$data || !$where) {
            return 0;
        }
        $set = implode(',', array_map(fn($c) => self::ident($c) . '=?', array_keys($data)));
        $w = implode(' AND ', array_map(fn($c) => self::ident($c) . '=?', array_keys($where)));
        $vals = array_merge(array_values($data), array_values($where));
        return self::exec('UPDATE ' . self::ident($table) . " SET $set WHERE $w",
            array_map(fn($v) => is_bool($v) ? (int) $v : $v, $vals));
    }

    public static function delete(string $table, array $where): int
    {
        $w = implode(' AND ', array_map(fn($c) => self::ident($c) . '=?', array_keys($where)));
        return self::exec('DELETE FROM ' . self::ident($table) . " WHERE $w", array_values($where));
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
