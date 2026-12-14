<?php
declare(strict_types=1);

namespace App\Security;

use App\Core\Db;

/** Limitation de débit à fenêtre fixe (table rate_limits, purge par cron). */
final class RateLimiter
{
    public static function hit(string $bucket, int $max, int $window): bool
    {
        $start = intdiv(time(), $window) * $window;
        $bucket = substr($bucket, 0, 120);
        Db::exec('INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', [$bucket, $start]);
        $hits = (int) Db::val('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $start]);
        return $hits <= $max;
    }

    public static function tooMany(string $bucket, int $max, int $window): bool
    {
        $start = intdiv(time(), $window) * $window;
        return (int) Db::val('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?', [substr($bucket, 0, 120), $start]) >= $max;
    }

    public static function clear(string $bucket): void { Db::exec('DELETE FROM rate_limits WHERE bucket = ?', [substr($bucket, 0, 120)]); }
}
