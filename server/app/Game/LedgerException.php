<?php
declare(strict_types=1);

namespace App\Game;

use RuntimeException;

/** Erreur métier du registre. Le code (insufficient_funds, over_capacity…) est traduit par le front, jamais affiché tel quel. */
final class LedgerException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
