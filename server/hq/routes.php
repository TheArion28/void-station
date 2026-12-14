<?php
declare(strict_types=1);

use App\Core\Router;
use Hq\Controllers\AuthController;
use Hq\Controllers\DashboardController;

// Connexion et enrôlement du 2FA. Les POST exigent un jeton CSRF (vérifié par le Router avant les middlewares).
Router::get('/connexion', [AuthController::class, 'loginForm'], ['throttle:page,60,60', 'session']);
Router::post('/connexion', [AuthController::class, 'login'], ['throttle:login,10,300', 'session']);
Router::get('/mfa/enrolement', [AuthController::class, 'enrolForm'], ['throttle:page,60,60', 'session']);
Router::post('/mfa/enrolement', [AuthController::class, 'enrol'], ['throttle:enrol,10,300', 'session']);
Router::post('/deconnexion', [AuthController::class, 'logout'], ['staff']);

// Pages protégées : session valide, compte actif, puis permission (refus par défaut).
Router::get('/', [DashboardController::class, 'home'], ['staff', 'perm:hq.dashboard.view']);
Router::get('/journal', [DashboardController::class, 'journal'], ['staff', 'perm:hq.audit.view']);
Router::get('/journal/verification', [DashboardController::class, 'verify'], ['staff', 'perm:hq.audit.verify']);
