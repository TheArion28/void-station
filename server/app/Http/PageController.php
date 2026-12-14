<?php
declare(strict_types=1);

namespace App\Http;

/**
 * Sert la page de l'application (build Vite déployé dans public/index.html).
 * Passer par PHP garantit que la page reçoit la CSP, HSTS et les autres en-têtes de Headers::send.
 */
final class PageController
{
    public function index(): void
    {
        $file = BASE_PATH . '/public/index.html';
        if (!is_file($file)) {
            abort(503, 'Application non déployée');
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
        readfile($file);
    }
}
