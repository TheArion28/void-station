<?php
declare(strict_types=1);

namespace App\Game;

/**
 * Règles pures des guildes (lot 0.2-1), sans base de données : testées par unit-guild.php.
 *
 * - Nom : 3 à 24 caractères, lettres (accents compris), chiffres, espace, trait d'union, apostrophe ; pas d'espace au début, à la
 *   fin ni en double. L'unicité porte sur la forme normalisée (key) : « Ordre du Vide » et « ordre du vide » sont le même nom.
 * - Mots réservés : un nom ne peut pas se faire passer pour l'équipe du jeu (modération complète au lot 0.2-4, par le HQ).
 * - Droits par rôle : une table fermée. Le fondateur peut tout ; l'officier invite, traite les demandes et exclut un simple membre.
 * - Les valeurs réglables (coût de création, taille maximale) viennent de game_tunables ; DEFAULTS sert seulement si la ligne manque.
 */
final class GuildRules
{
    public const MODES = ['open', 'invite', 'request'];
    public const ROLES = ['founder', 'officer', 'member'];
    public const DEFAULTS = [
        'guild_create_cost' => 150, 'guild_max_members' => 20, 'guild_donation_daily_cap' => 100, 'guild_metal_cap' => 5000,
        // 0.2-3 : restauration du réacteur (décisions du 19/12)
        'guild_reactor_base' => 300, 'guild_reactor_step' => 100, 'guild_reactor_days' => 7, 'guild_reactor_min_age_days' => 7,
        'guild_reactor_retry_hours' => 24, 'guild_reactor_storage_bonus' => 2500,
        // 0.2-5 : succession du fondateur absent, ancienneté minimale pour une part du stock à la dissolution (décisions du 20/12)
        'guild_succession_days' => 14, 'guild_share_min_days' => 7,
    ];
    /** Bornes de chaque réglage (les mêmes que les CHECK de game_tunables) */
    private const BOUNDS = [
        'guild_create_cost' => [0, 100000], 'guild_max_members' => [2, 100], 'guild_donation_daily_cap' => [1, 100000],
        'guild_metal_cap' => [100, 10000000], 'guild_reactor_base' => [1, 1000000], 'guild_reactor_step' => [0, 1000000],
        'guild_reactor_days' => [1, 60], 'guild_reactor_min_age_days' => [0, 365], 'guild_reactor_retry_hours' => [1, 720],
        'guild_reactor_storage_bonus' => [0, 10000000], 'guild_succession_days' => [7, 90], 'guild_share_min_days' => [0, 90],
    ];
    /** 0.2-5 : emblème collectif, catalogue fixe (le front dessine chaque symbole et chaque couleur ; aucun texte des joueurs) */
    public const EMBLEM_SYMBOLS = 12;
    public const EMBLEM_COLORS = 8;
    /** Membres actifs retenus au plus pour l'objectif (cahier 7.2) */
    public const REACTOR_MAX_MEMBERS = 20;
    /** Analyses : une par membre actif retenu, 3 au plus */
    public const REACTOR_MAX_ANALYSES = 3;
    public const REACTOR_FORMULA = 'reactor-v1';
    /** Plus gros don accepté en une fois (le plafond journalier borne de toute façon le total) */
    public const MAX_DONATION = 100000;
    public const REQUEST_DAYS = 7;
    /** Demandes en attente qu'un joueur peut avoir envoyées en même temps (anti-spam) */
    public const MAX_OUTGOING_REQUESTS = 5;
    /** Invitations en attente qu'une guilde peut avoir en même temps */
    public const MAX_PENDING_INVITES = 20;

    /** Mots réservés, sur la forme normalisée : mots entiers, et débuts de mot pour admin / moderat (administrateur, moderation) */
    private const RESERVED_WORDS = ['hq', 'nova', 'modo', 'staff', 'support', 'officiel', 'void station', 'equipe void'];
    private const RESERVED_PREFIXES = ['admin', 'moderat'];

    /** Actions possibles par rôle (table fermée) */
    private const CAN = [
        'founder' => ['invite', 'answer', 'cancel', 'kick_member', 'kick_officer', 'set_role', 'transfer', 'set_mode', 'install', 'set_emblem'],
        'officer' => ['invite', 'answer', 'cancel', 'kick_member', 'install'],
        'member' => [],
    ];

    public static function validName(mixed $name): bool
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
            return false;
        }
        $len = mb_strlen($name);
        if ($len < 3 || $len > 24) {
            return false;
        }
        // Lettres de toutes langues, chiffres, espace, trait d'union, apostrophe droite ; au moins 2 lettres ou chiffres
        if (preg_match("/^[\\p{L}\\p{N}](?:[\\p{L}\\p{N}' -]*[\\p{L}\\p{N}])?$/u", $name) !== 1) {
            return false;
        }
        if (preg_match('/  |--|\'\'|[ \'-]{2}/u', $name) === 1) {
            return false;
        }
        if (preg_match_all('/[\p{L}\p{N}]/u', $name) < 2) {
            return false;
        }
        return !self::reserved(self::key($name));
    }

    /** Forme normalisée : minuscules, sans accents, apostrophes et traits d'union en espaces, espaces simples. */
    public static function key(string $name): string
    {
        $s = mb_strtolower($name, 'UTF-8');
        $s = strtr($s, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e',
            'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o',
            'õ' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
        ]);
        $s = preg_replace("/['-]+/u", ' ', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return mb_substr(trim($s), 0, 24);
    }

    public static function reserved(string $key): bool
    {
        foreach (self::RESERVED_WORDS as $w) {
            if (preg_match('/(^| )' . preg_quote($w, '/') . '( |$)/u', $key) === 1) {
                return true;
            }
        }
        foreach (self::RESERVED_PREFIXES as $w) {
            if (preg_match('/(^| )' . preg_quote($w, '/') . '/u', $key) === 1) {
                return true;
            }
        }
        return false;
    }

    public static function validMode(mixed $mode): bool
    {
        return is_string($mode) && in_array($mode, self::MODES, true);
    }

    public static function can(string $role, string $action): bool
    {
        return in_array($action, self::CAN[$role] ?? [], true);
    }

    /** Peut-on exclure ce rôle ? Personne n'exclut le fondateur ; un officier n'exclut qu'un simple membre. */
    public static function canKick(string $actorRole, string $targetRole): bool
    {
        return match ($targetRole) {
            'member' => self::can($actorRole, 'kick_member'),
            'officer' => self::can($actorRole, 'kick_officer'),
            default => false,
        };
    }

    /** Un joueur peut-il entrer seul (sans invitation ni demande) ? */
    public static function canJoinDirectly(string $mode): bool
    {
        return $mode === 'open';
    }

    /** Les demandes de joueurs ne sont acceptées que si la guilde est « sur demande ». Les invitations restent possibles dans tous les modes. */
    public static function acceptsRequests(string $mode): bool
    {
        return $mode === 'request';
    }

    /** Valeur bornée d'un réglage (ligne absente ou hors bornes : valeur par défaut). */
    public static function setting(string $name, mixed $value): int
    {
        $default = self::DEFAULTS[$name] ?? 0;
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d{1,9}$/', $value) === 1)) {
            return $default;
        }
        $v = (int) $value;
        $b = self::BOUNDS[$name] ?? null;
        return $b !== null && $v >= $b[0] && $v <= $b[1] ? $v : $default;
    }

    /** Montant d'un don : un entier JSON de 1 à MAX_DONATION (pas « 5 », pas 5.0). */
    public static function validDonation(mixed $amount): bool
    {
        return is_int($amount) && $amount >= 1 && $amount <= self::MAX_DONATION;
    }

    /** Identifiant de don choisi par le client (rejouer la même requête ne donne pas deux fois) : 16 à 40 caractères sûrs. */
    public static function validDonationId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9-]{16,40}$/', $id) === 1;
    }

    /**
     * Objectif de la restauration du réacteur, figé à l'ouverture (cahier 7.2) :
     * effective = max(1, min(actifs, 20)) ; métal = base + pas x (effective - 1) ; analyses = min(effective, 3).
     * @return array{effective:int, metal:int, analyses:int}
     */
    public static function reactorTargets(int $active, int $base, int $step): array
    {
        $eff = max(1, min($active, self::REACTOR_MAX_MEMBERS));
        return ['effective' => $eff, 'metal' => $base + $step * ($eff - 1), 'analyses' => min($eff, self::REACTOR_MAX_ANALYSES)];
    }

    /** 0.2-5 : emblème du catalogue : symbole 1 à 12 et couleur 1 à 8, entiers JSON (pas « 3 », pas 3.0). */
    public static function validEmblem(mixed $symbol, mixed $color): bool
    {
        return is_int($symbol) && $symbol >= 1 && $symbol <= self::EMBLEM_SYMBOLS
            && is_int($color) && $color >= 1 && $color <= self::EMBLEM_COLORS;
    }

    /**
     * 0.2-5 : partage du stock à la dissolution, en parts égales arrondies vers le bas entre $eligible membres.
     * Aucun membre éligible : rien n'est partagé, tout le stock est perdu.
     * @return array{share:int, remainder:int}
     */
    public static function shares(int $stock, int $eligible): array
    {
        $stock = max(0, $stock);
        if ($eligible < 1) {
            return ['share' => 0, 'remainder' => $stock];
        }
        $share = intdiv($stock, $eligible);
        return ['share' => $share, 'remainder' => $stock - $share * $eligible];
    }

    /**
     * 0.2-5 : part réellement versée à un membre : ce qui rentre dans la place libre de son stock ; le reste est perdu.
     * @return array{credit:int, lost:int}
     */
    public static function fit(int $share, int $balance, int $capacity): array
    {
        $credit = max(0, min($share, $capacity - $balance));
        return ['credit' => $credit, 'lost' => max(0, $share) - $credit];
    }

    /**
     * 0.2-5 : clés d'idempotence de la dissolution. Les deux registres exigent 8 caractères au moins : « gdis:91 » (7) a été
     * refusé en production (invalid_amount). La clé du stock porte donc un suffixe fixe ; celle d'une part, le numéro du joueur.
     * Plus petits cas : « gdis:1:guild » (12) et « gdis:1:1 » (8).
     */
    public static function dissolveKey(int $gid): string
    {
        return 'gdis:' . $gid . ':guild';
    }

    public static function shareKey(int $gid, int $uid): string
    {
        return 'gdis:' . $gid . ':' . $uid;
    }
}
