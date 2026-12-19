<?php
declare(strict_types=1);

/**
 * Blocages automatiques d'adresses IP (0.1b-10) : consultation et levee. Voir docs/AUTOBAN.md.
 * A lancer en root sur web-vm-01, toujours sous le compte du HQ :
 *
 *   runuser -u vs-hq -- php /var/www/voidstation.shendow.fr/hq/cli_hq_ban.php list              blocages en cours
 *   runuser -u vs-hq -- php .../hq/cli_hq_ban.php list --tous                                   les 30 derniers (en cours, leves, echus)
 *   runuser -u vs-hq -- php .../hq/cli_hq_ban.php status 203.0.113.7                            une adresse : bloquee ? evenements recents
 *   runuser -u vs-hq -- php .../hq/cli_hq_ban.php lift NUMERO Motif de la levee, 10 caracteres au moins
 *
 * La levee est inscrite dans le journal d'audit signe (ban.lift) : si l'audit echoue, la levee echoue (tout ou rien).
 * Codes de sortie : 0 fait, 1 refuse (raison affichee), 2 usage ou erreur technique.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', dirname(__DIR__));
define('APP_PROFILE', 'hq');
define('LOG_CHANNEL', 'hq');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/hq/.env');

use App\Core\Db;
use App\Security\BanRules;
use Hq\Security\Audit;
use Hq\Security\HqException;

const BAN_REFUS = [
    'ban_id' => 'numero de blocage invalide (un entier : voir "list")',
    'ban_reason' => 'motif obligatoire, au moins 10 caracteres',
    'ban_not_active' => 'ce blocage n\'existe pas, est deja leve ou est deja echu',
    'ban_ip' => 'adresse IP invalide',
];

function ban_row(array $r): string
{
    $state = $r['lifted_at'] !== null ? 'leve' : ((int) $r['live'] === 1 ? 'EN COURS' : 'echu');
    return sprintf(
        '%-6d %-40s %-5s %4d  %s -> %s  %s',
        (int) $r['id'], (string) @inet_ntop((string) $r['ip']), $r['profile'], (int) $r['events'],
        $r['created_at'], $r['expires_at'], $state . ($r['lifted_by'] !== null ? ' par ' . $r['lifted_by'] : '')
    );
}

function ban_list(bool $all): int
{
    $rows = Db::all(
        'SELECT id, ip, profile, events, created_at, expires_at, lifted_at, lifted_by, (lifted_at IS NULL AND expires_at > UTC_TIMESTAMP()) AS live
         FROM ip_bans ' . ($all ? '' : 'WHERE lifted_at IS NULL AND expires_at > UTC_TIMESTAMP() ') . 'ORDER BY id DESC LIMIT 30'
    );
    echo "numero adresse                                  profil evts  cree (UTC) -> echeance (UTC)  etat\n";
    foreach ($rows as $r) {
        echo ban_row($r) . "\n";
    }
    echo count($rows) === 0 ? "aucun blocage\n" : '(' . count($rows) . " ligne(s))\n";
    return 0;
}

function ban_status(string $ip): int
{
    $bin = filter_var($ip, FILTER_VALIDATE_IP) !== false ? @inet_pton($ip) : false;
    if ($bin === false) {
        throw new HqException('ban_ip');
    }
    $left = App\Security\IpBan::secondsLeft($bin);
    $n = (int) Db::val(
        'SELECT COUNT(*) FROM security_events WHERE ip = ? AND created_at > UTC_TIMESTAMP() - INTERVAL ' . BanRules::WINDOW_SECONDS . ' SECOND',
        [$bin]
    );
    printf("bloquee        : %s\n", $left === null ? 'non' : 'oui, encore ' . (int) ceil($left / 60) . ' min');
    printf("evenements     : %d sur les %d dernieres minutes (seuil %d)\n", $n, intdiv(BanRules::WINDOW_SECONDS, 60), BanRules::THRESHOLD);
    printf("jamais bloquee : %s\n", BanRules::exempt($bin, BanRules::parseAllow((string) \App\Core\Config::get('BAN_ALLOW', ''))) ? 'oui (adresse locale ou BAN_ALLOW)' : 'non');
    return 0;
}

function ban_lift(string $rawId, string $reason): int
{
    if (preg_match('/^[1-9]\d{0,17}$/', $rawId) !== 1) {
        throw new HqException('ban_id');
    }
    $reason = (string) Audit::clean($reason, 200);
    if (mb_strlen($reason) < 10) {
        throw new HqException('ban_reason');
    }
    $id = (int) $rawId;
    $pdo = Db::pdo();
    $pdo->beginTransaction();
    try {
        $n = Db::exec(
            "UPDATE ip_bans SET lifted_at = UTC_TIMESTAMP(), lifted_by = 'ssh', lift_reason = ?
             WHERE id = ? AND lifted_at IS NULL AND expires_at > UTC_TIMESTAMP()",
            [$reason, $id]
        );
        if ($n !== 1) {
            throw new HqException('ban_not_active');
        }
        Audit::record('ban.lift', 'ok', ['actor' => 'console', 'role' => 'ssh', 'target_type' => 'ip_ban', 'target_id' => (string) $id, 'details' => ['reason' => $reason]]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
    echo "OK blocage $id leve (journal d'audit : ban.lift). Le compteur de l'adresse repart de zero.\n";
    return 0;
}

$cmd = (string) ($argv[1] ?? '');
try {
    switch ($cmd) {
        case 'list':
            exit(ban_list(($argv[2] ?? '') === '--tous'));
        case 'status':
            exit(ban_status((string) ($argv[2] ?? '')));
        case 'lift':
            exit(ban_lift((string) ($argv[2] ?? ''), implode(' ', array_slice($argv, 3))));
        default:
            fwrite(STDERR, "usage : cli_hq_ban.php list [--tous] | status ADRESSE | lift NUMERO MOTIF...\n");
            exit(2);
    }
} catch (HqException $ex) {
    fwrite(STDERR, 'REFUSE ' . $ex->errorCode . ' : ' . (BAN_REFUS[$ex->errorCode] ?? $ex->errorCode) . "\n");
    exit(1);
} catch (Throwable $ex) {
    fwrite(STDERR, 'ERREUR ' . $ex::class . ' : ' . $ex->getMessage() . "\n");
    exit(2);
}
