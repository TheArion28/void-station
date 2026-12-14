<?php
declare(strict_types=1);

use App\Core\Router;
use App\Http\AuthController;

// Comptes joueurs (étape 6A). Les POST exigent un jeton CSRF (vérifié par le Router).
Router::get('/api/session', [AuthController::class, 'session'], ['throttle:session,60,60', 'session']);
Router::post('/api/register', [AuthController::class, 'register'], ['throttle:register,5,3600']);
Router::post('/api/login', [AuthController::class, 'login'], ['throttle:login,10,300']);
Router::post('/api/logout', [AuthController::class, 'logout'], ['auth']);
