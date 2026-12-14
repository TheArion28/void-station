<?php
declare(strict_types=1);

namespace Hq\Security;

use RuntimeException;

/** Erreur métier du HQ : le code (ex. rank_forbidden) est traduit par Hq\Labels, jamais affiché tel quel. */
final class HqException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
