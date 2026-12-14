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
    ];

    public static function render(string $template, array $vars = [], int $status = 200): string
    {
        http_response_code($status);
        $vars['title'] ??= (self::TITLES[$template] ?? 'Accueil') . ' · VOID STATION HQ';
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
