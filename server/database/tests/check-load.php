<?php
declare(strict_types=1);

/**
 * Verifie que les classes de l'economie, de la station et des pannes se chargent (un fichier PHP qui ne compile pas donne un 500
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
    \Hq\Controllers\FaultController::class,
    // 0.2-4 : HQ des guildes et des reglages
    \Hq\Controllers\GuildsController::class,
    \Hq\Controllers\SettingsController::class,
    \Hq\Security\GuildModeration::class,
    \Hq\Security\TunableRequests::class,
    \Hq\Security\GuildDissolutions::class,
    \Hq\Security\AdjustmentRequests::class,
    \Hq\Security\EconomyStats::class,
    \Hq\Security\FaultRequests::class,
    \Hq\Labels::class,
    \Hq\View::class,
    \App\Game\AdjustmentApplier::class,
    \App\Game\AdjustmentRules::class,
    \App\Game\Reconciliation::class,
    \App\Game\Station::class,
    \App\Game\Rules::class,
    // 0.2-7 : niveaux du stock
    \App\Game\StorageRules::class,
    \App\Game\Ledger::class,
    \App\Game\EnergyModel::class,
    \App\Game\FaultRules::class,
    \App\Game\PausePurge::class,
    \App\Game\FaultActivator::class,
    // 0.1b-8A : compte de secours et alertes
    \Hq\Security\Breakglass::class,
    \Hq\Security\StaffAuth::class,
    \Hq\Security\StaffRepo::class,
    \Hq\Security\StaffAdmin::class,
    \Hq\Security\RoleChanges::class,
    \Hq\Security\Resets::class,
    \Hq\Security\Invitations::class,
    \Hq\Controllers\AuthController::class,
    \App\Services\AlertMailer::class,
    \App\Services\MailTemplates::class,
    // 0.1b-8B : journal du joueur, inbox et rapport de retour
    \App\Game\Journal::class,
    \App\Game\Inbox::class,
    \App\Game\ReturnReport::class,
    \App\Http\JournalController::class,
    // 0.1b-8C : evenement d'instabilite
    \App\Game\InstabilityRules::class,
    \App\Game\Instability::class,
    \App\Http\EventController::class,
    // 0.1b-10 : securite avant alpha invitee
    \App\Security\BanRules::class,
    \App\Security\IpBan::class,
    \App\Game\AccountPurge::class,
    // 0.2-1 : guildes
    \App\Game\GuildRules::class,
    \App\Game\Guild::class,
    \App\Http\GuildController::class,
    // 0.2-2 : CITADEL et dons
    \App\Game\GuildLedger::class,
    \App\Game\GuildBank::class,
    // 0.2-3 : evenement de guilde
    \App\Game\GuildEvents::class,
    \App\Game\GuildLife::class,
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
