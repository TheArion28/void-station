#!/bin/bash
# Etape 6B - verification d'e-mail et reinitialisation du mot de passe (sans envoi reel d'e-mail).
# A lancer en root sur web-vm-01, AVANT d'installer le cron :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-6b.sh)
set -u
V=/var/www/voidstation.shendow.fr
ENV=$V/config/game/.env
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
HDR=$T/h; BODY=$T/b; BAK=$T/env.ferme
OK=0; KO=0
U=zz_test_c; E=zz-test-c@example.com; P='Un-Mot-De-Passe-Solide-42'; P2='Nouveau-Secret-Tres-Long-77'

purge() {
  $M -e "DELETE FROM users WHERE username LIKE 'zz%test%'; DELETE FROM login_history WHERE identifier LIKE 'zz%test%'; DELETE FROM jobs WHERE payload LIKE '%zz-test-%' OR type = 'test-grants'; DELETE FROM rate_limits WHERE bucket LIKE 'game:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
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

req() {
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
anon() { COOKIE=""; CSRF=""; req GET /api/session; }
has() { grep -q "$1" "$BODY"; }
yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
tok() { $M -N -e "SELECT payload FROM jobs WHERE payload LIKE '%\"template\":\"$1\"%' AND payload LIKE '%zz-test-c%' ORDER BY id DESC LIMIT 1" | sed -n 's/.*"token":"\([a-f0-9]*\)".*/\1/p'; }
jobs_n() { $M -N -e "SELECT COUNT(*) FROM jobs WHERE payload LIKE '%\"template\":\"$1\"%' AND payload LIKE '%zz-test-c%'"; }

echo "=== Etape 6B ($(hostname))"
echo 'REGISTRATION_OPEN=true' >> "$ENV"
anon

req POST /api/register "{\"username\":\"$U\",\"email\":\"$E\",\"password\":\"$P\"}"
check "inscription acceptee" 200 "$CODE"
check "base : compte en attente" pending "$($M -N -e "SELECT status FROM users WHERE username='$U'")"
check "file : 1 e-mail de verification en attente" 1 "$(jobs_n verify_email)"
VT=$(tok verify_email)
check "jeton de verification present dans le contenu de la tache" 64 "${#VT}"
check "base : le jeton brut n'est pas stocke dans user_tokens" 0 "$($M -N -e "SELECT COUNT(*) FROM user_tokens WHERE token_hash='$VT'")"
check "base : son empreinte SHA-256 l'est" 1 "$($M -N -e "SELECT COUNT(*) FROM user_tokens WHERE token_hash=SHA2('$VT',256)")"

anon
req POST /api/login "{\"identifier\":\"$U\",\"password\":\"$P\"}"
check "connexion refusee avant verification" 401 "$CODE"

req POST /api/verify-email '{"token":"0000000000000000000000000000000000000000000000000000000000000000"}'
check "verification : jeton inconnu refuse" 400 "$CODE"
req POST /api/verify-email '{"token":"pas-un-jeton"}'
check "verification : jeton mal forme refuse" 400 "$CODE"
req POST /api/verify-email "{\"token\":\"$VT\"}"
check "verification : jeton valide accepte" 200 "$CODE"
check "base : compte actif avec date de verification" "active	1" "$($M -N -e "SELECT status, email_verified_at IS NOT NULL FROM users WHERE username='$U'")"
req POST /api/verify-email "{\"token\":\"$VT\"}"
check "verification : jeton deja utilise refuse" 400 "$CODE"

req POST /api/login "{\"identifier\":\"$U\",\"password\":\"$P\"}"
check "connexion acceptee apres verification" 200 "$CODE"
SESS_A=$COOKIE

anon
req POST /api/forgot '{"email":"zz-test-inconnu@example.com"}'
check "oubli : adresse inconnue, reponse neutre" 200 "$CODE"
NEUTRE=$(cat "$BODY")
check "oubli : aucune tache creee pour une adresse inconnue" 0 "$($M -N -e "SELECT COUNT(*) FROM jobs WHERE payload LIKE '%zz-test-inconnu%'")"
req POST /api/forgot "{\"email\":\"$E\"}"
check "oubli : adresse connue, meme reponse" "$NEUTRE" "$(cat "$BODY")"
check "oubli : 1 e-mail de reinitialisation en file" 1 "$(jobs_n reset_password)"
RT=$(tok reset_password)
check "reinitialisation : jeton present" 64 "${#RT}"

req POST /api/reset "{\"token\":\"$RT\",\"password\":\"court\"}"
check "reinitialisation : mot de passe trop court refuse" 422 "$CODE"
req POST /api/reset "{\"token\":\"$RT\",\"password\":\"$P2\"}"
check "reinitialisation : jeton toujours valable apres un refus" 200 "$CODE"
req POST /api/reset "{\"token\":\"$RT\",\"password\":\"$P2\"}"
check "reinitialisation : jeton deja utilise refuse" 400 "$CODE"
check "file : e-mail de confirmation du changement en file" 1 "$(jobs_n password_changed)"

COOKIE=$SESS_A; CSRF=""
req GET /api/session
check "ancienne session fermee apres changement de mot de passe" oui "$(yn has '"authenticated":false')"

anon
req POST /api/login "{\"identifier\":\"$U\",\"password\":\"$P\"}"
check "connexion : ancien mot de passe refuse" 401 "$CODE"
req POST /api/login "{\"identifier\":\"$U\",\"password\":\"$P2\"}"
check "connexion : nouveau mot de passe accepte" 200 "$CODE"

anon
req POST /api/forgot "{\"email\":\"$E\"}"; req POST /api/forgot "{\"email\":\"$E\"}"; req POST /api/forgot "{\"email\":\"$E\"}"
check "oubli : plafond par adresse (3 e-mails maximum par heure)" 3 "$(jobs_n reset_password)"
check "oubli : la reponse reste neutre au-dela du plafond" 200 "$CODE"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
