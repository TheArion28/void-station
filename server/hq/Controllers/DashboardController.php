<?php
declare(strict_types=1);

namespace Hq\Controllers;

use App\Core\Db;
use App\Core\Req;
use Hq\Security\Audit;
use Hq\Security\Breakglass;
use Hq\Security\EconomyStats;
use Hq\Security\Rbac;
use Hq\Security\StaffAuth;
use Hq\View;

final class DashboardController
{
    private const PAGE_SIZE = 25;

    public function home(): string
    {
        $staff = (array) StaffAuth::current();
        $authAt = isset($_SESSION['auth_at']) && is_int($_SESSION['auth_at']) ? $_SESSION['auth_at'] : time();

        $economy = null;
        if (Rbac::can('hq.economy.view')) {
            $economy = [
                'recon' => EconomyStats::lastReconciliation(),
                'open' => EconomyStats::openCount(),
                'unbacked' => EconomyStats::unbacked(),
            ];
        }

        return View::render('home', [
            'staff' => $staff,
            'permissions' => Rbac::listForCurrent(),
            'sessionStart' => gmdate('Y-m-d H:i', $authAt) . ' UTC',
            'events' => self::pairs("SELECT type AS k, COUNT(*) AS n FROM security_events WHERE created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY GROUP BY type ORDER BY type"),
            'players' => self::pairs('SELECT status AS k, COUNT(*) AS n FROM users GROUP BY status ORDER BY status'),
            'jobs' => self::pairs('SELECT status AS k, COUNT(*) AS n FROM jobs GROUP BY status ORDER BY status'),
            'metal' => (int) Db::val('SELECT COALESCE(SUM(metal), 0) FROM wallets'),
            'auditSeq' => (int) Db::val('SELECT seq FROM hq_audit_head WHERE id = 1'),
            'economy' => $economy,
            // Compte de secours : état relu APRÈS la fermeture d'une fenêtre échue (jamais en contradiction avec le bandeau)
            'breakglass' => Breakglass::summary(),
            'alerts' => Breakglass::recentAlerts(10),
        ]);
    }

    public function journal(): string
    {
        $staff = (array) StaffAuth::current();
        $total = (int) Db::val('SELECT seq FROM hq_audit_head WHERE id = 1');
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($pages, max(1, (int) Req::get('page', 1)));
        $offset = ($page - 1) * self::PAGE_SIZE;

        // LIMIT et OFFSET : entiers bornés par le code, jamais une valeur brute de la requête
        $rows = Db::all(
            'SELECT seq, created_at, actor, role, ip, ua, action, target_type, target_id, result, details
             FROM hq_audit_log ORDER BY seq DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset
        );
        foreach ($rows as &$r) {
            $ip = @inet_ntop((string) $r['ip']);
            $r['ip'] = $ip === false ? '?' : $ip;
        }
        unset($r);

        // Consulter le journal est lui-même journalisé
        Audit::record('audit.view', 'ok', [
            'staff_id' => StaffAuth::id(), 'actor' => $staff['username'] ?? null, 'role' => $staff['role_slug'] ?? null,
            'details' => ['page' => $page],
        ]);

        return View::render('journal', ['staff' => $staff, 'rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total]);
    }

    public function verify(): string
    {
        $staff = (array) StaffAuth::current();
        $errors = Audit::verify();
        $total = (int) Db::val('SELECT seq FROM hq_audit_head WHERE id = 1');

        Audit::record('audit.verify', $errors === [] ? 'ok' : 'error', [
            'staff_id' => StaffAuth::id(), 'actor' => $staff['username'] ?? null, 'role' => $staff['role_slug'] ?? null,
            'details' => ['anomalies' => count($errors)],
        ]);

        return View::render('verification', ['staff' => $staff, 'errors' => $errors, 'total' => $total]);
    }

    /** @return array<string,int> */
    private static function pairs(string $sql): array
    {
        $out = [];
        foreach (Db::all($sql) as $r) {
            $out[(string) $r['k']] = (int) $r['n'];
        }
        return $out;
    }
}
