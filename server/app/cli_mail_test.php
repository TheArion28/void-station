<?php
declare(strict_types=1);

/** Met un e-mail de test en file. Usage : runuser -u vs-game -- php app/cli_mail_test.php adresse@exemple.fr */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', dirname(__DIR__));
define('APP_PROFILE', 'game');
define('LOG_CHANNEL', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');

$to = (string) ($argv[1] ?? '');
if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Adresse invalide\n");
    exit(1);
}
\App\Services\Queue::push('mail', ['to' => $to, 'template' => 'test', 'vars' => []]);
echo "E-mail de test mis en file pour $to\n";
