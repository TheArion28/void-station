<?php
declare(strict_types=1);

use App\Core\Router;
use Hq\Controllers\AuthController;
use Hq\Controllers\DashboardController;
use Hq\Controllers\EconomyController;
use Hq\Controllers\FaultController;
use Hq\Controllers\GuildsController;
use Hq\Controllers\InvitationController;
use Hq\Controllers\ResetController;
use Hq\Controllers\SettingsController;
use Hq\Controllers\StaffController;

// Connexion et enrôlement du 2FA. Les POST exigent un jeton CSRF (vérifié par le Router avant les middlewares).
Router::get('/connexion', [AuthController::class, 'loginForm'], ['throttle:page,60,60', 'session']);
Router::post('/connexion', [AuthController::class, 'login'], ['throttle:login,10,300', 'session']);
Router::get('/mfa/enrolement', [AuthController::class, 'enrolForm'], ['throttle:page,60,60', 'session']);
Router::post('/mfa/enrolement', [AuthController::class, 'enrol'], ['throttle:enrol,10,300', 'session']);
Router::post('/deconnexion', [AuthController::class, 'logout'], ['staff']);

// Acceptation d'une invitation : page publique. Le code se saisit (jamais dans l'adresse).
Router::get('/invitation', [InvitationController::class, 'codeForm'], ['throttle:page,60,60', 'session']);
Router::post('/invitation', [InvitationController::class, 'code'], ['throttle:invite,15,900', 'session']);
Router::get('/invitation/mot-de-passe', [InvitationController::class, 'passwordForm'], ['throttle:page,60,60', 'session']);
Router::post('/invitation/mot-de-passe', [InvitationController::class, 'password'], ['throttle:invite,15,900', 'session']);

// Fin d'une réinitialisation (DEC-056) : page publique, le code se saisit. Ensuite : nouveau mot de passe, puis 2FA.
Router::get('/reinitialisation', [ResetController::class, 'codeForm'], ['throttle:page,60,60', 'session']);
Router::post('/reinitialisation', [ResetController::class, 'code'], ['throttle:reset,15,900', 'session']);
Router::get('/reinitialisation/mot-de-passe', [ResetController::class, 'passwordForm'], ['throttle:page,60,60', 'session']);
Router::post('/reinitialisation/mot-de-passe', [ResetController::class, 'password'], ['throttle:reset,15,900', 'session']);

// Pages protégées : session valide, compte actif, puis permission (refus par défaut).
Router::get('/', [DashboardController::class, 'home'], ['staff', 'perm:hq.dashboard.view']);
Router::get('/journal', [DashboardController::class, 'journal'], ['staff', 'perm:hq.audit.view']);
Router::get('/journal/verification', [DashboardController::class, 'verify'], ['staff', 'perm:hq.audit.verify']);

// Personnel (10B). Chaque POST sensible exige : CSRF, permission, puis ressaisie du mot de passe et du code (StepUp).
Router::get('/personnel', [StaffController::class, 'index'], ['staff', 'perm:hq.staff.view']);
Router::get('/personnel/inviter', [StaffController::class, 'inviteForm'], ['staff', 'perm:hq.staff.invite']);
Router::post('/personnel/inviter', [StaffController::class, 'invite'], ['staff', 'perm:hq.staff.invite']);
Router::post('/personnel/invitation/{id}/revoquer', [StaffController::class, 'inviteRevoke'], ['staff', 'perm:hq.staff.invite']);
Router::get('/personnel/{id}/desactiver', [StaffController::class, 'disableForm'], ['staff', 'perm:hq.staff.disable']);
Router::post('/personnel/{id}/desactiver', [StaffController::class, 'disable'], ['staff', 'perm:hq.staff.disable']);
Router::get('/personnel/{id}/grade', [StaffController::class, 'roleForm'], ['staff', 'perm:hq.staff.role.request']);
Router::post('/personnel/{id}/grade', [StaffController::class, 'roleRequest'], ['staff', 'perm:hq.staff.role.request']);
Router::post('/personnel/demande/{id}/retirer', [StaffController::class, 'roleCancel'], ['staff', 'perm:hq.staff.role.request']);
Router::get('/personnel/demande/{id}/decision', [StaffController::class, 'decisionForm'], ['staff', 'perm:hq.staff.role.approve']);
Router::post('/personnel/demande/{id}/decision', [StaffController::class, 'decide'], ['staff', 'perm:hq.staff.role.approve']);
// Réinitialisation d'un membre (DEC-056, classe C) : demande, puis approbation par un autre compte.
Router::get('/personnel/{id}/reinitialiser', [StaffController::class, 'resetForm'], ['staff', 'perm:hq.staff.reset.request']);
Router::post('/personnel/{id}/reinitialiser', [StaffController::class, 'resetRequest'], ['staff', 'perm:hq.staff.reset.request']);
Router::post('/personnel/reinitialisation/{id}/retirer', [StaffController::class, 'resetCancel'], ['staff', 'perm:hq.staff.reset.request']);
Router::get('/personnel/reinitialisation/{id}/decision', [StaffController::class, 'resetDecisionForm'], ['staff', 'perm:hq.staff.reset.approve']);
Router::post('/personnel/reinitialisation/{id}/decision', [StaffController::class, 'resetDecide'], ['staff', 'perm:hq.staff.reset.approve']);

// Économie (11A). Le HQ demande, un autre compte approuve, le JEU applique : le HQ ne touche jamais au registre.
Router::get('/economie', [EconomyController::class, 'index'], ['staff', 'perm:hq.economy.view']);
Router::get('/economie/joueur/{id}', [EconomyController::class, 'player'], ['staff', 'perm:hq.economy.view']);
Router::get('/economie/joueur/{id}/ajustement', [EconomyController::class, 'adjustForm'], ['staff', 'perm:hq.economy.adjust.request']);
Router::post('/economie/joueur/{id}/ajustement', [EconomyController::class, 'adjust'], ['staff', 'perm:hq.economy.adjust.request']);
Router::post('/economie/ajustement/{id}/retirer', [EconomyController::class, 'cancel'], ['staff', 'perm:hq.economy.adjust.request']);
Router::get('/economie/ajustement/{id}/decision', [EconomyController::class, 'decisionForm'], ['staff', 'perm:hq.economy.adjust.approve']);
Router::post('/economie/ajustement/{id}/decision', [EconomyController::class, 'decide'], ['staff', 'perm:hq.economy.adjust.approve']);

// Pannes de réacteur (0.1b). Le HQ demande, un autre compte approuve, le JEU active.
Router::get('/pannes', [FaultController::class, 'index'], ['staff', 'perm:hq.station.fault.view']);
Router::get('/pannes/joueur/{id}', [FaultController::class, 'form'], ['staff', 'perm:hq.station.fault.request']);
Router::post('/pannes/joueur/{id}', [FaultController::class, 'request'], ['staff', 'perm:hq.station.fault.request']);
Router::post('/pannes/{id}/retirer', [FaultController::class, 'cancel'], ['staff', 'perm:hq.station.fault.request']);
Router::get('/pannes/{id}/decision', [FaultController::class, 'decisionForm'], ['staff', 'perm:hq.station.fault.approve']);
Router::post('/pannes/{id}/decision', [FaultController::class, 'decide'], ['staff', 'perm:hq.station.fault.approve']);

// Guildes (0.2-4) : consultation (A) et moderation (B : ressaisie, motif). Le HQ ne touche ni aux membres, ni au stock, ni au registre.
Router::get('/guildes', [GuildsController::class, 'index'], ['staff', 'perm:hq.guild.view']);
Router::get('/guildes/{id}', [GuildsController::class, 'show'], ['staff', 'perm:hq.guild.view']);
Router::post('/guildes/{id}/renommer', [GuildsController::class, 'rename'], ['staff', 'perm:hq.guild.moderate']);
Router::post('/guildes/{id}/geler', [GuildsController::class, 'freeze'], ['staff', 'perm:hq.guild.moderate']);
Router::post('/guildes/{id}/degeler', [GuildsController::class, 'unfreeze'], ['staff', 'perm:hq.guild.moderate']);
// 0.2-5 : dissolution par la moderation (classe C) : demande depuis la fiche, decision par un autre compte
Router::post('/guildes/{id}/dissoudre', [GuildsController::class, 'dissolve'], ['staff', 'perm:hq.guild.dissolve.request']);
Router::get('/dissolutions/{id}/decision', [GuildsController::class, 'dissolveDecisionForm'], ['staff', 'perm:hq.guild.dissolve.approve']);
Router::post('/dissolutions/{id}/decision', [GuildsController::class, 'dissolveDecide'], ['staff', 'perm:hq.guild.dissolve.approve']);
Router::post('/dissolutions/{id}/retirer', [GuildsController::class, 'dissolveCancel'], ['staff', 'perm:hq.guild.dissolve.request']);

// Reglages du jeu (0.2-4), classe C : un compte demande, un AUTRE approuve ; l'ecriture verifie que la valeur n'a pas change.
Router::get('/reglages', [SettingsController::class, 'index'], ['staff', 'perm:hq.settings.view']);
Router::post('/reglages/demande/{id}/retirer', [SettingsController::class, 'cancel'], ['staff', 'perm:hq.settings.request']);
Router::get('/reglages/demande/{id}/decision', [SettingsController::class, 'decisionForm'], ['staff', 'perm:hq.settings.approve']);
Router::post('/reglages/demande/{id}/decision', [SettingsController::class, 'decide'], ['staff', 'perm:hq.settings.approve']);
Router::post('/reglages/{name}', [SettingsController::class, 'request'], ['staff', 'perm:hq.settings.request']);
