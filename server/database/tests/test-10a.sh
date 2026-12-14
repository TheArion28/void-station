#!/bin/bash
# Etape 10A (joueur) - renvoi du lien d'activation (DEC-037). A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-10a.sh)
# Les comptes de test sont crees en base. Les e-mails sont mis en file puis PURGES avant que le cron ne les prenne :
# le script attend un moment de la minute ou le cron ne tourne pas.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
HDR=$T/h; BODY=$T/b
OK=0; KO=0
EP=zz-test-pend@example.com; EA=zz-test-act@example.com

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM jobs WHERE payload LIKE '%zz-test-%'; DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz%test%'); DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz%test%'); DELETE FROM users WHERE username LIKE 'zz%test%'; DELETE FROM rate_limits WHERE bucket LIKE 'game:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
cleanup() {
  purge
  rm -rf "$T"
  echo "--- nettoyage fait ; comptes zz restants : $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz%test%'") (attendu : 0) ; taches zz restantes : $(sql "SELECT COUNT(*) FROM jobs WHERE payload LIKE '%zz-test-%'") (attendu : 0)"
}
trap cleanup EXIT

# Le cron du jeu tourne a la seconde 0 de chaque minute : on demarre juste apres, pour avoir ~35 s tranquilles
while [ "$(date +%S | sed 's/^0//')" -ge 20 ] || [ "$(date +%S | sed 's/^0//')" -lt 3 ]; do sleep 1; done
purge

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
yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
jobs_n() { sql "SELECT COUNT(*) FROM jobs WHERE payload LIKE '%\"to\":\"$1\"%' AND payload LIKE '%verify_email%'"; }

echo "=== Etape 10A : renvoi du lien d'activation ($(hostname))"
sql "INSERT INTO users (username, email, password_hash, status) VALUES ('zz_test_pend', '$EP', '$HASH', 'pending')"
sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('zz_test_act', '$EA', '$HASH', 'active', UTC_TIMESTAMP())"
IDP=$(sql "SELECT id FROM users WHERE username='zz_test_pend'")
OLD=$(php -r 'echo bin2hex(random_bytes(32));')
sql "INSERT INTO user_tokens (user_id, type, token_hash, expires_at) VALUES ($IDP, 'verify_email', SHA2('$OLD',256), UTC_TIMESTAMP() - INTERVAL 1 HOUR)"

req GET /api/session
req POST /api/verify-email "{\"token\":\"$OLD\"}"
check "lien expire : refuse" 400 "$CODE"

req POST /api/resend-verification '{"email":"zz-test-inconnu@example.com"}'
check "adresse inconnue : reponse neutre (200)" 200 "$CODE"
NEUTRE=$(cat "$BODY")
check "adresse inconnue : aucune tache creee" 0 "$(jobs_n zz-test-inconnu@example.com)"
req POST /api/resend-verification '{"email":"pas-une-adresse"}'
check "adresse invalide : meme reponse neutre" "200/$NEUTRE" "$CODE/$(cat "$BODY")"
req POST /api/resend-verification '{}'
check "corps vide : meme reponse neutre" "200/$NEUTRE" "$CODE/$(cat "$BODY")"
req POST /api/resend-verification "{\"email\":\"$EA\"}"
check "compte deja actif : meme reponse neutre" "200/$NEUTRE" "$CODE/$(cat "$BODY")"
check "compte deja actif : aucun e-mail d'activation envoye" 0 "$(jobs_n $EA)"

req POST /api/resend-verification "{\"email\":\"$EP\"}"
check "compte en attente : meme reponse neutre" "200/$NEUTRE" "$CODE/$(cat "$BODY")"
check "compte en attente : 1 e-mail d'activation en file" 1 "$(jobs_n $EP)"
NEW=$(sql "SELECT payload FROM jobs WHERE payload LIKE '%$EP%' ORDER BY id DESC LIMIT 1" | sed -n 's/.*"token":"\([a-f0-9]*\)".*/\1/p')
check "nouveau jeton present (64 hex)" 64 "${#NEW}"
check "le jeton en clair n'est pas stocke dans user_tokens" 0 "$(sql "SELECT COUNT(*) FROM user_tokens WHERE token_hash='$NEW'")"
check "un seul jeton d'activation valide pour le compte" 1 "$(sql "SELECT COUNT(*) FROM user_tokens WHERE user_id=$IDP AND type='verify_email' AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()")"

req POST /api/resend-verification "{\"email\":\"  $(echo $EP | tr 'a-z' 'A-Z')  \"}"
check "adresse en majuscules et avec espaces : acceptee (2e envoi)" 2 "$(jobs_n $EP)"
req POST /api/resend-verification "{\"email\":\"$EP\"}"
check "3e envoi dans l'heure : accepte" 3 "$(jobs_n $EP)"
req POST /api/resend-verification "{\"email\":\"$EP\"}"
check "4e envoi dans l'heure : plafonne (3 maximum), reponse inchangee" "3/200/$NEUTRE" "$(jobs_n $EP)/$CODE/$(cat "$BODY")"

NEW=$(sql "SELECT payload FROM jobs WHERE payload LIKE '%$EP%' ORDER BY id DESC LIMIT 1" | sed -n 's/.*"token":"\([a-f0-9]*\)".*/\1/p')
req POST /api/verify-email "{\"token\":\"$NEW\"}"
check "dernier lien : active le compte" "200/active" "$CODE/$(sql "SELECT status FROM users WHERE id=$IDP")"
check "activation : portefeuille ouvert avec le metal initial" 40 "$(sql "SELECT metal FROM wallets WHERE user_id=$IDP")"
req POST /api/verify-email "{\"token\":\"$NEW\"}"
check "lien deja utilise : refuse" 400 "$CODE"

COOKIE=""; CSRF=""
req POST /api/resend-verification "{\"email\":\"$EP\"}"
check "sans jeton CSRF : refuse" 419 "$CODE"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
