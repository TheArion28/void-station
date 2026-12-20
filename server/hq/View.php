<?php
declare(strict_types=1);

namespace Hq;

/**
 * Rendu des pages du HQ (PHP natif, aucun JavaScript, aucun style en ligne : la CSP du HQ les interdit).
 * Tout contenu affiché passe par e() dans les gabarits. Le nom du gabarit vient du code, jamais de la requête.
 */
final class View
{
    private const TITLES = [
        'login' => 'Connexion',
        'enrol' => 'Activation du second facteur',
        'backup' => 'Codes de secours',
        'home' => 'Tableau de bord',
        'journal' => 'Journal d’audit',
        'verification' => 'Vérification du journal',
        'staff' => 'Personnel',
        'invite_form' => 'Inviter un membre',
        'invite_created' => 'Invitation créée',
        'disable_form' => 'Désactiver un compte',
        'role_form' => 'Changement de grade',
        'decision_form' => 'Décision sur un changement de grade',
        'invitation_code' => 'Invitation',
        'invitation_password' => 'Choisir votre mot de passe',
        'economy' => 'Économie',
        'player' => 'Joueur',
        'adjust_form' => 'Ajustement de métal',
        'adjust_decision' => 'Décision sur un ajustement',
        'faults' => 'Pannes de réacteur',
        'fault_form' => 'Panne de réacteur',
        'fault_decision' => 'Décision sur une panne',
        'reset_form' => 'Réinitialiser un membre',
        'reset_decision' => 'Décision sur une réinitialisation',
        'reset_created' => 'Réinitialisation approuvée',
        'reset_code' => 'Réinitialisation',
        'reset_password' => 'Nouveau mot de passe',
        'guilds' => 'Guildes',
        'guild' => 'Guilde',
        'settings' => 'Réglages du jeu',
        'setting_decision' => 'Décision sur un réglage',
        'guild_dissolve_decision' => 'Décision sur une dissolution',
    ];

    public static function render(string $template, array $vars = [], int $status = 200): string
    {
        http_response_code($status);
        $vars['title'] ??= (self::TITLES[$template] ?? 'Accueil') . ' · VOID STATION HQ';
        $vars['flash'] = Flash::pull();
        header('Content-Type: text/html; charset=utf-8');

        $render = static function (string $__file, array $__vars): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            require BASE_PATH . '/hq/Views/_header.php';
            require $__file;
            require BASE_PATH . '/hq/Views/_footer.php';
            return (string) ob_get_clean();
        };
        return $render(BASE_PATH . '/hq/Views/' . $template . '.php', $vars);
    }
}
