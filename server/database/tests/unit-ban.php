<?php
declare(strict_types=1);

/**
 * Tests unitaires des regles du blocage automatique des IP (0.1b-10), sans base de donnees.
 * Usage (n'importe quelle machine avec PHP 8.4) : php unit-ban.php
 * Arret net (code 2) si la classe ne se charge pas : un test qui ne charge rien ne doit jamais « passer ».
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';

if (!class_exists(App\Security\BanRules::class)) {
    fwrite(STDERR, "ARRET : App\\Security\\BanRules ne se charge pas\n");
    exit(2);
}

use App\Security\BanRules as R;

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
$bin = fn(string $ip): string => (string) inet_pton($ip);

echo "=== Tests unitaires du blocage automatique des IP (PHP " . PHP_VERSION . ")\n";

// Constantes de la proposition du dossier de reprise (12.2) : 15 evenements, 10 minutes, une heure
$check('seuil : 15 evenements', 15, R::THRESHOLD);
$check('fenetre : 10 minutes', 600, R::WINDOW_SECONDS);
$check('duree du blocage : 1 heure', 3600, R::DURATION_SECONDS);

// Le seuil est atteint a 15, pas a 14
foreach ([0 => false, 1 => false, 14 => false, 15 => true, 16 => true, 1000 => true] as $n => $exp) {
    $check("$n evenement(s) : " . ($exp ? 'blocage' : 'pas de blocage'), $exp, R::shouldBan($n));
}

// Adresses jamais bloquees : locale, illisible
$check('127.0.0.1 : jamais bloquee', true, R::exempt($bin('127.0.0.1'), []));
$check('::1 : jamais bloquee', true, R::exempt($bin('::1'), []));
$check('::ffff:127.0.0.1 (IPv4 locale ecrite en IPv6) : jamais bloquee', true, R::exempt($bin('::ffff:127.0.0.1'), []));
$check('adresse illisible (4 octets a zero de ip_bin) : jamais bloquee', true, R::exempt("\0\0\0\0", []));
$check('adresse illisible (16 octets a zero) : jamais bloquee', true, R::exempt(str_repeat("\0", 16), []));
$check('chaine vide : jamais bloquee', true, R::exempt('', []));
$check('longueur impossible (5 octets) : jamais bloquee', true, R::exempt("\1\2\3\4\5", []));
// 127.0.0.2 N'EST PAS exemptee : les tests s'en servent comme « autre client »
$check('127.0.0.2 : bloquable (sert d\'autre client aux tests)', false, R::exempt($bin('127.0.0.2'), []));
$check('203.0.113.7 : bloquable', false, R::exempt($bin('203.0.113.7'), []));
$check('2001:db8::7 : bloquable', false, R::exempt($bin('2001:db8::7'), []));

// Liste BAN_ALLOW
$a = R::parseAllow('203.0.113.7, 198.51.100.9;2001:db8::1   192.0.2.55');
$check('BAN_ALLOW : 4 adresses lues (virgule, point-virgule, espaces)', 4, count($a));
$check('BAN_ALLOW : une adresse listee n\'est pas bloquee', true, R::exempt($bin('203.0.113.7'), $a));
$check('BAN_ALLOW : IPv6 listee non bloquee', true, R::exempt($bin('2001:db8::1'), $a));
$check('BAN_ALLOW : une autre adresse reste bloquable', false, R::exempt($bin('203.0.113.8'), $a));
$check('BAN_ALLOW : la forme IPv6 de la meme IPv4 est reconnue', true, R::exempt($bin('::ffff:203.0.113.7'), $a));
$check('BAN_ALLOW : vide -> liste vide', [], R::parseAllow(''));
$check('BAN_ALLOW : espaces seuls -> liste vide', [], R::parseAllow('  , ; '));
$check('BAN_ALLOW : entrees illisibles ignorees, pas d\'erreur', 1, count(R::parseAllow('pas-une-ip, 999.1.1.1, 203.0.113.7, 1.2.3, ::gg')));
$check('BAN_ALLOW : « 0.0.0.0 » ignoree (sinon elle exempterait les adresses illisibles... deja exemptees, mais jamais utile)', [], R::parseAllow('0.0.0.0'));
$check('BAN_ALLOW : une plage CIDR n\'est pas une adresse (ignoree)', [], R::parseAllow('203.0.113.0/24'));
$check('BAN_ALLOW : doublons fusionnes', 1, count(R::parseAllow('203.0.113.7,203.0.113.7,::ffff:203.0.113.7')));
$many = implode(',', array_map(fn($i) => '203.0.113.' . $i, range(1, 200)));
$check('BAN_ALLOW : au plus 50 entrees retenues', 50, count(R::parseAllow($many)));

// Forme canonique et validite
$check('canon : ::ffff:1.2.3.4 -> 4 octets', "\x01\x02\x03\x04", R::canon($bin('::ffff:1.2.3.4')));
$check('canon : IPv4 inchangee', $bin('1.2.3.4'), R::canon($bin('1.2.3.4')));
$check('canon : IPv6 inchangee', $bin('2001:db8::1'), R::canon($bin('2001:db8::1')));
$check('usable : IPv4 normale', true, R::usable($bin('203.0.113.7')));
$check('usable : tout a zero refusee', false, R::usable("\0\0\0\0"));
$check('usable : vide refusee', false, R::usable(''));

echo '=== Resultat : ' . $ok . ' OK, ' . $ko . " ECHEC\n";
exit($ko === 0 ? 0 : 1);
