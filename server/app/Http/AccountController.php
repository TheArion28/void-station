<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Db;
use App\Core\Req;
use App\Security\Auth;
use App\Security\RateLimiter;
use App\Security\Tokens;
use App\Services\Queue;

/** Opérations de compte du joueur qui ne touchent pas à la connexion (étape 10A). */
final class AccountController
{
    /**
     * POST /api/resend-verification : renvoie le lien d'activation d'un compte EN ATTENTE (DEC-037).
     * Réponse toujours identique, que l'adresse existe, soit déjà active ou inconnue (pas d'énumération).
     * L'ancien lien est invalidé (un seul jeton valide par compte). Plafond : 3 envois par adresse et par heure.
     */
    public function resendVerification(): void
    {
        $neutral = ['ok' => true, 'message' => 'resend_requested'];
        $raw = Req::input('email', '');
        $email = strtolower(trim(is_string($raw) ? $raw : ''));

        if (Auth::emailError($email) !== null) {
            json_out($neutral);
        }
        if (!RateLimiter::hit('game:resend:' . substr(hash('sha256', $email), 0, 32), 3, 3600)) {
            json_out($neutral);
        }
        $user = Db::one("SELECT id, username, email FROM users WHERE email = ? AND status = 'pending'", [$email]);
        if ($user !== null) {
            $token = Tokens::issue((int) $user['id'], 'verify_email', 86400);
            Queue::push('mail', ['to' => $user['email'], 'template' => 'verify_email', 'vars' => ['username' => $user['username'], 'token' => $token]]);
        }
        json_out($neutral);
    }
}
