<?php
declare(strict_types=1);

/**
 * Tests unitaires des regles des guildes (lot 0.2-1), sans base de donnees. Usage : php unit-guild.php
 * Arret net (code 2) si la classe ne se charge pas.
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';

if (!class_exists(App\Game\GuildRules::class)) {
    fwrite(STDERR, "ARRET : App\\Game\\GuildRules ne se charge pas\n");
    exit(2);
}

use App\Game\GuildRules as R;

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

echo "=== Tests unitaires des guildes (PHP " . PHP_VERSION . ")\n";

// Noms acceptes
foreach (['Ordre du Vide', 'Les Éclaireurs', "L'Aube", 'Nexus-7', 'abc', 'Ωmega Corps', str_repeat('a', 24)] as $n) {
    $check("nom accepte : « $n »", true, R::validName($n));
}
// Noms refuses
foreach ([
    'ab' => 'trop court', str_repeat('a', 25) => 'trop long', ' Vide' => 'espace au debut', 'Vide ' => 'espace a la fin',
    'Ordre  Vide' => 'double espace', 'A--B' => 'double trait d\'union', "-Vide" => 'trait d\'union au debut',
    'Vide!' => 'ponctuation', '<script>' => 'balise', "Vide\nX" => 'retour a la ligne', 'Vi_de' => 'souligne',
    "a'-b" => 'separateurs colles', '12' => 'trop court (2)', 'Les Admins' => 'reserve (admin...)',
    'Moderation Spatiale' => 'reserve (moderat...)', 'Equipe Void' => 'reserve (phrase)', 'void station' => 'reserve (nom du jeu)',
    'NOVA' => 'reserve (mot entier)', 'Le HQ' => 'reserve (mot entier)', 'Staff' => 'reserve',
] as $n => $why) {
    $check("nom refuse ($why)", false, R::validName((string) $n));
}
$check('nom refuse : pas une chaine (entier)', false, R::validName(123));
$check('nom refuse : null', false, R::validName(null));
$check('nom refuse : UTF-8 invalide', false, R::validName("Ord\xC3\x28re"));
// Les mots reserves sont des mots entiers (pas de faux positifs)
$check('« Novateurs » accepte (nova n\'est reserve qu\'en mot entier)', true, R::validName('Novateurs'));
$check('« Hqueue » accepte (hq en mot entier seulement)', true, R::validName('Hqueue'));

// Forme normalisee (unicite)
$check('cle : minuscules et accents retires', 'ordre du vide', R::key('Ordre du Vide'));
$check('cle : « Les Éclaireurs » = « les eclaireurs »', R::key('les eclaireurs'), R::key('Les Éclaireurs'));
$check('cle : apostrophe et trait d\'union deviennent des espaces', 'l aube nexus 7', R::key("L'Aube Nexus-7"));
$check('cle : « Ordre-du-Vide » = « Ordre du Vide »', R::key('Ordre du Vide'), R::key('Ordre-du-Vide'));
$check('cle : œ -> oe', 'coeur', R::key('Cœur'));

// Modes
foreach (['open', 'invite', 'request'] as $m) {
    $check("mode accepte : $m", true, R::validMode($m));
}
foreach (['OPEN', 'closed', '', 'open '] as $m) {
    $check("mode refuse : « $m »", false, R::validMode($m));
}
$check('mode refuse : pas une chaine', false, R::validMode(1));
$check('entree directe : seulement en mode libre', [true, false, false], [R::canJoinDirectly('open'), R::canJoinDirectly('invite'), R::canJoinDirectly('request')]);
$check('demandes : seulement en mode sur demande', [false, false, true], [R::acceptsRequests('open'), R::acceptsRequests('invite'), R::acceptsRequests('request')]);

// Droits
foreach (['invite', 'answer', 'cancel', 'kick_member', 'kick_officer', 'set_role', 'transfer', 'set_mode'] as $a) {
    $check("fondateur peut : $a", true, R::can('founder', $a));
}
foreach (['invite', 'answer', 'cancel', 'kick_member'] as $a) {
    $check("officier peut : $a", true, R::can('officer', $a));
}
foreach (['kick_officer', 'set_role', 'transfer', 'set_mode'] as $a) {
    $check("officier ne peut pas : $a", false, R::can('officer', $a));
}
foreach (['invite', 'answer', 'cancel', 'kick_member', 'set_mode'] as $a) {
    $check("membre ne peut pas : $a", false, R::can('member', $a));
}
$check('role inconnu : aucun droit', false, R::can('admin', 'invite'));
$check('action inconnue : refusee', false, R::can('founder', 'dissolve_all'));
$check('exclusion : fondateur exclut un officier', true, R::canKick('founder', 'officer'));
$check('exclusion : fondateur exclut un membre', true, R::canKick('founder', 'member'));
$check('exclusion : officier exclut un membre', true, R::canKick('officer', 'member'));
$check('exclusion : officier n\'exclut pas un officier', false, R::canKick('officer', 'officer'));
$check('exclusion : personne n\'exclut le fondateur', [false, false], [R::canKick('founder', 'founder'), R::canKick('officer', 'founder')]);
$check('exclusion : un membre n\'exclut personne', false, R::canKick('member', 'member'));

// Reglages bornes (game_tunables) : ligne absente ou valeur hors bornes -> valeur par defaut
$check('cout : valeur de la base', 150, R::setting('guild_create_cost', 150));
$check('cout : 0 accepte (creation gratuite)', 0, R::setting('guild_create_cost', 0));
$check('cout : chaine numerique acceptee', 300, R::setting('guild_create_cost', '300'));
$check('cout : ligne absente -> 150', 150, R::setting('guild_create_cost', null));
$check('cout : negatif -> 150', 150, R::setting('guild_create_cost', -5));
$check('cout : trop grand -> 150', 150, R::setting('guild_create_cost', 100001));
$check('cout : texte -> 150', 150, R::setting('guild_create_cost', '15O'));
$check('taille : 20 par defaut', 20, R::setting('guild_max_members', null));
$check('taille : 1 refusee -> 20', 20, R::setting('guild_max_members', 1));
$check('taille : 50 acceptee', 50, R::setting('guild_max_members', 50));
$check('reglage inconnu -> 0', 0, R::setting('autre', 5));

// 0.2-2 : dons
foreach ([1, 50, 100000] as $v) {
    $check("don accepte : $v", true, R::validDonation($v));
}
foreach ([0, -5, 100001, '50', 50.0, null, true] as $v) {
    $check('don refuse : ' . var_export($v, true), false, R::validDonation($v));
}
$check('identifiant de don accepte (uuid)', true, R::validDonationId('3f2a9c1e-8b7d-4e6f-9a01-23456789abcd'));
foreach (['court', str_repeat('a', 41), 'abc def ghijklmnop', "aaaaaaaaaaaaaaaa'", 'aaaaaaaaaaaaaaa:b'] as $v) {
    $check('identifiant de don refuse : « ' . $v . ' »', false, R::validDonationId($v));
}
$check('identifiant de don refuse : pas un texte', false, R::validDonationId(1234567890123456));
$check('plafond journalier : 100 par defaut', 100, R::setting('guild_donation_daily_cap', null));
$check('plafond journalier : 0 refuse -> 100', 100, R::setting('guild_donation_daily_cap', 0));
$check('plafond journalier : 250 accepte', 250, R::setting('guild_donation_daily_cap', 250));
$check('stock de guilde : 5000 par defaut', 5000, R::setting('guild_metal_cap', null));
$check('stock de guilde : 99 refuse -> 5000', 5000, R::setting('guild_metal_cap', 99));

echo '=== Resultat : ' . $ok . ' OK, ' . $ko . " ECHEC\n";
exit($ko === 0 ? 0 : 1);
