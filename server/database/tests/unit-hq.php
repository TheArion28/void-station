<?php
declare(strict_types=1);

/**
 * Tests unitaires du HQ, sans base de donnees (cryptographie, TOTP, politique de mot de passe, empreinte d'appareil).
 * Usage (n'importe quelle machine avec PHP 8.4) : php unit-hq.php
 */
define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PROFILE', 'hq');
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Config;
use Hq\Security\Audit;
use Hq\Security\HqTotp;
use Hq\Security\Secretbox;
use Hq\Security\StaffAuth;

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
$throws = function (callable $fn): bool {
    try {
        $fn();
        return false;
    } catch (Throwable) {
        return true;
    }
};
$setKeys = function (array $pairs): void {
    $tmp = tempnam(sys_get_temp_dir(), 'hqenv');
    $lines = '';
    foreach ($pairs as $k => $v) {
        $lines .= $k . '=' . $v . "\n";
    }
    file_put_contents($tmp, $lines);
    Config::load($tmp);
    @unlink($tmp);
};

echo "=== Tests unitaires du HQ (PHP " . PHP_VERSION . ")\n";

// --- TOTP : vecteurs de la RFC 6238 (secret ASCII 12345678901234567890, SHA-1), 6 chiffres
$rfcSecret = HqTotp::b32encode('12345678901234567890');
foreach ([[59, '287082'], [1111111109, '081804'], [1111111111, '050471'], [1234567890, '005924'], [2000000000, '279037'], [20000000000, '353130']] as [$t, $expected]) {
    $check("TOTP RFC 6238 a t=$t", $expected, HqTotp::code($rfcSecret, intdiv($t, 30)));
}
$check('Base32 : aller-retour', 'Hello, HQ!', HqTotp::b32decode(HqTotp::b32encode('Hello, HQ!')));
$check('Base32 : espaces, tirets et minuscules ignores', '12345678901234567890', HqTotp::b32decode(strtolower(chunk_split($rfcSecret, 4, ' '))));
$check('Base32 : caractere invalide refuse', '', HqTotp::b32decode('ABC1DEF'));
$check('Secret invalide : exception', true, $throws(fn () => HqTotp::code('1111')));
$check('Secret genere : 32 caracteres base32', 1, preg_match('/^[A-Z2-7]{32}$/', HqTotp::generateSecret()));
$check('Code de secours (10 octets) : 16 caracteres', 1, preg_match('/^[A-Z2-7]{16}$/', HqTotp::b32encode(random_bytes(10))));

$secret = HqTotp::generateSecret();
$now = intdiv(time(), 30);
$check('verify : pas courant accepte', $now, HqTotp::verify($secret, HqTotp::code($secret, $now)));
$check('verify : pas precedent accepte (-1)', $now - 1, HqTotp::verify($secret, HqTotp::code($secret, $now - 1)));
$check('verify : pas suivant accepte (+1)', $now + 1, HqTotp::verify($secret, HqTotp::code($secret, $now + 1)));
$far = HqTotp::code($secret, $now + 5);
$near = [HqTotp::code($secret, $now - 1), HqTotp::code($secret, $now), HqTotp::code($secret, $now + 1)];
$check('verify : pas lointain (+5) refuse', in_array($far, $near, true) ? 'collision' : null, in_array($far, $near, true) ? 'collision' : HqTotp::verify($secret, $far));
foreach (['', '12345', '1234567', 'abcdef', '12 345', '１２３４５６'] as $bad) {
    $check('verify : format refuse ' . var_export($bad, true), null, HqTotp::verify($secret, $bad));
}
$check('otpauth : emetteur et parametres', true, str_contains(HqTotp::uri($secret, 'dorian', 'VOID STATION HQ'), 'issuer=VOID%20STATION%20HQ') && str_contains(HqTotp::uri($secret, 'dorian', 'X'), 'digits=6&period=30'));

// --- Codes de secours : empreinte salee par compte, independante des cles (une rotation ne les invalide pas)
$hA = HqTotp::backupHash(7, 'ABCDEFGHIJKLMNOP');
$check('Code de secours : empreinte de 64 hexadecimaux', 1, preg_match('/^[a-f0-9]{64}$/', $hA));
$check('Code de secours : empreinte stable', $hA, HqTotp::backupHash(7, 'ABCDEFGHIJKLMNOP'));
$check('Code de secours : differente selon le code', true, $hA !== HqTotp::backupHash(7, 'ABCDEFGHIJKLMNOQ'));
$check('Code de secours : differente selon le compte (sel)', true, $hA !== HqTotp::backupHash(8, 'ABCDEFGHIJKLMNOP'));

// --- Secretbox (libsodium)
if (extension_loaded('sodium')) {
    $keyA = str_repeat('a1', 32);
    $keyB = str_repeat('b2', 32);
    $setKeys(['HQ_ENC_KEY' => $keyA, 'HQ_ENC_KEY_OLD' => 'x']);
    $blob = Secretbox::encrypt($secret);
    $check('Secretbox : aller-retour', $secret, Secretbox::decrypt($blob));
    $check('Secretbox : le secret n\'apparait pas dans le texte chiffre', false, str_contains($blob, $secret) || str_contains((string) base64_decode(substr($blob, 3)), $secret));
    $check('Secretbox : deux chiffrements du meme texte sont differents (nonce)', true, Secretbox::encrypt($secret) !== $blob);
    $check('Secretbox : prefixe de version', true, str_starts_with($blob, 'v1:'));
    $check('Secretbox : texte altere refuse', true, $throws(fn () => Secretbox::decrypt(substr($blob, 0, -4) . 'AAAA')));
    $check('Secretbox : format invalide refuse', true, $throws(fn () => Secretbox::decrypt('v2:abc')) && $throws(fn () => Secretbox::decrypt('v1:!!')));
    $setKeys(['HQ_ENC_KEY' => $keyB, 'HQ_ENC_KEY_OLD' => $keyA]);
    $check('Rotation : ancien chiffrement lisible avec HQ_ENC_KEY_OLD', $secret, Secretbox::decrypt($blob));
    $setKeys(['HQ_ENC_KEY' => $keyB, 'HQ_ENC_KEY_OLD' => 'x']);
    $check('Rotation : sans l\'ancienne cle, l\'ancien chiffrement est illisible', true, $throws(fn () => Secretbox::decrypt($blob)));
    $setKeys(['HQ_ENC_KEY' => 'pas-hexa']);
    $check('Cle absente ou invalide : chiffrement refuse (echec ferme)', true, $throws(fn () => Secretbox::encrypt('x')));
} else {
    echo "SKIP   extension sodium absente : tests Secretbox ignores (a lancer sur le serveur)\n";
}

// --- Politique de mot de passe HQ (16 caracteres minimum)
$pw = fn (string $p, string $u = 'dorian', string $e = 'dorian@example.com') => StaffAuth::passwordError($p, $u, $e);
$check('Mot de passe : 15 caracteres refuse', 'password_short', $pw('Abcdefghijklmn1'));
$check('Mot de passe : 16 caracteres accepte', null, $pw('Abcdefghijklmn12'));
$check('Mot de passe : 129 caracteres refuse', 'password_long', $pw(str_repeat('aZ3', 43)));
$check('Mot de passe : caractere de controle refuse', 'password_chars', $pw("Abcdefghijklmn12\x07"));
$check('Mot de passe : contient le pseudo refuse', 'password_contains_identity', $pw('xxxDORIANxxxx-12345678'));
$check('Mot de passe : contient le debut de l\'e-mail refuse', 'password_contains_identity', $pw('prenom.nom-solide-2026', 'autre', 'prenom.nom@example.com'));
$check('Mot de passe : trop peu de caracteres distincts refuse', 'password_weak', $pw('abababababababab'));
$check('Mot de passe : phrase de passe longue acceptee', null, $pw('cheval agrafe pile batterie'));

// --- Empreinte d'appareil
$check('Prefixe reseau IPv4 : /24', 'cb0071', StaffAuth::ipPrefix('203.0.113.77'));
$check('Prefixe reseau IPv4 : deux adresses du meme /24 sont equivalentes', StaffAuth::ipPrefix('203.0.113.1'), StaffAuth::ipPrefix('203.0.113.250'));
$check('Prefixe reseau IPv4 : un autre /24 differe', true, StaffAuth::ipPrefix('203.0.113.1') !== StaffAuth::ipPrefix('203.0.114.1'));
$check('Prefixe reseau IPv6 : /48', '20010db80001', StaffAuth::ipPrefix('2001:db8:1:2::9'));
$check('Prefixe reseau : adresse invalide', '', StaffAuth::ipPrefix('pas-une-ip'));
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$_SERVER['HTTP_USER_AGENT'] = 'Navigateur/1';
$fpA = StaffAuth::fingerprint();
$_SERVER['REMOTE_ADDR'] = '203.0.113.200';
$check('Empreinte : meme /24 et meme navigateur : identique', $fpA, StaffAuth::fingerprint());
$_SERVER['HTTP_USER_AGENT'] = 'Navigateur/2';
$check('Empreinte : navigateur different : differente', true, $fpA !== StaffAuth::fingerprint());
$_SERVER['HTTP_USER_AGENT'] = 'Navigateur/1';
$_SERVER['REMOTE_ADDR'] = '198.51.100.5';
$check('Empreinte : autre reseau : differente', true, $fpA !== StaffAuth::fingerprint());

// --- Nettoyage du texte journalise (injection de journaux, UTF-8)
$check('Audit : retour a la ligne neutralise (injection de journal)', 'a b c', Audit::clean("a\r\nb\x00c", 40));
$check('Audit : tronque a la longueur demandee', 5, mb_strlen((string) Audit::clean('éééééééééé', 5)));
$check('Audit : UTF-8 invalide nettoye', true, mb_check_encoding((string) Audit::clean("ok\xFF\xFEok", 40), 'UTF-8'));
$check('Audit : valeur vide ou nulle : null', [null, null], [Audit::clean(null, 10), Audit::clean("  \n ", 10)]);
$check('Audit : le HTML n\'est pas modifie (il est echappe a l\'affichage)', '<script>x</script>', Audit::clean('<script>x</script>', 40));
$check('Audit : identifiant de requete stable pendant la requete', Audit::requestId(), Audit::requestId());
$check('Audit : identifiant de requete = 16 hexadecimaux', 1, preg_match('/^[a-f0-9]{16}$/', Audit::requestId()));

echo "=== Resultat : $ok OK, $ko ECHEC\n";
exit($ko === 0 ? 0 : 1);
