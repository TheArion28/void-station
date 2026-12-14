<?php
declare(strict_types=1);

namespace App\Game;

use RuntimeException;

/** Erreur de règle de jeu (relay_not_ready…). Le code est traduit par le front, jamais affiché tel quel. */
final class GameException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
