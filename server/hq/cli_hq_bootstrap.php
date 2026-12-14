<?php
declare(strict_types=1);

/**
 * Crée le PREMIER compte du HQ (fondateur). Refuse s'il existe déjà un fondateur.
 * Le compte est « en attente de 2FA » : au premier accès, le mot de passe seul mène à l'enrôlement du second facteur.
 * Le mot de passe est lu sur l'entrée standard : il n'apparaît ni dans la ligne de commande ni dans l'historique.
 *
 *   read -rsp "Mot de passe (16 caractères minimum) : " P; echo
 *   printf '%s' "$P" | runuser -u vs-hq -- php hq/cli_hq_bootstrap.php pseudo adresse@exemple.fr; unset P
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', dirname(__DIR__));
define('APP_PROFILE', 'hq');
define('LOG_CHANNEL', 'hq');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/hq/.env');

use App\Core\Db;
use Hq\Security\Audit;
use Hq\Security\StaffAuth;

$username = trim((string) ($argv[1] ?? ''));
$email = strtolower(trim((string) ($argv[2] ?? '')));
$password = rtrim((string) stream_get_contents(STDIN), "\r\n");

$errors = array_filter([
    'username' => preg_match('/^[A-Za-z0-9_-]{3,40}$/', $username) === 1 ? null : 'username_invalid',
    'email' => ($email !== '' && strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) ? null : 'email_invalid',
    'password' => StaffAuth::passwordError($password, $username, $email),
]);
if ($errors !== []) {
    fwrite(STDERR, 'REFUSE ' . implode(',', $errors) . "\n");
    exit(1);
}
if (Db::val("SELECT 1 FROM hq_staff s JOIN hq_roles r ON r.id = s.role_id WHERE r.slug = 'founder'")) {
    fwrite(STDERR, "REFUSE fondateur_existant (la récupération d'un accès perdu se fait par SSH, voir docs/HQ-RECUPERATION.md)\n");
    exit(1);
}
if (Db::val('SELECT 1 FROM hq_staff WHERE username = ? OR email = ?', [$username, $email])) {
    fwrite(STDERR, "REFUSE deja_existant\n");
    exit(1);
}

Db::tx(function () use ($username, $email, $password): void {
    Db::exec(
        "INSERT INTO hq_staff (username, email, password_hash, role_id, status)
         SELECT ?, ?, ?, id, 'pending_mfa' FROM hq_roles WHERE slug = 'founder'",
        [$username, $email, StaffAuth::hashPassword($password)]
    );
    $id = (int) Db::val('SELECT id FROM hq_staff WHERE username = ?', [$username]);
    Audit::record('staff.bootstrap', 'ok', [
        'actor' => 'console', 'role' => 'founder', 'target_type' => 'staff', 'target_id' => (string) $id,
        'details' => ['username' => $username],
    ]);
});
echo "OK fondateur $username cree. Connectez-vous sur le HQ : le second facteur sera active a la premiere connexion.\n";
