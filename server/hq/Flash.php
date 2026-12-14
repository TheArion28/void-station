<?php
declare(strict_types=1);

namespace Hq;

/** Message affiché une seule fois après une redirection (stocké dans la session du HQ). */
final class Flash
{
    public static function set(string $message): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['_flash'] = mb_substr($message, 0, 300);
        }
    }

    public static function pull(): ?string
    {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['_flash'])) {
            return null;
        }
        $message = (string) $_SESSION['_flash'];
        unset($_SESSION['_flash']);
        return $message;
    }
}
