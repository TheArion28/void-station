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
            'test' => [
                "VOID STATION - Test d'envoi",
                "Ceci est un message de test envoyé par le serveur VOID STATION. Si vous le lisez, l'envoi fonctionne." . $sign,
            ],
            default => throw new RuntimeException('template_inconnu'),
        };
    }
}
