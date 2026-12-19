<?php
declare(strict_types=1);

namespace App\Security;

use App\Core\Config;
use App\Core\Db;
use App\Core\Logger;

/**
 * Blocage automatique des adresses IP abusives (0.1b-10). Les regles chiffrees sont dans BanRules.
 *
 * - afterEvent() : appelee par SecurityLog::record APRES l'ecriture d'un evenement. Compte les evenements de l'adresse dans la
 *   fenetre ; au seuil, ecrit UN blocage (une seule ligne active par adresse, meme sous requetes simultanees).
 * - secondsLeft() : appelee au demarrage de chaque requete (kernel.php) ; > 0 : la requete est refusee.
 * - Apres une levee, le compteur repart de zero : seuls les evenements POSTERIEURS au dernier blocage ou a sa levee comptent
 *   (sinon un seul nouvel evenement re-bloquerait aussitot l'adresse que l'on vient de liberer).
 * - Les requetes refusees n'ecrivent aucun evenement : un inonde de requetes ne remplit pas la table.
 * - Le temps vient de MariaDB (UTC_TIMESTAMP), jamais de l'horloge de PHP.
 */
final class IpBan
{
    /** Secondes restantes d'un blocage actif pour cette adresse, ou null. Une panne de base n'empeche jamais de servir (log). */
    public static function secondsLeft(string $ip): ?int
    {
        try {
            $s = Db::val(
                'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), MAX(expires_at)) FROM ip_bans
                 WHERE ip = ? AND lifted_at IS NULL AND expires_at > UTC_TIMESTAMP()',
                [$ip]
            );
            return $s === null ? null : max(1, (int) $s);
        } catch (\Throwable $ex) {
            Logger::error('ban_check_failed', ['err' => $ex->getMessage()]);
            return null;
        }
    }

    /** @return bool vrai si un blocage vient d'etre cree par cet appel */
    public static function afterEvent(string $ip): bool
    {
        if (BanRules::exempt($ip, BanRules::parseAllow((string) Config::get('BAN_ALLOW', '')))) {
            return false;
        }
        $count = (int) Db::val(
            'SELECT COUNT(*) FROM security_events e
             WHERE e.ip = ? AND e.created_at > GREATEST(
               UTC_TIMESTAMP() - INTERVAL ' . BanRules::WINDOW_SECONDS . " SECOND,
               COALESCE((SELECT MAX(GREATEST(b.created_at, COALESCE(b.lifted_at, b.created_at))) FROM ip_bans b WHERE b.ip = e.ip), '1970-01-01 00:00:01')
             )",
            [$ip]
        );
        if (!BanRules::shouldBan($count)) {
            return false;
        }
        $made = Db::exec(
            'INSERT INTO ip_bans (ip, profile, events, expires_at)
             SELECT ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ' . BanRules::DURATION_SECONDS . ' SECOND FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM ip_bans WHERE ip = ? AND lifted_at IS NULL AND expires_at > UTC_TIMESTAMP())',
            [$ip, defined('APP_PROFILE') ? APP_PROFILE : 'cli', min($count, 65535), $ip]
        );
        if ($made > 0) {
            Logger::warning('autoban', [
                'profile' => defined('APP_PROFILE') ? APP_PROFILE : 'cli', 'ip' => (string) @inet_ntop($ip),
                'events' => $count, 'minutes' => intdiv(BanRules::DURATION_SECONDS, 60),
            ]);
        }
        return $made > 0;
    }
}
