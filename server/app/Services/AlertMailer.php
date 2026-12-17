<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\Logger;

/**
 * Envoi par e-mail des alertes déposées par le HQ (hq_alerts), par le cron du JEU : le HQ n'a volontairement aucun
 * accès à la messagerie. Droits : le jeu lit les colonnes d'envoi et ne modifie que mail_state et mailed_at.
 *
 * - Destinataires : ALERT_EMAIL dans config/game/.env, adresses séparées par des virgules, 5 au plus.
 *   Sans destinataire valide, l'alerte passe en « skipped » : elle reste visible dans le HQ.
 * - Une alerte n'est mise en file qu'une fois (mise à jour conditionnelle sur mail_state = 'pending', dans la même
 *   transaction que l'insertion des e-mails), même si les deux VM passaient en même temps.
 */
final class AlertMailer
{
    public const MAX_RECIPIENTS = 5;

    /** @return list<string> adresses valides, sans doublon, 5 au plus (les suivantes sont ignorées et signalées) */
    public static function recipients(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $mail = strtolower(trim($part));
            if ($mail === '' || strlen($mail) > 190 || preg_match('/[\x00-\x1F\x7F]/', $mail) === 1
                || filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
                Logger::error('alert_email_invalid', ['position' => count($out) + 1]);
                continue;
            }
            $out[$mail] = true;
        }
        $list = array_keys($out);
        if (count($list) > self::MAX_RECIPIENTS) {
            Logger::error('alert_email_too_many', ['count' => count($list)]);
            $list = array_slice($list, 0, self::MAX_RECIPIENTS);
        }
        return $list;
    }

    /** @return array{queued:int, skipped:int} */
    public static function run(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $to = self::recipients(cfg('ALERT_EMAIL', ''));
        $queued = 0;
        $skipped = 0;
        $rows = Db::all(
            "SELECT id, level, kind, message, created_at FROM hq_alerts WHERE mail_state = 'pending' ORDER BY id LIMIT " . $limit
        );
        foreach ($rows as $a) {
            $state = $to === [] ? 'skipped' : 'queued';
            $done = Db::tx(function () use ($a, $to, $state): bool {
                $n = Db::exec(
                    "UPDATE hq_alerts SET mail_state = ?, mailed_at = UTC_TIMESTAMP() WHERE id = ? AND mail_state = 'pending'",
                    [$state, (int) $a['id']]
                );
                if ($n !== 1) {
                    return false;
                }
                foreach ($to as $mail) {
                    Queue::push('mail', ['to' => $mail, 'template' => 'hq_alert', 'vars' => [
                        'level' => (string) $a['level'], 'kind' => (string) $a['kind'],
                        'message' => (string) $a['message'], 'at' => (string) $a['created_at'],
                    ]]);
                }
                return true;
            });
            if ($done) {
                $state === 'queued' ? $queued++ : $skipped++;
            }
        }
        return ['queued' => $queued, 'skipped' => $skipped];
    }
}
