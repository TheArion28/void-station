<?php
declare(strict_types=1);

/**
 * Crée un compte joueur ACTIF, sans e-mail de vérification (compte créé par l'administrateur).
 * Le mot de passe est lu sur l'entrée standard : il n'apparaît ni dans la ligne de commande, ni dans l'historique.
 *
 *   read -rsp "Mot de passe : " P; echo
 *   printf '%s' "$P" | runuser -u vs-game -- php app/cli_create_player.php pseudo adresse@exemple.fr; unset P
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', dirname(__DIR__));
define('APP_PROFILE', 'game');
define('LOG_CHANNEL', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');

use App\Core\Db;
use App\Game\Ledger;
use App\Security\Auth;

$username = trim((string) ($argv[1] ?? ''));
$email = strtolower(trim((string) ($argv[2] ?? '')));
$password = rtrim((string) stream_get_contents(STDIN), "\r\n");

$errors = array_filter([
    'username' => Auth::usernameError($username),
    'email' => Auth::emailError($email),
    'password' => Auth::passwordError($password, $username, $email),
]);
if ($errors !== []) {
    fwrite(STDERR, 'REFUSE ' . implode(',', $errors) . "\n");
    exit(1);
}
if (Db::val('SELECT 1 FROM users WHERE username = ? OR email = ?', [$username, $email])) {
    fwrite(STDERR, "REFUSE deja_existant\n");
    exit(1);
}

Db::insert('users', [
    'username' => $username,
    'email' => $email,
    'password_hash' => Auth::hash($password),
    'status' => 'active',
    'email_verified_at' => gmdate('Y-m-d H:i:s'),
]);
$id = (int) Db::val('SELECT id FROM users WHERE username = ?', [$username]);
Ledger::openAccount($id);
echo "OK compte $username cree (id $id), metal initial : " . Ledger::balance($id) . "\n";
