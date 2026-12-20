<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\AccountController;
use App\Http\AuthController;
use App\Http\EventController;
use App\Http\GuildController;
use App\Http\JournalController;
use App\Http\PageController;
use App\Http\StationController;
use App\Http\WalletController;

// Pages du front (étape 9) : une seule application, servie par PHP pour recevoir les en-têtes de sécurité.
// /verifier et /reinitialiser reçoivent le jeton dans le fragment (#), qui n'arrive jamais au serveur.
Router::get('/', [PageController::class, 'index']);
Router::get('/verifier', [PageController::class, 'index']);
Router::get('/reinitialiser', [PageController::class, 'index']);

// Comptes joueurs. Les POST exigent un jeton CSRF (vérifié par le Router avant les middlewares).
Router::get('/api/session', [AuthController::class, 'session'], ['throttle:session,60,60', 'session']);
Router::post('/api/register', [AuthController::class, 'register'], ['throttle:register,5,3600']);
Router::post('/api/verify-email', [AuthController::class, 'verifyEmail'], ['throttle:verify,10,900']);
Router::post('/api/resend-verification', [AccountController::class, 'resendVerification'], ['throttle:resend,20,3600']);
Router::post('/api/forgot', [AuthController::class, 'forgot'], ['throttle:forgot,5,3600']);
Router::post('/api/reset', [AuthController::class, 'reset'], ['throttle:reset,10,900']);
Router::post('/api/login', [AuthController::class, 'login'], ['throttle:login,10,300']);
Router::post('/api/logout', [AuthController::class, 'logout'], ['auth']);

// Registre du métal (étape 7). Le débit par IP passe avant la vérification de session.
Router::get('/api/wallet', [WalletController::class, 'show'], ['throttle:wallet,60,60', 'auth']);

// Station : relais et extracteur (étape 8). Le débit par IP passe avant la vérification de session.
Router::get('/api/station', [StationController::class, 'show'], ['throttle:station,60,60', 'auth']);
Router::post('/api/station/repair', [StationController::class, 'repair'], ['throttle:action,30,60', 'auth']);
Router::post('/api/station/extract', [StationController::class, 'extract'], ['throttle:action,30,60', 'auth']);
Router::post('/api/station/storage', [StationController::class, 'storage'], ['throttle:action,30,60', 'auth']);

// Journal du joueur (0.1b-8B) : notifications internes et rapport de retour. Identité = session ; le client n'envoie que
// des identifiants de notification, un réglage booléen, ou la borne que le serveur lui a donnée.
Router::get('/api/inbox', [JournalController::class, 'inbox'], ['throttle:inbox,60,60', 'auth']);
Router::post('/api/inbox/read', [JournalController::class, 'read'], ['throttle:action,30,60', 'auth']);
Router::post('/api/inbox/prefs', [JournalController::class, 'prefs'], ['throttle:action,30,60', 'auth']);
Router::get('/api/report', [JournalController::class, 'report'], ['throttle:report,30,60', 'auth']);
Router::post('/api/report/ack', [JournalController::class, 'ack'], ['throttle:action,30,60', 'auth']);

// Evenement d'instabilite (0.1b-8C). Identite = session ; le client n'envoie QUE la valeur essayee (entier de 1 a 7). Le serveur
// decide du cout, de la duree, de la cible cachee, du resultat et de l'effet. Le HQ n'a aucune route ici.
Router::get('/api/event', [EventController::class, 'show'], ['throttle:event,60,60', 'auth']);
Router::post('/api/event/calibrate', [EventController::class, 'calibrate'], ['throttle:action,30,60', 'auth']);

// Guildes (0.2-1). Identite = session ; le client envoie un nom et un mode, un pseudo ou des identifiants entiers. Le serveur
// decide du cout (registre signe), de la limite de membres et des droits de chaque role.
Router::get('/api/guild', [GuildController::class, 'show'], ['throttle:guild,60,60', 'auth']);
Router::get('/api/guilds', [GuildController::class, 'search'], ['throttle:guildsearch,30,60', 'auth']);
foreach (['create', 'join', 'request', 'invite', 'answer', 'cancel', 'leave', 'kick', 'role', 'transfer', 'mode', 'donate', 'emblem'] as $a) {
    Router::post('/api/guild/' . $a, [GuildController::class, $a], ['throttle:action,30,60', 'auth']);
}
// 0.2-3 : evenement de guilde (aucun corps : le serveur sait quelle guilde, quel evenement, quel objectif)
Router::post('/api/guild/event/analyze', [GuildController::class, 'analyze'], ['throttle:action,30,60', 'auth']);
Router::post('/api/guild/event/install', [GuildController::class, 'install'], ['throttle:action,30,60', 'auth']);
