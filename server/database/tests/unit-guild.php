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

// 0.2-3 : objectif du reacteur, fige a l'ouverture (300 + 100 par actif en plus, plafond 20 ; analyses min(actifs, 3))
foreach ([
    [0, 1, 300, 1], [1, 1, 300, 1], [2, 2, 400, 2], [3, 3, 500, 3], [5, 5, 700, 3], [20, 20, 2200, 3], [21, 20, 2200, 3], [500, 20, 2200, 3],
] as [$act, $eff, $metal, $an]) {
    $check("reacteur : $act actif(s) -> $eff retenu(s), $metal metal, $an analyse(s)", ['effective' => $eff, 'metal' => $metal, 'analyses' => $an],
        R::reactorTargets($act, 300, 100));
}
$check('reacteur : pas nul -> meme objectif quel que soit le nombre', 300, R::reactorTargets(12, 300, 0)['metal']);
$check('reacteur : actifs negatifs (impossible) -> plancher 1', 1, R::reactorTargets(-3, 300, 100)['effective']);
$check('installer : fondateur et officier, pas le membre', [true, true, false], [R::can('founder', 'install'), R::can('officer', 'install'), R::can('member', 'install')]);
foreach (['guild_reactor_base' => 300, 'guild_reactor_step' => 100, 'guild_reactor_days' => 7, 'guild_reactor_min_age_days' => 7,
          'guild_reactor_retry_hours' => 24, 'guild_reactor_storage_bonus' => 2500] as $n => $d) {
    $check("reglage $n : $d par defaut", $d, R::setting($n, null));
}
$check('duree : 0 jour refuse -> 7', 7, R::setting('guild_reactor_days', 0));
$check('duree : 61 jours refuse -> 7', 7, R::setting('guild_reactor_days', 61));
$check('age minimal : 0 accepte (essai)', 0, R::setting('guild_reactor_min_age_days', 0));

// ---- 0.2-5 : succession, partage du stock a la dissolution, embleme
$check('reglage guild_succession_days : 14 par defaut', 14, R::setting('guild_succession_days', null));
$check('succession : 6 jours refuse (borne 7) -> 14', 14, R::setting('guild_succession_days', 6));
$check('succession : 90 jours accepte', 90, R::setting('guild_succession_days', 90));
$check('reglage guild_share_min_days : 7 par defaut', 7, R::setting('guild_share_min_days', null));
$check('anciennete : 0 accepte', 0, R::setting('guild_share_min_days', 0));
$check('anciennete : 91 refuse -> 7', 7, R::setting('guild_share_min_days', 91));
$check('partage : 1000 entre 3 -> 333 chacun, reste 1', ['share' => 333, 'remainder' => 1], R::shares(1000, 3));
$check('partage : 1000 entre 1 -> tout', ['share' => 1000, 'remainder' => 0], R::shares(1000, 1));
$check('partage : 2 entre 3 -> 0 chacun, reste 2 (arrondi vers le bas)', ['share' => 0, 'remainder' => 2], R::shares(2, 3));
$check('partage : aucun eligible -> tout est perdu', ['share' => 0, 'remainder' => 750], R::shares(750, 0));
$check('partage : stock vide', ['share' => 0, 'remainder' => 0], R::shares(0, 4));
$check('partage : stock negatif (impossible) -> 0', ['share' => 0, 'remainder' => 0], R::shares(-5, 2));
$check('place : part 333, solde 150, capacite 200 -> 50 verses, 283 perdus', ['credit' => 50, 'lost' => 283], R::fit(333, 150, 200));
$check('place : tout rentre', ['credit' => 40, 'lost' => 0], R::fit(40, 100, 200));
$check('place : stock plein -> rien', ['credit' => 0, 'lost' => 40], R::fit(40, 200, 200));
$check('place : au-dessus de la capacite (impossible) -> rien, jamais negatif', ['credit' => 0, 'lost' => 40], R::fit(40, 250, 200));
$check('place : part nulle', ['credit' => 0, 'lost' => 0], R::fit(0, 10, 200));
$check('embleme : (1, 1) et (12, 8) acceptes', [true, true], [R::validEmblem(1, 1), R::validEmblem(12, 8)]);
$check('embleme : hors catalogue refuse (0, 13, couleur 9)', [false, false, false], [R::validEmblem(0, 1), R::validEmblem(13, 1), R::validEmblem(1, 9)]);
$check('embleme : texte ou decimal refuse ("3", 3.0, null)', [false, false, false], [R::validEmblem('3', 1), R::validEmblem(3.0, 1), R::validEmblem(3, null)]);
$check('embleme : le fondateur seul le choisit', [true, false, false], [R::can('founder', 'set_emblem'), R::can('officer', 'set_emblem'), R::can('member', 'set_emblem')]);

// 0.2-5-bis : cles de dissolution valides pour les DEUX registres meme avec les plus petits numeros (« gdis:91 » refuse en
// production : moins de 8 caracteres). Meme expression que Ledger::apply et GuildLedger::applyLocked.
$kre = '/^[A-Za-z0-9:_.-]{8,64}$/';
$check('cle du stock : guilde 1 et guilde 91 acceptees par le registre', [1, 1], [preg_match($kre, R::dissolveKey(1)), preg_match($kre, R::dissolveKey(91))]);
$check('cle d\'une part : guilde 1, joueur 1 acceptee', 1, preg_match($kre, R::shareKey(1, 1)));
$check('cles du stock et d\'une part toujours differentes', true, R::dissolveKey(1) !== R::shareKey(1, 1));
$check('cle du stock : forme attendue par cli_journal verify', 'gdis:91:guild', R::dissolveKey(91));
$check('cle d\'une part : forme attendue par cli_journal verify', 'gdis:91:5', R::shareKey(91, 5));

echo '=== Resultat : ' . $ok . ' OK, ' . $ko . " ECHEC\n";
exit($ko === 0 ? 0 : 1);
