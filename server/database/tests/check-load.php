<?php
declare(strict_types=1);

/**
 * Verifie que les classes de l'economie et de la station se chargent (un fichier PHP qui ne compile pas donne un 500
 * sur toutes ses pages). Usage : php check-load.php   Sortie : OK, ou la liste des classes qui ne se chargent pas (code 1).
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'hq');
require BASE_PATH . '/app/bootstrap.php';

$bad = [];
foreach ([
    \Hq\Controllers\EconomyController::class,
    \Hq\Controllers\DashboardController::class,
    \Hq\Controllers\StaffController::class,
    \Hq\Security\AdjustmentRequests::class,
    \Hq\Security\EconomyStats::class,
    \Hq\Labels::class,
    \App\Game\AdjustmentApplier::class,
    \App\Game\AdjustmentRules::class,
    \App\Game\Reconciliation::class,
    \App\Game\Station::class,
    \App\Game\Rules::class,
    \App\Game\Ledger::class,
] as $class) {
    try {
        if (!class_exists($class)) {
            $bad[] = $class;
        }
    } catch (\Throwable $ex) {
        $bad[] = $class . ' (' . $ex->getMessage() . ')';
    }
}
echo $bad === [] ? "OK\n" : 'NON CHARGEABLE : ' . implode(', ', $bad) . "\n";
exit($bad === [] ? 0 : 1);
