<?php
declare(strict_types=1);

/** Vérifie la chaîne du journal d'audit du HQ. Usage : runuser -u vs-hq -- php hq/cli_hq_audit_verify.php */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', dirname(__DIR__));
define('APP_PROFILE', 'hq');
define('LOG_CHANNEL', 'hq');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/hq/.env');

$errors = \Hq\Security\Audit::verify();
echo $errors === [] ? "CLEAN\n" : 'ISSUES ' . implode(',', array_slice($errors, 0, 20)) . "\n";
exit($errors === [] ? 0 : 1);
