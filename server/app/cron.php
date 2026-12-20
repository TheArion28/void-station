<?php
declare(strict_types=1);

/**
 * Tâches planifiées de VOID STATION. Lancé chaque minute par cron sur les DEUX VM, sous le compte vs-game.
 * Un verrou MariaDB partagé (GET_LOCK) garantit qu'une seule exécution travaille à la fois (G4).
 * Options : --force (purges immédiates et ligne de journal systématique), --reconcile (rapprochement immédiat).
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
use App\Game\AccountPurge;
use App\Game\Guild;
use App\Game\GuildEvents;
use App\Game\GuildLife;
use App\Game\AdjustmentApplier;
use App\Game\FaultActivator;
use App\Game\Instability;
use App\Game\Journal;
use App\Game\PausePurge;
use App\Game\Reconciliation;
use App\Game\Station;
use App\Services\AlertMailer;
use App\Services\MailTemplates;
use App\Services\Mailer;
use App\Services\Queue;

$force = in_array('--force', $argv ?? [], true);
$forceReconcile = in_array('--reconcile', $argv ?? [], true);
$started = time();
$host = mb_substr((string) gethostname(), 0, 60);

if ((int) Db::val("SELECT GET_LOCK('voidstation_cron', 0)") !== 1) {
    echo "VERROU OCCUPE : une autre execution est en cours\n";
    exit(0);
}

$sent = 0;
$failed = 0;
$purged = 0;
$adjApplied = 0;
$adjFailed = 0;
$faultsHandled = 0;
$eventsHandled = 0;
$storageDone = 0;
$alerts = 0;
$recon = null;
$status = 'ok';

// Alertes du HQ (compte de secours) : mises en file AVANT l'envoi des e-mails, pour partir dans la même minute.
// Étape indépendante : un incident ici ne bloque ni les e-mails ni le reste.
try {
    $al = AlertMailer::run();
    $alerts = $al['queued'] + $al['skipped'];
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('alerts_failed', ['err' => $ex->getMessage()]);
}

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
        $purged += Db::exec('DELETE FROM reconciliation_runs WHERE started_at < UTC_TIMESTAMP() - INTERVAL 90 DAY');
        // Périodes de veille que le calcul ne lira plus jamais (DEC-096, DEC-097)
        $purged += PausePurge::run();
        // Journal du joueur : faits de plus de 90 jours, notifications de plus de 60 jours (0.1b-8B)
        $purged += Journal::purge();
    }
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('cron_failed', ['err' => $ex->getMessage()]);
}

// Comptes joueurs jamais activés depuis plus de 7 jours (DEC-039, 0.1b-10) : toutes les 10 minutes, étape indépendante
try {
    if ($force || (int) date('i') % 10 === 0) {
        $purged += AccountPurge::run();
    }
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('account_purge_failed', ['err' => $ex->getMessage()]);
}

// 0.2-3 : evenements de guilde : echus -> echec (rien n'est pris), puis ouverture automatique des evenements dus. Etape independante.
try {
    GuildEvents::closeExpired();
    GuildEvents::openDue();
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('guild_events_failed', ['err' => $ex->getMessage()]);
}

// 0.2-5 : cycle de vie des guildes : dissolutions approuvees par le HQ (partage du stock), puis succession des fondateurs absents.
// Etape independante ; chaque guilde dans sa propre transaction.
try {
    GuildLife::dissolveDue();
    GuildLife::succeedDue();
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('guild_life_failed', ['err' => $ex->getMessage()]);
}

// 0.2-1 : invitations et demandes de guilde echues (7 jours) passees en « expiree ». Etape independante.
try {
    Guild::expire();
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('guild_expire_failed', ['err' => $ex->getMessage()]);
}

// Ajustements approuvés par le HQ : étape indépendante, un incident ici ne bloque ni les e-mails ni le rapprochement
try {
    $adj = AdjustmentApplier::applyApproved();
    $adjApplied = $adj['applied'];
    $adjFailed = $adj['failed'];
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('adjustments_failed', ['err' => $ex->getMessage()]);
}

// Pannes de réacteur approuvées par le HQ : expiration, péremption, activation (étape indépendante)
try {
    $f = FaultActivator::run();
    $faultsHandled = $f['processed'] + $f['expired'] + $f['stale'];
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('faults_failed', ['err' => $ex->getMessage()]);
}

// Evenements d'instabilite (0.1b-8C) : delais depasses fermes, effets en attente appliques, et ouverture automatique SEULEMENT si
// EVENTS_AUTO=1 (desactive par defaut : un evenement s'ouvre alors a la main, par cli_event_open.php). Etape independante.
try {
    $auto = in_array(\App\Core\Config::get('EVENTS_AUTO', '0'), ['1', 1, true], true); // « true » est lu comme booleen par Config
    $ev = Instability::cron($auto);
    $eventsHandled = $ev['closed'] + $ev['applied'] + $ev['opened'];
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('events_failed', ['err' => $ex->getMessage()]);
}

// 0.2-7 : travaux du stock finis : la station est reglee (niveau atteint, journal date de la fin exacte, veille de l'extracteur
// refermee si le stock n'est plus plein) sans attendre que le joueur revienne. Etape independante ; un joueur par transaction.
try {
    foreach (Db::all('SELECT user_id FROM stations WHERE storage_ready_at IS NOT NULL AND storage_ready_at <= UTC_TIMESTAMP() ORDER BY storage_ready_at LIMIT 200') as $r) {
        try {
            Station::settle((int) $r['user_id']);
            $storageDone++;
        } catch (Throwable $ex) {
            $status = 'error';
            Logger::error('storage_settle_failed', ['user' => (int) $r['user_id'], 'err' => $ex->getMessage()]);
        }
    }
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('storage_cron_failed', ['err' => $ex->getMessage()]);
}

// Rapprochement quotidien du registre
try {
    if ($forceReconcile || Reconciliation::dueNow()) {
        $recon = Reconciliation::run();
    }
} catch (Throwable $ex) {
    $status = 'error';
    Logger::error('reconciliation_cron_failed', ['err' => $ex->getMessage()]);
}

$summary = "mails=$sent echecs=$failed purges=$purged ajust=$adjApplied/$adjFailed pannes=$faultsHandled alertes=$alerts evenements=$eventsHandled stocks=$storageDone";
if ($recon !== null) {
    $summary .= ' rapprochement=' . $recon['status'] . ':' . $recon['anomalies'];
}
if ($force || $sent + $failed + $purged + $adjApplied + $adjFailed + $faultsHandled + $alerts + $eventsHandled + $storageDone > 0 || $recon !== null || $status === 'error') {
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
