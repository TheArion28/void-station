<?php
declare(strict_types=1);
/**
 * Lot 0.1b-8A : gabarit d'e-mail des alertes du HQ et liste des destinataires (sans base de donnees).
 * Usage : php unit-alerts.php    Sortie : une ligne par controle, puis "=== Resultat : N OK, M ECHEC" (code 1 si echec).
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';
foreach ([App\Services\MailTemplates::class, App\Services\AlertMailer::class, Hq\Security\Breakglass::class] as $c) {
    try {
        $loaded = class_exists($c);
    } catch (Throwable $ex) {
        $loaded = false;
    }
    if (!$loaded) {
        fwrite(STDERR, "ARRET : $c ne se charge pas (fichier qui ne compile pas ?)\n");
        exit(2);
    }
}
use App\Services\AlertMailer;
use App\Services\MailTemplates;
use Hq\Security\Breakglass;

$ok = 0;
$ko = 0;
$check = function (string $label, mixed $expected, mixed $got) use (&$ok, &$ko): void {
    $pass = $expected === $got;
    $pass ? $ok++ : $ko++;
    printf("%-6s %s%s\n", $pass ? 'OK' : 'ECHEC', $label, $pass ? '' : ' (attendu : ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' ; obtenu : ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ')');
};
$render = fn(array $vars): array => MailTemplates::render('hq_alert', $vars);

// --- Gabarit
[$subject, $body] = $render(['level' => 'critical', 'kind' => 'bg_open', 'message' => 'Compte de secours OUVERT pour 30 min. Motif : test', 'at' => '2026-12-17 12:00:00']);
$check('sujet : niveau et evenement en clair', 'VOID STATION HQ - [CRITIQUE] Compte de secours OUVERT', $subject);
$check('corps : message, niveau et date UTC', [true, true, true], [str_contains($body, 'Motif : test'), str_contains($body, 'Niveau : CRITIQUE'), str_contains($body, 'Date : 2026-12-17 12:00:00 UTC')]);
[$s2, $b2] = $render(['level' => "critical\r\nBcc: x@example.com", 'kind' => "bg_open\r\nBcc: y@example.com", 'message' => "ligne 1\r\nBcc: z@example.com\n\nligne 3", 'at' => "2026-12-17 12:00:00\r\nX: y"]);
$check('niveau hors liste : INFORMATION ; type hors liste : titre generique', 'VOID STATION HQ - [INFORMATION] Alerte du HQ', $s2);
$check('message : aucun retour chariot ni saut de ligne venu du message', [false, true], [str_contains($b2, "\r"), str_contains($b2, 'ligne 1 Bcc: z@example.com ligne 3')]);
$check('date mal formee : remplacee', true, str_contains($b2, 'Date : date inconnue'));
[, $b3] = $render(['level' => 'info', 'kind' => 'bg_rotate', 'message' => str_repeat('é', 700), 'at' => '']);
$check('message limite a 500 caracteres', 500, mb_substr_count($b3, 'é'));
[, $b4] = $render(['level' => 'warning', 'kind' => 'bg_login', 'message' => "\xC3\x28 invalide", 'at' => '']);
$check('message en UTF-8 invalide : nettoye, rendu sans erreur', true, mb_check_encoding($b4, 'UTF-8'));
foreach (Breakglass::KINDS as $kind => $level) {
    [$s] = $render(['level' => $level, 'kind' => $kind, 'message' => 'x', 'at' => '']);
    $check("type $kind ($level) : titre dedie, niveau reconnu", [false, false], [str_contains($s, 'Alerte du HQ'), str_contains($s, '[INFORMATION]') && $level !== 'info']);
}
$check('les niveaux du HQ sont ceux de la base (critical, warning, info)', ['critical', 'info', 'warning'], (function () {
    $l = array_values(array_unique(Breakglass::KINDS));
    sort($l);
    return $l;
})());

// --- Destinataires (ALERT_EMAIL)
$check('vide ou absent : aucun destinataire', [[], [], []], [AlertMailer::recipients(''), AlertMailer::recipients(null), AlertMailer::recipients('  ')]);
$check('liste : espaces retires, minuscules, doublons retires', ['a@example.com', 'b@example.com'], AlertMailer::recipients(' A@example.com, b@example.com ,a@example.com'));
$check('adresses invalides ignorees', ['ok@example.com'], AlertMailer::recipients('pas-une-adresse, ok@example.com, x@, "y"@'));
$check('injection d\'en-tete dans une adresse : ignoree', ['ok@example.com'], AlertMailer::recipients("ok@example.com, z@example.com\r\nBcc: w@example.com"));
$check('cinq destinataires au plus', 5, count(AlertMailer::recipients(implode(',', array_map(fn($i) => "a$i@example.com", range(1, 8))))));

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
