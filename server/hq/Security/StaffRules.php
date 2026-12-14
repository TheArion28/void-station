<?php
declare(strict_types=1);

namespace Hq\Security;

/** Règles pures (sans base de données) de la gestion du personnel : testables isolément. */
final class StaffRules
{
    /** Anti-escalade : on n'agit que sur un grade STRICTEMENT inférieur au sien. */
    public static function outranks(int $actorWeight, int $targetWeight): bool
    {
        return $actorWeight > $targetWeight;
    }

    public static function usernameError(string $username): ?string
    {
        return preg_match('/^[A-Za-z0-9_-]{3,40}$/', $username) === 1 ? null : 'username_invalid';
    }

    public static function emailError(string $email): ?string
    {
        return ($email !== '' && strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) ? null : 'email_invalid';
    }

    /** Motif d'une demande : texte nettoyé (5 à 255 caractères), ou null s'il est trop court. */
    public static function cleanReason(string $raw): ?string
    {
        $clean = Audit::clean($raw, 255);
        return ($clean !== null && mb_strlen($clean) >= 5) ? $clean : null;
    }

    /** Code d'invitation saisi -> 32 caractères base32 en majuscules, ou null. Espaces, tirets et minuscules tolérés. */
    public static function normalizeCode(string $input): ?string
    {
        $code = strtoupper((string) preg_replace('/[\s-]+/', '', $input));
        return preg_match('/^[A-Z2-7]{32}$/', $code) === 1 ? $code : null;
    }

    /** Empreinte stockée en base : le code en clair n'y figure jamais. */
    public static function codeHash(string $normalizedCode): string
    {
        return hash('sha256', 'hq-invite-v1|' . $normalizedCode);
    }

    /** Affichage par groupes de 4 : XXXX-XXXX-... (8 groupes). */
    public static function groupCode(string $normalizedCode): string
    {
        return rtrim(chunk_split($normalizedCode, 4, '-'), '-');
    }
}
