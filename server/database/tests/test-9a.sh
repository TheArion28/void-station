#!/bin/bash
# Etape 9A - application front servie par le vhost du jeu. A lancer en root sur web-vm-01,
# APRES le deploiement de dist/ dans public/ et de server/app :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-9a.sh)
# Lecture seule : aucune ecriture en base, aucun e-mail, aucun compte.
set -u
V=/var/www/voidstation.shendow.fr
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
trap 'rm -rf "$T"' EXIT
OK=0; KO=0
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
yn() { if "$@"; then echo oui; else echo non; fi; }
CODE=""
get() { # ip chemin [en-tetes supplementaires...]
  local ip=$1 path=$2; shift 2
  CODE=$(curl -s -m 15 -D "$T/h" -o "$T/b" -w '%{http_code}' --resolve voidstation.shendow.fr:80:$ip \
    -H 'X-Forwarded-Proto: https' "$@" "http://voidstation.shendow.fr$path")
}
hdr() { grep -i "^$1:" "$T/h" | head -n1 | tr -d '\r' | sed -E 's/^[^:]+: *//'; }
has() { grep -q -- "$1" "$T/b"; }

echo "=== Etape 9A : application front ($(hostname))"
check "application deployee : public/index.html present" oui "$(yn test -f $V/public/index.html)"
check "assets deployes : au moins 2 fichiers JS" oui "$(yn test "$(ls $V/public/assets/*.js 2>/dev/null | wc -l)" -ge 2)"

get 127.0.0.1 /
check "page d'accueil : 200" 200 "$CODE"
check "page d'accueil : type HTML" oui "$(yn grep -qi '^text/html' <<<"$(hdr content-type)")"
check "page d'accueil : conteneur de l'application present" oui "$(yn has '<div id="root">')"
check "page d'accueil : pas de cache sur la page" no-cache "$(hdr cache-control)"
check "page d'accueil : CSP script-src 'self'" oui "$(yn grep -q "script-src 'self'" <<<"$(hdr content-security-policy)")"
check "page d'accueil : CSP sans unsafe-inline ni unsafe-eval" 0 "$(hdr content-security-policy | grep -c -E "unsafe-(inline|eval)")"
check "page d'accueil : HSTS present" oui "$(yn test -n "$(hdr strict-transport-security)")"
check "page d'accueil : aucun cookie, donc aucune session creee" 0 "$(grep -ci '^set-cookie' $T/h)"
check "page : aucun style en ligne" 0 "$(grep -c -E '<style|[[:space:]]style=' $T/b)"
check "page : aucun script en ligne" 0 "$(grep -c '<script>' $T/b)"
check "page : aucune reference externe (http://, https://)" 0 "$(grep -c -E '(src|href)="https?://' $T/b)"

get 127.0.0.1 /verifier
check "/verifier : 200 et meme page" "200/oui" "$CODE/$(yn has '<div id="root">')"
get 127.0.0.1 /reinitialiser
check "/reinitialiser : 200 et meme page" "200/oui" "$CODE/$(yn has '<div id="root">')"
get 127.0.0.1 /page-inconnue
check "page inconnue : 404 (pas de page blanche)" 404 "$CODE"

get 127.0.0.1 /
ASSETS=$(grep -o -E '/assets/[A-Za-z0-9._-]+\.(js|css)' $T/b | sort -u)
check "la page reference des fichiers JS et CSS" oui "$(yn test "$(echo "$ASSETS" | grep -c .)" -ge 2)"
BAD=0; IMM=0
for a in $ASSETS; do
  get 127.0.0.1 "$a"
  [ "$CODE" = 200 ] || BAD=$((BAD+1))
  hdr cache-control | grep -q immutable && IMM=$((IMM+1))
done
check "fichiers de la page : tous servis (200)" 0 "$BAD"
check "fichiers de la page : cache long (immutable)" "$(echo "$ASSETS" | grep -c .)" "$IMM"
check "bundle : aucune trace de Leva ni de stitches (CSP)" 0 "$(grep -l -E 'stitches|leva__|_leva' $V/public/assets/*.js 2>/dev/null | wc -l)"

get 127.0.0.1 /api/station -H 'Accept: application/json'
check "API : station sans connexion refusee" 401 "$CODE"
check "API : aucune session creee pour un visiteur anonyme" 0 "$(grep -ci '^set-cookie' $T/h)"
get 127.0.0.1 /api/session -H 'Accept: application/json'
check "API : session toujours disponible" 200 "$CODE"
get 127.0.0.1 /api/inconnu -H 'Accept: application/json'
check "API : route inconnue en 404 (pas la page)" 404 "$CODE"

cat > $T/mail.php <<'PHP'
<?php
define('BASE_PATH', '/var/www/voidstation.shendow.fr');
define('APP_PROFILE', 'game');
require BASE_PATH . '/app/bootstrap.php';
\App\Core\Config::load(BASE_PATH . '/config/game/.env');
$tok = str_repeat('ab', 32);
foreach (['verify_email', 'reset_password'] as $tpl) {
    [, $body] = \App\Services\MailTemplates::render($tpl, ['username' => 'zz_test', 'token' => $tok]);
    echo $tpl, ' ', (str_contains($body, '#' . $tok) ? 'fragment' : 'sans-fragment'), ' ', (str_contains($body, '?token=') ? 'query' : 'sans-query'), "\n";
}
PHP
MAIL=$(php $T/mail.php)
check "e-mail d'activation : jeton dans le fragment (#), pas dans la requete" "verify_email fragment sans-query" "$(grep verify_email <<<"$MAIL")"
check "e-mail de reinitialisation : jeton dans le fragment (#), pas dans la requete" "reset_password fragment sans-query" "$(grep reset_password <<<"$MAIL")"

H1=$(sha256sum $V/public/index.html | cut -d' ' -f1)
H2=$(ssh -o BatchMode=yes root@192.0.2.10 "sha256sum $V/public/index.html" 2>/dev/null | cut -d' ' -f1)
check "VM2 : meme page (lsyncd a synchronise public/)" "$H1" "$H2"
get 192.0.2.10 /
check "VM2 : la page repond (200)" 200 "$CODE"
get 192.0.2.10 /api/station -H 'Accept: application/json'
check "VM2 : l'API repond (401 sans connexion)" 401 "$CODE"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
