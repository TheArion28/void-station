<?php
declare(strict_types=1);

namespace App\Core;

/** Journal applicatif JSON-lines dans storage/logs/app.log. */
final class Logger
{
    public static function log(string $level, string $msg, array $ctx = []): void
    {
        $line = json_encode([
            'ts' => gmdate('c'), 'level' => $level, 'msg' => $msg, 'ctx' => $ctx,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        @file_put_contents(BASE_PATH . '/storage/logs/' . (PHP_SAPI === 'cli' ? 'cli' : APP_PROFILE) . '/app.log', $line, FILE_APPEND | LOCK_EX);
    }

    public static function error(string $msg, array $ctx = []): void { self::log('error', $msg, $ctx); }
    public static function info(string $msg, array $ctx = []): void { self::log('info', $msg, $ctx); }
    public static function warning(string $msg, array $ctx = []): void { self::log('warning', $msg, $ctx); }
}
