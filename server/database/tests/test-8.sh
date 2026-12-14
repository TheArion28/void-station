#!/bin/bash
# Etape 8 - station : relais et extracteur. A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-8.sh)
# Les comptes de test sont crees DIRECTEMENT en base (aucun e-mail, aucune tache dans la file).
# Le temps est avance en modifiant les dates en base (UTC_TIMESTAMP), jamais l'horloge du serveur.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
HDR=$T/h; BODY=$T/b
OK=0; KO=0
P='Un-Mot-De-Passe-Solide-42'

if ! grep -q '^LEDGER_KEY=[a-f0-9]\{64\}$' $V/config/game/.env; then echo "LEDGER_KEY absente - STOP"; exit 1; fi

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz%test%'); DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz%test%'); DELETE FROM stations WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz%test%'); DELETE FROM users WHERE username LIKE 'zz%test%'; DELETE FROM login_history WHERE identifier LIKE 'zz%test%'; DELETE FROM rate_limits WHERE bucket LIKE 'game:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "--- nettoyage fait ; comptes zz restants : $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz%test%'") (attendu : 0) ; taches creees par ce test : $(sql "SELECT COUNT(*) FROM jobs WHERE created_at > UTC_TIMESTAMP() - INTERVAL 3 MINUTE AND payload LIKE '%zz-test-%'") (attendu : 0)"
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
login() { anon; req POST /api/login "{\"identifier\":\"$1\",\"password\":\"$P\"}"; req GET /api/session; }
has() { grep -q "$1" "$BODY"; }
jn() { sed -n "s/.*\"$1\":\([0-9]*\).*/\1/p" "$BODY" | head -n1; }
js() { sed -n "s/.*\"$1\":\"\([a-z_]*\)\".*/\1/p" "$BODY" | head -n1; }
yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
mkuser() { # pseudo -> id (compte actif, portefeuille ouvert, 40 metal)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  echo "$id"
}
extr_n() { sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1 AND reason='extraction' AND delta>0"; }

echo "=== Etape 8 : station ($(hostname))"
IDA=$(mkuser zz_test_sa); IDB=$(mkuser zz_test_sb); IDC=$(mkuser zz_test_sc)

anon
req GET /api/station
check "station sans connexion : refusee" 401 "$CODE"
req POST /api/station/repair
check "reparation sans connexion : refusee" 401 "$CODE"

login zz_test_sa
req GET /api/station
check "etat de la station" 200 "$CODE"
check "relais en panne au depart" broken "$(js state)"
check "metal initial 40 sur 200" "40/200" "$(jn metal)/$(jn capacity)"
check "extracteur eteint" oui "$(yn has '"active":false')"
check "energie : production 30, demande 16 (8+5+3), marge 14" "30/16/14" "$(jn production)/$(jn demand)/$(jn margin)"
$LCLI apply $IDC -5 extraction "test-idor-0001" >/dev/null
req GET "/api/station?user_id=$IDC&uid=$IDC"
check "IDOR : un identifiant dans la requete est ignore (A voit 40, pas les 35 de C)" "200/40" "$CODE/$(jn metal)"
check "station : creation a la premiere lecture (1 ligne)" 1 "$(sql "SELECT COUNT(*) FROM stations WHERE user_id=$IDA")"

req POST /api/station/extract
check "extracteur avant reparation : refuse" 409 "$CODE"
check "extracteur avant reparation : code relay_not_ready" oui "$(yn has relay_not_ready)"

req POST /api/station/repair
check "reparation lancee" 200 "$CODE"
check "reparation : en cours" repairing "$(js state)"
check "reparation : 20 metal debites" 20 "$(jn metal)"
check "reparation : duree de 170 a 180 s" oui "$(yn test "$(jn seconds_left)" -ge 170 -a "$(jn seconds_left)" -le 180)"
req POST /api/station/repair
check "double clic : accepte sans second debit" 200 "$CODE"
check "double clic : marque deja fait" oui "$(yn has '"already":true')"
check "double clic : solde inchange" 20 "$(jn metal)"
check "double clic : un seul debit dans le registre" 1 "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$IDA AND reason='repair_relay'")"
req POST /api/station/extract
check "extracteur pendant la reparation : refuse" 409 "$CODE"

sql "UPDATE stations SET repair_ready_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE user_id=$IDA"
req GET /api/station
check "fin de reparation (apres 3 min)" repaired "$(js state)"
req POST /api/station/extract
check "extracteur lance" 200 "$CODE"
check "extracteur : actif, solde inchange" "oui/20" "$(yn has '"active":true')/$(jn metal)"
check "energie avec extracteur : demande 28 (8+5+12+3), marge 2" "28/2" "$(jn demand)/$(jn margin)"
req POST /api/station/extract
check "extracteur : second lancement sans effet" oui "$(yn has '"already":true')"

req GET /api/station
check "lecture immediate : rien n'est cree" 20 "$(jn metal)"
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE user_id=$IDA"
req GET /api/station
check "10 minutes d'extraction : 20 metal (2 par minute)" 40 "$(jn metal)"
req GET /api/station
check "relecture : pas de double credit" 40 "$(jn metal)"
check "registre : une ecriture d'extraction" 1 "$(extr_n $IDA)"

sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 24 HOUR WHERE user_id=$IDA"
req GET /api/station
check "retour apres 24 h : plafonne a 200" 200 "$(jn metal)"
check "stock plein : extracteur en pause" oui "$(yn has '"full":true')"
N1=$(extr_n $IDA)
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE user_id=$IDA"
req GET /api/station
check "stock plein : rien n'est cree de plus" "200/$N1" "$(jn metal)/$(extr_n $IDA)"
check "VM2 : meme etat (temps de MariaDB, pas de l'horloge locale)" 200 "$(ssh -o BatchMode=yes root@192.0.2.10 "php $V/database/tests/station-cli.php state $IDA" 2>/dev/null | sed -n 's/.*"metal":\([0-9]*\).*/\1/p')"

$LCLI apply $IDA -50 repair_relay "test-spend-0001" >/dev/null
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 100 SECOND WHERE user_id=$IDA"
req GET /api/station
check "100 s d'extraction apres une depense : 3 unites (150 + 3)" 153 "$(jn metal)"
check "registre du joueur A intact" CLEAN "$($LCLI verify $IDA)"

# Concurrence : 10 reparations en parallele (joueur B, 40 metal) -> un seul debit
for i in $(seq 1 10); do ( $SCLI repair $IDB > "$T/r$i" ) & done; wait
check "10 reparations en parallele : 10 reponses OK" 10 "$(cat $T/r* | grep -c '^OK')"
check "10 reparations en parallele : une seule effective" 1 "$(cat $T/r* | grep -c '"already":false')"
check "10 reparations en parallele : un seul debit, solde 20" "1/20" "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$IDB AND reason='repair_relay'")/$(sql "SELECT metal FROM wallets WHERE user_id=$IDB")"
rm -f $T/r*

# Concurrence : 20 lectures en parallele avec 10 minutes d'extraction dues -> un seul credit
sql "UPDATE stations SET relay_state='repaired', repair_ready_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE user_id=$IDB"
$SCLI extract $IDB >/dev/null
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE user_id=$IDB"
for i in $(seq 1 20); do ( $SCLI state $IDB > "$T/s$i" ) & done; wait
check "20 lectures en parallele : aucune erreur" 0 "$(cat $T/s* | grep -c '^ERR')"
check "20 lectures en parallele : un seul credit de 20" "40/1" "$(sql "SELECT metal FROM wallets WHERE user_id=$IDB")/$(extr_n $IDB)"
check "registre du joueur B intact" CLEAN "$($LCLI verify $IDB)"
rm -f $T/s*

# Solde insuffisant : tout est annule
$LCLI apply $IDC -30 extraction "test-spend-0002" >/dev/null
check "solde insuffisant (5 < 20) : reparation refusee" "ERR insufficient_funds" "$($SCLI repair $IDC)"
check "reparation refusee : relais toujours en panne, solde 5" "broken/5" "$(sql "SELECT relay_state FROM stations WHERE user_id=$IDC")/$(sql "SELECT metal FROM wallets WHERE user_id=$IDC")"
check "reparation refusee : aucune ecriture de reparation" 0 "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$IDC AND reason='repair_relay'")"
check "registre du joueur C intact" CLEAN "$($LCLI verify $IDC)"

check "action inconnue refusee" "ERR invalid_action" "$($SCLI cheat $IDC)"
sql "INSERT INTO users (username, email, password_hash, status) VALUES ('zz_test_sp', 'zz_test_sp@example.com', 'x', 'pending')"
check "compte non active : pas de station" "ERR no_user" "$($SCLI state $(sql "SELECT id FROM users WHERE username='zz_test_sp'"))"

login zz_test_sb
sql "UPDATE users SET status='suspended' WHERE id=$IDB"
req GET /api/station
check "compte suspendu : acces coupe sur-le-champ" 401 "$CODE"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
