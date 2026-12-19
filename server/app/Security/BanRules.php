<?php
declare(strict_types=1);

namespace App\Security;

/**
 * Regles du blocage automatique des adresses IP (0.1b-10). Pur : aucune base, aucune requete, testable partout.
 *
 * Seuil : 15 evenements de securite d'une meme adresse en 10 minutes -> blocage d'une heure (proposition du dossier de reprise).
 * Jamais bloquees : l'adresse locale (127.0.0.1, ::1 : les tests et le cron y tournent), une adresse illisible (sinon toutes les
 * requetes sans adresse lisible partageraient UN blocage), et les adresses de la liste BAN_ALLOW du .env (la sienne, par exemple).
 */
final class BanRules
{
    public const THRESHOLD = 15;
    public const WINDOW_SECONDS = 600;
    public const DURATION_SECONDS = 3600;
    public const MAX_ALLOW = 50;

    /** Forme canonique : une adresse IPv4 ecrite en IPv6 (::ffff:a.b.c.d) redevient ses 4 octets ; le reste est inchange. */
    public static function canon(string $bin): string
    {
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($bin, 12);
        }
        return $bin;
    }

    /** Une adresse exploitable : 4 ou 16 octets, et pas l'adresse « inconnue » (tout a zero) de ip_bin(). */
    public static function usable(string $bin): bool
    {
        $c = self::canon($bin);
        return (strlen($c) === 4 || strlen($c) === 16) && $c !== str_repeat("\0", strlen($c));
    }

    public static function loopback(string $bin): bool
    {
        $c = self::canon($bin);
        return $c === "\x7f\x00\x00\x01" || $c === str_repeat("\0", 15) . "\x01";
    }

    /**
     * Liste « a ne jamais bloquer » : adresses separees par des virgules ou des espaces. Une entree illisible est ignoree
     * (jamais d'erreur au demarrage d'une requete) ; au plus MAX_ALLOW entrees. Retour : adresses canoniques binaires.
     *
     * @return list<string>
     */
    public static function parseAllow(string $csv): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $csv, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
            $bin = filter_var($item, FILTER_VALIDATE_IP) !== false ? @inet_pton($item) : false;
            if ($bin !== false && self::usable($bin)) {
                $out[self::canon($bin)] = true;
            }
            if (count($out) >= self::MAX_ALLOW) {
                break;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /** @param list<string> $allow retour de parseAllow() */
    public static function exempt(string $bin, array $allow): bool
    {
        return !self::usable($bin) || self::loopback($bin) || in_array(self::canon($bin), $allow, true);
    }

    public static function shouldBan(int $count): bool
    {
        return $count >= self::THRESHOLD;
    }
}
