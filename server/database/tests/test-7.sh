#!/bin/bash
# Etape 7 - registre du metal. A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-7.sh)
# Aucun e-mail n'est envoye : les taches de test sont purgees avant le cron.
set -u
V=/var/www/voidstation.shendow.fr
ENV=$V/config/game/.env
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
CLI="php $V/database/tests/ledger-cli.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
HDR=$T/h; BODY=$T/b; BAK=$T/env.ferme
OK=0; KO=0
UA=zz_test_la; EA=zz-test-la@example.com
UB=zz_test_lb; EB=zz-test-lb@example.com
P='Un-Mot-De-Passe-Solide-42'

if ! grep -q '^LEDGER_KEY=[a-f0-9]\{64\}$' "$ENV"; then echo "LEDGER_KEY absente ou invalide dans $ENV - STOP"; exit 1; fi

purge() {
  $M -e "DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz%test%'); DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz%test%'); DELETE FROM users WHERE username LIKE 'zz%test%'; DELETE FROM login_history WHERE identifier LIKE 'zz%test%'; DELETE FROM jobs WHERE payload LIKE '%zz-test-%'; DELETE FROM rate_limits WHERE bucket LIKE 'game:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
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
  echo "--- nettoyage fait ; REGISTRATION_OPEN : $(grep -c '^REGISTRATION_OPEN=' "$ENV") ligne (attendu : 0) ; comptes zz restants : $($M -N -e "SELECT COUNT(*) FROM users WHERE username LIKE 'zz%test%'") (attendu : 0)"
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
tok() { $M -N -e "SELECT payload FROM jobs WHERE payload LIKE '%\"template\":\"verify_email\"%' AND payload LIKE '%$1%' ORDER BY id DESC LIMIT 1" | sed -n 's/.*"token":"\([a-f0-9]*\)".*/\1/p'; }
sql() { $M -N -e "$1"; }
register_and_verify() { # pseudo e-mail
  anon
  req POST /api/register "{\"username\":\"$1\",\"email\":\"$2\",\"password\":\"$P\"}"
  local t; t=$(tok "$2")
  req POST /api/verify-email "{\"token\":\"$t\"}"
}
login() { anon; req POST /api/login "{\"identifier\":\"$1\",\"password\":\"$P\"}"; }

echo "=== Etape 7 : registre du metal ($(hostname))"
echo 'REGISTRATION_OPEN=true' >> "$ENV"

register_and_verify $UA $EA
check "activation du compte A" 200 "$CODE"
IDA=$(sql "SELECT id FROM users WHERE username='$UA'")
check "portefeuille ouvert a l'activation : 40 metal, 1 ecriture" "40	1" "$(sql "SELECT metal, seq FROM wallets WHERE user_id=$IDA")"
check "ecriture initiale : motif, montant et solde" "initial_grant	40	40" "$(sql "SELECT reason, delta, balance_after FROM ledger_entries WHERE user_id=$IDA AND seq=1")"

register_and_verify $UB $EB
IDB=$(sql "SELECT id FROM users WHERE username='$UB'")
check "activation du compte B" 40 "$(sql "SELECT metal FROM wallets WHERE user_id=$IDB")"

anon
req GET /api/wallet
check "solde sans connexion : refuse" 401 "$CODE"

login $UA
req GET /api/wallet
check "solde du joueur A" 200 "$CODE"
check "solde A : 40 sur 200" oui "$(yn has '"metal":40,"capacity":200')"

$CLI apply $IDB -15 extraction "test-debit-b-0001" >/dev/null
req GET "/api/wallet?user_id=$IDB&uid=$IDB"
check "IDOR : un identifiant dans la requete est ignore (A voit son solde)" oui "$(yn has '"metal":40,')"
login $UB
req GET /api/wallet
check "solde du joueur B apres un debit de 15" oui "$(yn has '"metal":25,')"

check "ouverture d'un portefeuille deja ouvert : aucun effet" "OK {\"balance\":40}" "$($CLI open $IDA)"
check "toujours une seule ecriture initiale" 1 "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$IDA")"

R1=$($CLI apply $IDA -20 repair_relay "test-repair-0001")
check "debit 20 : solde 20" oui "$(yn grep -q '"balance":20,"replayed":false' <<<"$R1")"
R2=$($CLI apply $IDA -20 repair_relay "test-repair-0001")
check "meme cle rejouee : rejeu sans second debit" oui "$(yn grep -q '"balance":20,"replayed":true' <<<"$R2")"
check "rejeu : 2 ecritures seulement" 2 "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$IDA")"
check "meme cle, montant different : refuse" "ERR idempotency_conflict" "$($CLI apply $IDA -5 repair_relay "test-repair-0001")"
check "solde insuffisant : refuse" "ERR insufficient_funds" "$($CLI apply $IDA -21 repair_relay "test-repair-0002")"
check "solde inchange apres un refus" 20 "$(sql "SELECT metal FROM wallets WHERE user_id=$IDA")"
check "depassement de capacite : refuse" "ERR over_capacity" "$($CLI apply $IDA 181 extraction "test-extract-0001")"
R3=$($CLI apply $IDA 180 extraction "test-extract-0002")
check "credit jusqu'a la capacite : solde 200" oui "$(yn grep -q '"balance":200,' <<<"$R3")"
check "montant nul refuse" "ERR invalid_amount" "$($CLI apply $IDA 0 extraction "test-zero-00001")"
check "motif inconnu refuse" "ERR invalid_reason" "$($CLI apply $IDA 5 cheat "test-cheat-0001")"
check "cle d'idempotence trop courte refusee" "ERR idempotency_key_invalid" "$($CLI apply $IDA 5 extraction abc)"
check "portefeuille inexistant refuse" "ERR no_wallet" "$($CLI apply 999999999 5 extraction "test-nowallet-01")"

sql "INSERT INTO users (username, email, password_hash, status) VALUES ('zz_test_pend', 'zz-test-pend@example.com', 'x', 'pending')" 
IDP=$(sql "SELECT id FROM users WHERE username='zz_test_pend'")
check "compte non active : pas de portefeuille" "ERR no_user" "$($CLI open $IDP)"

check "registre intact apres ces operations" CLEAN "$($CLI verify $IDA)"

# Concurrence : 20 debits de 5 en parallele depuis un solde de 40 -> exactement 8 reussissent
$CLI apply $IDA -160 repair_relay "test-reset-0001" >/dev/null
for i in $(seq 1 20); do ( $CLI apply $IDA -5 repair_relay "test-par-$i-0001" > "$T/p$i" ) & done; wait
check "concurrence : 8 debits reussis sur 20" 8 "$(cat $T/p* | grep -c '^OK')"
check "concurrence : 12 refus pour solde insuffisant" 12 "$(cat $T/p* | grep -c '^ERR insufficient_funds')"
check "concurrence : aucune autre erreur" 0 "$(cat $T/p* | grep -c 'ERR exception')"
check "concurrence : solde final 0, jamais negatif" 0 "$(sql "SELECT metal FROM wallets WHERE user_id=$IDA")"
rm -f $T/p*

# Concurrence : une meme cle rejouee 10 fois en parallele -> une seule application
for i in $(seq 1 10); do ( $CLI apply $IDA 10 extraction "test-race-same-1" > "$T/s$i" ) & done; wait
check "meme cle en parallele : une seule application" 1 "$(cat $T/s* | grep -c '"replayed":false')"
check "meme cle en parallele : 9 rejeux" 9 "$(cat $T/s* | grep -c '"replayed":true')"
check "meme cle en parallele : solde 10" 10 "$(sql "SELECT metal FROM wallets WHERE user_id=$IDA")"
check "registre intact apres les courses" CLEAN "$($CLI verify $IDA)"

# Falsification : modifier une ecriture ou le solde en SQL doit etre detecte
sql "UPDATE ledger_entries SET delta = delta + 1 WHERE user_id=$IDA AND seq=2"
check "falsification d'une ecriture detectee (HMAC)" oui "$(yn grep -q 'hmac@2' <<<"$($CLI verify $IDA)")"
sql "UPDATE ledger_entries SET delta = delta - 1 WHERE user_id=$IDA AND seq=2"
check "ecriture restauree : registre intact" CLEAN "$($CLI verify $IDA)"
sql "UPDATE wallets SET metal = metal + 100 WHERE user_id=$IDA"
check "solde gonfle en SQL detecte" oui "$(yn grep -q 'wallet_balance' <<<"$($CLI verify $IDA)")"
sql "UPDATE wallets SET metal = metal - 100 WHERE user_id=$IDA"
check "solde restaure : registre intact" CLEAN "$($CLI verify $IDA)"

# Un compte suspendu perd l'acces immediatement, session comprise
login $UB
sql "UPDATE users SET status='suspended' WHERE id=$IDB"
req GET /api/wallet
check "compte suspendu : acces coupe sur-le-champ" 401 "$CODE"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
