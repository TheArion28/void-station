<?php
declare(strict_types=1);

/**
 * Tests unitaires de l'economie, sans base de donnees (regles de montant, analyse de la saisie, libelles).
 * Usage (n'importe quelle machine avec PHP 8.4) : php unit-economy.php
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'hq');
require BASE_PATH . '/app/bootstrap.php';

use App\Game\AdjustmentRules;
use Hq\Labels;
use Hq\Security\AdjustmentRequests;

$ok = 0;
$ko = 0;
$check = function (string $label, mixed $expected, mixed $got) use (&$ok, &$ko): void {
    if ($expected === $got) {
        $ok++;
        echo "OK     $label\n";
    } else {
        $ko++;
        echo "ECHEC  $label (attendu : " . var_export($expected, true) . ' ; obtenu : ' . var_export($got, true) . ")\n";
    }
};

echo "=== Tests unitaires de l'economie (PHP " . PHP_VERSION . ")\n";

$check('Limites : 100 par ajustement, 500 par jour', [100, 500], [AdjustmentRules::MAX, AdjustmentRules::DAILY_MAX]);
$check('Le plafond quotidien permet au moins 5 ajustements maximaux', true, AdjustmentRules::DAILY_MAX >= 5 * AdjustmentRules::MAX);
foreach ([0, 101, -101, 1000, -1000, PHP_INT_MAX] as $bad) {
    $check("Montant refuse : $bad", 'delta_invalid', AdjustmentRules::amountError($bad));
}
foreach ([1, -1, 100, -100, 50, -37] as $good) {
    $check("Montant accepte : $good", null, AdjustmentRules::amountError($good));
}

foreach (['30' => 30, '+30' => 30, '-30' => -30, ' 42 ' => 42, '100' => 100, '-100' => -100, '007' => 7, '+1' => 1] as $in => $out) {
    $check('Saisie acceptee ' . var_export($in, true), $out, AdjustmentRequests::parseDelta((string) $in));
}
foreach (['', ' ', '0', '+0', '-0', '101', '-101', '9999', '99999', 'abc', '1.5', '1,5', '1e2', '+-5', '--5', '5-', '1 0', "1\n0", '１２', '0x10', '++5', '٣٠'] as $bad) {
    $check('Saisie refusee ' . var_export($bad, true), null, AdjustmentRequests::parseDelta($bad));
}

$check('Libelle d\'erreur du montant : cite la limite', true, str_contains(Labels::error('delta_invalid'), (string) AdjustmentRules::MAX));
$check('Libelle inconnu : message generique, jamais le code technique', 'Action refusée.', Labels::error('code_qui_nexiste_pas'));
$check('Libelle du resultat applique par le jeu', 'Solde insuffisant', Labels::applyResult('insufficient_funds'));
$check('Resultat inconnu : message generique', 'Refusé par le jeu', Labels::applyResult('inconnu'));
$check('Pas de resultat : vide', '', Labels::applyResult(null));
$check('Motif du registre en francais', 'Ajustement du personnel', Labels::ledgerReason('adjustment'));
$check('Statut d\'ajustement en francais', ['Appliqué', 'Échec', 'Expiré'], [Labels::status('applied'), Labels::status('failed'), Labels::status('expired')]);
$check('Chaque motif de refus du jeu a un libelle', true, (function (): bool {
    foreach (['insufficient_funds', 'over_capacity', 'no_wallet', 'same_person', 'amount', 'stale', 'player_inactive', 'daily_cap', 'idempotency_conflict'] as $code) {
        if (Labels::applyResult($code) === 'Refusé par le jeu') {
            return false;
        }
    }
    return true;
})());

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
