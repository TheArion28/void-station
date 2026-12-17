<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Gabarits d'e-mails (texte brut). Retourne [sujet, corps].
 * Le jeton est placé dans le fragment (#) de l'adresse : il n'est ni envoyé au serveur ni écrit dans ses journaux.
 */
final class MailTemplates
{
    public static function render(string $template, array $vars): array
    {
        $base = rtrim((string) cfg('APP_URL', ''), '/');
        $user = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($vars['username'] ?? '')) ?: 'Commandant';
        $token = preg_replace('/[^a-f0-9]/', '', (string) ($vars['token'] ?? ''));
        $sign = "\n-- \nVOID STATION";

        return match ($template) {
            'verify_email' => [
                'VOID STATION - Activez votre compte',
                "Bonjour $user,\n\nPour activer votre compte VOID STATION, ouvrez ce lien dans les 24 heures :\n"
                . "$base/verifier#$token\n\nSi vous n'êtes pas à l'origine de cette inscription, ignorez ce message : "
                . "aucun compte ne sera activé." . $sign,
            ],
            'reset_password' => [
                'VOID STATION - Réinitialisation du mot de passe',
                "Bonjour $user,\n\nUne réinitialisation de votre mot de passe a été demandée. Ouvrez ce lien dans l'heure qui suit :\n"
                . "$base/reinitialiser#$token\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message : "
                . "votre mot de passe actuel reste valable." . $sign,
            ],
            'password_changed' => [
                'VOID STATION - Votre mot de passe a été modifié',
                "Bonjour $user,\n\nLe mot de passe de votre compte vient d'être modifié et toutes vos sessions ont été fermées.\n\n"
                . "Si vous n'êtes pas à l'origine de ce changement, demandez immédiatement une réinitialisation du mot de passe." . $sign,
            ],
            'hq_alert' => self::hqAlert($vars, $sign),
            'test' => [
                "VOID STATION - Test d'envoi",
                "Ceci est un message de test envoyé par le serveur VOID STATION. Si vous le lisez, l'envoi fonctionne." . $sign,
            ],
            default => throw new RuntimeException('template_inconnu'),
        };
    }

    /**
     * Alerte du HQ (compte de secours). Niveau et type limités à des listes fermées ; message nettoyé (aucun caractère
     * de contrôle, donc aucun saut de ligne : pas d'injection d'en-tête), 500 caractères au plus ; date au format strict.
     */
    private static function hqAlert(array $vars, string $sign): array
    {
        $levels = ['critical' => 'CRITIQUE', 'warning' => 'ATTENTION', 'info' => 'INFORMATION'];
        $kinds = [
            'bg_create' => 'Compte de secours cree', 'bg_rotate' => 'Compte de secours re-scelle',
            'bg_open' => 'Compte de secours OUVERT', 'bg_login' => 'Connexion au compte de secours',
            'bg_close' => 'Compte de secours referme', 'bg_seal_invalid' => 'Scelle du compte de secours ALTERE',
        ];
        $level = $levels[(string) ($vars['level'] ?? '')] ?? 'INFORMATION';
        $title = $kinds[(string) ($vars['kind'] ?? '')] ?? 'Alerte du HQ';
        $message = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub((string) ($vars['message'] ?? ''), 'UTF-8'))), 0, 500);
        $at = (string) ($vars['at'] ?? '');
        $at = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) === 1 ? $at . ' UTC' : 'date inconnue';
        return [
            "VOID STATION HQ - [$level] $title",
            "Alerte du HQ de VOID STATION.\n\nNiveau : $level\nEvenement : $title\nDate : $at\n\n"
            . ($message === '' ? '(sans message)' : $message)
            . "\n\nDetail et historique : tableau de bord du HQ. Si cette action n'etait pas prevue, traitez-la comme un incident"
            . " (voir docs/COMPTE-DE-SECOURS.md)." . $sign,
        ];
    }
}
