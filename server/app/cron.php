<?php
declare(strict_types=1);

/**
 * Tâches planifiées de VOID STATION. Lancé chaque minute par cron sur les DEUX VM, sous le compte vs-game.
 * Un verrou MariaDB partagé (GET_LOCK) garantit qu'une seule exécution travaille à la fois (G4).
 * Options : --force (purges immédiates et ligne de journal systématique).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', dirname(__DIR__));
define('APP_PROFILE', 'game');
define('LOG_CHANNEL', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');

use App\Core\Db;
use App\Core\Logger;
use App\Services\MailTemplates;
use App\Services\Mailer;
use App\Services\Queue;

$force = in_array('--force', $argv ?? [], true);
$started = time();
$host = mb_substr((string) gethostname(), 0, 60);

if ((int) Db::val("SELECT GET_LOCK('voidstation_cron', 0)") !== 1) {
    echo "VERROU OCCUPE : une autre execution est en cours\n";
    exit(0);
}

$sent = 0;
$failed = 0;
$purged = 0;
$status = 'ok';

try {
    // Tâches restées « en cours » après un arrêt brutal : on les remet en file
    Db::exec("UPDATE jobs SET status = 'pending', locked_at = NULL WHERE status = 'sending' AND locked_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE");

    foreach (Queue::claim(10) as $job) {
        try {
            $data = json_decode((string) $job['payload'], true);
            if ($job['type'] !== 'mail' || !is_array($data)) {
                throw new RuntimeException('job_invalide');
            }
            [$subject, $body] = MailTemplates::render((string) ($data['template'] ?? ''), (array) ($data['vars'] ?? []));
            Mailer::send((string) ($data['to'] ?? ''), $subject, $body);
            Queue::done((int) $job['id']);
            $sent++;
        } catch (Throwable $ex) {
            Queue::fail((int) $job['id'], (int) $job['attempts'], $ex->getMessage());
            Logger::error('mail_job_failed', ['job' => (int) $job['id'], 'attempt' => (int) $job['attempts'], 'err' => $ex->getMessage()]);
            $failed++;
        }
    }

    // Purges : toutes les 10 minutes seulement
    if ($force || (int) date('i') % 10 === 0) {
        $now = time();
        $purged += Db::exec('DELETE FROM sessions WHERE last_activity < ?', [$now - 86400]);
        $purged += Db::exec('DELETE FROM rate_limits WHERE window_start < ?', [$now - 86400]);
        $purged += Db::exec('DELETE FROM user_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 1 DAY OR used_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
        Db::exec("UPDATE jobs SET payload = NULL WHERE status = 'failed' AND payload IS NOT NULL AND created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY");
        $purged += Db::exec("DELETE FROM jobs WHERE (status = 'sent' AND sent_at < UTC_TIMESTAMP() - INTERVAL 7 DAY) OR (status = 'failed' AND created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY)");
        $purged += Db::exec('DELETE FROM cron_runs WHERE started_at < UTC_TIMESTAMP() - INTERVAL 30 DAY');
    }
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('cron_failed', ['err' => $ex->getMessage()]);
}

$summary = "mails=$sent echecs=$failed purges=$purged";
if ($force || $sent + $failed + $purged > 0 || $status === 'error') {
    try {
        Db::insert('cron_runs', [
            'task' => 'cron', 'host' => $host, 'started_at' => gmdate('Y-m-d H:i:s', $started),
            'finished_at' => gmdate('Y-m-d H:i:s'), 'status' => $status, 'output' => $summary,
        ]);
    } catch (Throwable $ex) {
        Logger::error('cron_runs_failed', ['err' => $ex->getMessage()]);
    }
}
Db::exec("DO RELEASE_LOCK('voidstation_cron')");
echo strtoupper($status) . " $summary ($host)\n";
