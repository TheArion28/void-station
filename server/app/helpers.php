<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\Req;

function cfg(string $key, mixed $default = null): mixed { return Config::get($key, $default); }

/** Échappement HTML strict (contexte texte et attribut). */
function e(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** URL publique du profil courant : jeu (APP_URL) ou HQ (HQ_URL). */
function app_url(): string
{
    $hq = defined('APP_PROFILE') && APP_PROFILE === 'hq';
    return (string) cfg($hq ? 'HQ_URL' : 'APP_URL', '');
}

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

/** Réponse d'erreur générique : aucun détail interne exposé (H7). */
function abort(int $status, string $message = ''): never
{
    $message = $message !== '' ? $message : match ($status) {
        400 => 'Requête invalide', 401 => 'Authentification requise', 403 => 'Accès refusé',
        404 => 'Page introuvable', 405 => 'Méthode non autorisée', 419 => 'Session expirée',
        429 => 'Trop de requêtes', default => 'Erreur serveur',
    };
    if (Req::wantsJson()) {
        json_out(['error' => $message], $status);
    }
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

/** Redirection interne uniquement : pas de redirection ouverte. */
function redirect(string $path, int $status = 302): never
{
    if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
        $path = '/';
    }
    header('Location: ' . $path, true, $status);
    exit;
}

/** IP du client en binaire. REMOTE_ADDR est déjà corrigée par mod_remoteip. */
function ip_bin(): string
{
    $packed = @inet_pton((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return $packed === false ? "\0\0\0\0" : $packed;
}
