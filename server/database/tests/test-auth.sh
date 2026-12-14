#!/bin/bash
# Etape 6A - test des comptes joueurs. A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-auth.sh)
# L'inscription est fermee au depart, ouverte le temps du test, puis refermee a la fin (trap).
set -u
V=/var/www/voidstation.shendow.fr
ENV=$V/config/game/.env
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
HDR=$T/h; BODY=$T/b; BAK=$T/env.ferme
OK=0; KO=0
U=zz_test_a; E=zz-test-a@example.com; P='Un-Mot-De-Passe-Solide-42'

purge() {
  $M -e "DELETE FROM users WHERE username LIKE 'zz%test%'; DELETE FROM login_history WHERE identifier LIKE 'zz%test%'; DELETE FROM rate_limits WHERE bucket LIKE 'game:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}

# Etat de depart : inscription fermee (on retire une eventuelle ligne), sauvegarde de cet etat
grep -v '^REGISTRATION_OPEN=' "$ENV" > "$T/env.tmp"
cat "$T/env.tmp" > "$ENV"
cp -a "$ENV" "$BAK"
purge

cleanup() {
  cat "$BAK" > "$ENV"
  purge
  shred -u "$BAK" "$T/env.tmp" 2>/dev/null
  rm -rf "$T"
  echo "--- nettoyage fait ; lignes REGISTRATION_OPEN dans .env : $(grep -c '^REGISTRATION_OPEN=' "$ENV") (attendu : 0)"
}
trap cleanup EXIT

H=(--resolve voidstation.shendow.fr:80:127.0.0.1 -H 'X-Forwarded-Proto: https' -H 'Accept: application/json'
   -H 'X-Requested-With: XMLHttpRequest' -H 'Origin: https://voidstation.shendow.fr' -H 'Sec-Fetch-Site: same-origin')
COOKIE=""; CSRF=""; CODE=""

req() { # methode chemin [json]
  local a=("${H[@]}" -s -m 20 -D "$HDR" -o "$BODY" -w '%{http_code}' -X "$1")
  [ -n "$COOKIE" ] && a+=(-H "Cookie: $COOKIE")
  [ -n "$CSRF" ] && a+=(-H "X-CSRF-Token: $CSRF")
  [ -n "${3:-}" ] && a+=(-H 'Content-Type: application/json' --data "$3")
  CODE=$(curl "${a[@]}" "http://voidstation.shendow.fr$2")
  local c t
  c=$(grep -i '^set-cookie: __Host-vs_sess=' "$HDR" | head -n1 | sed -E 's/^[^:]+: ([^;]*).*/\1/' | tr -d '\r')
  [ -n "$c" ] && COOKIE="$c"
  t=$(sed -n 's/.*"csrf":"\([^"]*\)".*/\1/p' "$BODY")
  [ -n "$t" ] && CSRF="$t"
  return 0
}
has() { grep -q "$1" "$BODY"; }
yn() { if "$@"; then echo oui; else echo non; fi; }
check() { # libelle attendu obtenu
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}

echo "=== Etape 6A : comptes joueurs ($(hostname))"

req POST /api/login '{"identifier":"x","password":"y"}'
check "POST sans session : refuse par le CSRF" 419 "$CODE"

req GET /api/session
check "GET /api/session repond" 200 "$CODE"
check "session : anonyme" oui "$(yn has '"authenticated":false')"
check "session : jeton CSRF fourni" oui "$(yn test -n "$CSRF")"

req POST /api/register "{\"username\":\"$U\",\"email\":\"$E\",\"password\":\"$P\"}"
check "inscription fermee par defaut" 403 "$CODE"

echo 'REGISTRATION_OPEN=true' >> "$ENV"

req POST /api/register "{\"username\":\"$U\",\"email\":\"$E\",\"password\":\"court\"}"
check "inscription : mot de passe trop court refuse" 422 "$CODE"
check "inscription : code password_short" oui "$(yn has password_short)"

req POST /api/register "{\"username\":\"$U\",\"email\":\"$E\",\"password\":\"$P\"}"
check "inscription : compte cree" 200 "$CODE"
check "base : compte en attente + hash argon2id" $'pending\t$argon2id' "$($M -N -e "SELECT status, LEFT(password_hash,9) FROM users WHERE username='$U'")"

req POST /api/register "{\"username\":\"$U\",\"email\":\"zz-test-other@example.com\",\"password\":\"$P\"}"
check "inscription : pseudo deja pris" 422 "$CODE"
check "inscription : code username_taken" oui "$(yn has username_taken)"

req POST /api/register "{\"username\":\"zz_test_b\",\"email\":\"$E\",\"password\":\"$P\"}"
check "inscription : e-mail deja inscrit, reponse neutre" 200 "$CODE"
check "base : un seul compte pour cet e-mail" 1 "$($M -N -e "SELECT COUNT(*) FROM users WHERE email='$E'")"
check "base : zz_test_b n'a pas ete cree" 0 "$($M -N -e "SELECT COUNT(*) FROM users WHERE username='zz_test_b'")"

req POST /api/login "{\"identifier\":\"$U\",\"password\":\"$P\"}"
check "connexion refusee tant que le compte n'est pas active" 401 "$CODE"
B_PENDING=$(cat "$BODY")
req POST /api/login '{"identifier":"zz_test_inconnu","password":"x"}'
check "connexion : compte inexistant refuse" 401 "$CODE"
check "connexion : meme reponse que compte non active (pas d'enumeration)" "$B_PENDING" "$(cat "$BODY")"

$M -e "UPDATE users SET status='active', email_verified_at=UTC_TIMESTAMP() WHERE username='$U'"
BEFORE=$COOKIE; CSRF_BEFORE=$CSRF
req POST /api/login "{\"identifier\":\"$U\",\"password\":\"$P\"}"
check "connexion : compte actif accepte" 200 "$CODE"
check "connexion : nouvel identifiant de session (anti-fixation)" oui "$(yn test "$COOKIE" != "$BEFORE")"
AUTH=$COOKIE

req GET /api/session
check "session : joueur connecte" oui "$(yn has "\"username\":\"$U\"")"
check "session : jeton CSRF renouvele apres connexion" oui "$(yn test "$CSRF" != "$CSRF_BEFORE")"
AUTH_CSRF=$CSRF

COOKIE=$BEFORE
req GET /api/session
check "session : l'ancien identifiant ne donne aucun acces" oui "$(yn has '"authenticated":false')"

COOKIE=$AUTH; CSRF=$AUTH_CSRF
req POST /api/logout
check "deconnexion" 200 "$CODE"
COOKIE=$AUTH
req GET /api/session
check "apres deconnexion : ancienne session inutilisable" oui "$(yn has '"authenticated":false')"
req POST /api/logout
check "deconnexion sans etre connecte : refusee" 401 "$CODE"

GOT429=non
for i in 1 2 3 4 5 6 7 8 9 10 11 12; do
  req POST /api/login "{\"identifier\":\"$U\",\"password\":\"mauvais-$i\"}"
  [ "$CODE" = 429 ] && GOT429=oui
done
check "force brute : blocage (429) apres des echecs repetes" oui "$GOT429"
check "historique : au moins 3 echecs enregistres" oui "$(yn test "$($M -N -e "SELECT COUNT(*) FROM login_history WHERE identifier='$U' AND success=0")" -ge 3)"
check "historique : 1 succes enregistre" 1 "$($M -N -e "SELECT COUNT(*) FROM login_history WHERE identifier='$U' AND success=1")"
check "evenements de securite enregistres" oui "$(yn test "$($M -N -e "SELECT COUNT(*) FROM security_events WHERE ip=INET6_ATON('127.0.0.1')")" -ge 1)"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
