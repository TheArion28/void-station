<?php
declare(strict_types=1);

namespace App\Game;

use App\Core\Db;
use App\Core\Logger;
use PDOException;

/**
 * Purge des comptes joueurs jamais actives (DEC-039, 0.1b-10). Appelee par le cron, sous le verrou 'voidstation_cron'.
 *
 * Un compte « pending », sans e-mail verifie, cree il y a plus de RETENTION_DAYS jours ne peut plus etre active (le lien d'activation
 * a expire) : il retient inutilement un pseudo et une adresse e-mail. Il est supprime. Ses jetons partent avec lui (cle etrangere CASCADE).
 *
 * Garde-fous, de l'exterieur vers l'interieur :
 *   1. le declencheur MariaDB users_guard_delete refuse au compte void_app toute suppression qui ne remplit pas ces memes conditions ;
 *   2. les cles etrangeres RESTRICT (portefeuille, station, registre, ajustements, pannes) refusent la suppression d'un compte
 *      qui a une trace economique ;
 *   3. la condition ci-dessous, redite dans la requete de suppression elle-meme (pas seulement dans la selection) ;
 *   4. une suppression par identifiant, dans sa propre instruction : un compte refuse (cle etrangere...) est journalise et saute,
 *      il ne bloque ni les autres ni les passages suivants ; au plus BATCH comptes par passage.
 */
final class AccountPurge
{
    public const RETENTION_DAYS = 7;
    public const BATCH = 200;

    /** @return int nombre de comptes supprimes */
    public static function run(): int
    {
        $ids = Db::col(
            "SELECT id FROM users
             WHERE status = 'pending' AND email_verified_at IS NULL
               AND created_at < UTC_TIMESTAMP() - INTERVAL " . self::RETENTION_DAYS . ' DAY
             ORDER BY id LIMIT ' . self::BATCH
        );
        $deleted = 0;
        foreach ($ids as $id) {
            try {
                $deleted += Db::exec(
                    "DELETE FROM users
                     WHERE id = ? AND status = 'pending' AND email_verified_at IS NULL
                       AND created_at < UTC_TIMESTAMP() - INTERVAL " . self::RETENTION_DAYS . ' DAY',
                    [(int) $id]
                );
            } catch (PDOException $ex) {
                Logger::error('account_purge_skipped', ['user' => (int) $id, 'code' => (int) ($ex->errorInfo[1] ?? 0)]);
            }
        }
        if ($deleted > 0) {
            Logger::info('account_purge', ['deleted' => $deleted, 'days' => self::RETENTION_DAYS]);
        }
        return $deleted;
    }
}
