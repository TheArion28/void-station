<?php
declare(strict_types=1);

namespace Hq\Security;

use App\Core\Db;

/**
 * Contrôle d'accès du HQ (B5) : permissions atomiques « module.ressource.action », refus par défaut.
 * Aucune vérification par nom de grade dans le code : seul l'ensemble de permissions du grade compte.
 * Vérifié à CHAQUE requête, en base (un changement de grade ou une désactivation s'applique immédiatement).
 */
final class Rbac
{
    public static function can(string $permission): bool
    {
        $id = StaffAuth::id();
        if ($id === null) {
            return false;
        }
        return (bool) Db::val(
            "SELECT 1 FROM hq_staff s
             JOIN hq_role_permissions rp ON rp.role_id = s.role_id
             JOIN hq_permissions p ON p.id = rp.permission_id
             WHERE s.id = ? AND s.status = 'active' AND p.slug = ?",
            [$id, $permission]
        );
    }

    /** Refuse (403 générique, sans dire si la ressource existe) et journalise. */
    public static function enforce(string $permission): void
    {
        if (self::can($permission)) {
            return;
        }
        $staff = StaffAuth::current();
        Audit::record('rbac.denied', 'denied', [
            'staff_id' => StaffAuth::id(), 'actor' => $staff['username'] ?? null, 'role' => $staff['role_slug'] ?? null,
            'details' => ['permission' => $permission],
        ], false);
        abort(403);
    }

    /** @return list<array{slug:string, class:string, description:string}> permissions du compte connecté */
    public static function listForCurrent(): array
    {
        $id = StaffAuth::id();
        if ($id === null) {
            return [];
        }
        return Db::all(
            "SELECT p.slug, p.action_class AS class, p.description FROM hq_staff s
             JOIN hq_role_permissions rp ON rp.role_id = s.role_id
             JOIN hq_permissions p ON p.id = rp.permission_id
             WHERE s.id = ? ORDER BY p.slug",
            [$id]
        );
    }
}
