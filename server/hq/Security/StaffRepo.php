<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/** Lectures communes sur le personnel et les grades. */
final class StaffRepo
{
    public static function find(int $id): ?array
    {
        return Db::one(
            'SELECT s.id, s.username, s.email, s.status, s.role_id, r.slug AS role_slug, r.name AS role_name, r.weight AS role_weight
             FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE s.id = ?',
            [$id]
        );
    }

    /** Poids du grade d'un compte ACTIF, ou null. Relu en base au moment de l'action (jamais une valeur mise en cache). */
    public static function weightOf(int $id): ?int
    {
        $w = Db::val("SELECT r.weight FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE s.id = ? AND s.status = 'active'", [$id]);
        return ($w === null || $w === false) ? null : (int) $w;
    }

    /**
     * Grades attribuables par un compte de ce poids : strictement inférieurs, hors grade exclu.
     * Le grade de secours n'est JAMAIS attribuable depuis le HQ (DEC-055) : il ne se gère que par la commande SSH.
     */
    public static function assignableRoles(int $weight, ?int $excludeRoleId = null): array
    {
        return Db::all(
            'SELECT id, slug, name, weight FROM hq_roles WHERE weight < ? AND id <> ? AND slug <> ? ORDER BY weight DESC',
            [$weight, $excludeRoleId ?? 0, Breakglass::ROLE]
        );
    }
}
