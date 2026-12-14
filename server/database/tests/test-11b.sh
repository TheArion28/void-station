#!/bin/bash
# Etape 11B - credit de l'extracteur par blocs (DEC-047) : une lecture n'ecrit plus au registre tant qu'un bloc n'est pas du.
# A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-11b.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin avec leur registre et leur station).
# Aucun e-mail n'est envoye. Le temps est avance en modifiant les dates en base (UTC_TIMESTAMP), jamais l'horloge du serveur.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
HDR=$T/h; BODY=$T/b
OK=0; KO=0
P='Un-Mot-De-Passe-Solide-42'

# Garde-fous : le code doit compiler ET se charger, sinon tout echouerait pour une seule raison
LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
if [ -n "$LINT" ]; then echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP (aucun test n'a ete lance) :"; echo "$LINT"; exit 1; fi
LOAD=$(php $V/database/tests/check-load.php 2>&1)
if [ "$LOAD" != "OK" ]; then echo "UNE CLASSE NE SE CHARGE PAS - STOP (aucun test n'a ete lance) : $LOAD"; exit 1; fi
grep -q '^LEDGER_KEY=[a-f0-9]\{64\}$' $V/config/game/.env || { echo "LEDGER_KEY absente - STOP"; exit 1; }
grep -q 'EXTRACT_BLOCK_UNITS' $V/app/Game/Rules.php || { echo "Rules.php n'est pas la version 11B (EXTRACT_BLOCK_UNITS absente) - STOP"; exit 1; }
grep -q "'settle'" $V/app/Game/Station.php || { echo "Station.php n'est pas la version 11B - STOP"; exit 1; }

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM hq_adjustments WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%';
       DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM stations WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM users WHERE username LIKE 'zz\_test\_%';
       DELETE FROM login_history WHERE identifier LIKE 'zz%test%'; DELETE FROM rate_limits WHERE bucket LIKE 'game:%';
       DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "--- nettoyage fait ; comptes zz_test restants : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), HQ $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'"), ajustements $(sql "SELECT COUNT(*) FROM hq_adjustments WHERE reason LIKE 'zz-test%'") (attendu : 0, 0, 0)"
}
trap cleanup EXIT

yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
num() { sed -n "s/.*\"$1\":\([0-9]*\).*/\1/p" <<<"$2" | head -n1; }   # num <cle> <json>
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
mkuser() { # pseudo -> id (compte actif, portefeuille ouvert, 40 metal, station creee)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  echo "$id"
}
ent() { sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1"; }
wal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
setup_extractor() { # id secondes_dues -> relais repare, extracteur actif, derniere inscription il y a N secondes
  sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR, extractor_active=1, last_extracted_at=UTC_TIMESTAMP() - INTERVAL $2 SECOND WHERE user_id=$1"
}
wait_quiet() { while [ "$(date +%S | sed 's/^0//')" -ge 52 ] || [ "$(date +%S | sed 's/^0//')" -lt 3 ]; do sleep 1; done; }
cron_raw() { runuser -u vs-game -- php $V/app/cron.php 2>&1; }
cron_run() { local o i; for i in 1 2 3 4 5 6; do o=$(cron_raw); case "$o" in *"VERROU OCCUPE"*) sleep 4;; *) break;; esac; done; echo "$o"; }

echo "=== Etape 11B : extraction par blocs ($(hostname))"

# --- A. Une lecture n'ecrit pas au registre tant qu'un bloc n'est pas du
IDA=$(mkuser zz_test_ea)
check "joueur de test : 40 metal, 1 ecriture (metal initial)" "40/1" "$(wal $IDA)/$(ent $IDA)"
setup_extractor $IDA 95
R=$($SCLI state $IDA)
check "95 s d'extraction : le joueur voit 43 (40 inscrits + 3 en attente)" "43/3" "$(num metal "$R")/$(num pending "$R")"
check "95 s d'extraction : rien n'est ecrit (registre et solde inscrits inchanges)" "40/1" "$(wal $IDA)/$(ent $IDA)"
check "95 s d'extraction : la derniere inscription n'a pas bouge (fenetre conservee)" oui "$(yn test "$(sql "SELECT TIMESTAMPDIFF(SECOND, last_extracted_at, UTC_TIMESTAMP()) >= 95 FROM stations WHERE user_id=$IDA")" = 1)"

for i in $(seq 1 20); do ( $SCLI state $IDA > "$T/s$i" ) & done; wait
check "20 lectures en parallele : aucune erreur" 0 "$(cat $T/s* | grep -c '^ERR')"
check "20 lectures en parallele : toujours aucune ecriture au registre" "40/1" "$(wal $IDA)/$(ent $IDA)"
rm -f $T/s*

setup_extractor $IDA 540
R=$($SCLI state $IDA)
check "540 s (18 unites, sous le bloc de 20) : 58 visibles, rien d'ecrit" "58/18/1" "$(num metal "$R")/$(num pending "$R")/$(ent $IDA)"

# --- B. Un bloc complet est inscrit a la lecture
setup_extractor $IDA 600
OLD=$(sql "SELECT last_extracted_at FROM stations WHERE user_id=$IDA")
OLDTS=$(date -u -d "$OLD" +%s)
R=$($SCLI state $IDA)
check "600 s (20 unites = un bloc) : inscrit, 60 metal, plus rien en attente" "60/0/2" "$(num metal "$R")/$(num pending "$R")/$(ent $IDA)"
check "bloc inscrit : une seule ecriture de +20, motif extraction" "20/extraction" "$(sql "SELECT delta FROM ledger_entries WHERE user_id=$IDA AND seq=2")/$(sql "SELECT reason FROM ledger_entries WHERE user_id=$IDA AND seq=2")"
check "bloc inscrit : cle d'idempotence = debut de la fenetre" "ext:$IDA:$OLDTS" "$(sql "SELECT idem_key FROM ledger_entries WHERE user_id=$IDA AND seq=2")"
check "bloc inscrit : la fenetre avance de exactement 600 s" 600 "$(sql "SELECT TIMESTAMPDIFF(SECOND, '$OLD', last_extracted_at) FROM stations WHERE user_id=$IDA")"
check "registre intact apres l'inscription" CLEAN "$($LCLI verify $IDA)"
$SCLI state $IDA >/dev/null; $SCLI state $IDA >/dev/null
check "lectures suivantes : plus aucune ecriture" "60/2" "$(wal $IDA)/$(ent $IDA)"

# --- C. Une action inscrit l'extraction en attente
setup_extractor $IDA 95
R=$($SCLI extract $IDA)
check "action (extract, deja actif) : inscrit les 3 unites en attente" "63/0/3" "$(num metal "$R")/$(num pending "$R")/$(ent $IDA)"
check "action : reponse 'deja fait' (pas de second lancement)" oui "$(yn grep -q '"already":true' <<<"$R")"

# --- D. Stock plein : on inscrit exactement ce qui rentre
IDB=$(mkuser zz_test_eb)
$LCLI apply $IDB 150 extraction "test-fill-b-0001" >/dev/null
setup_extractor $IDB 600
R=$($SCLI state $IDB)
check "stock a 190, 20 unites dues : seules les 10 qui rentrent sont inscrites (200, plein)" "200/0/3" "$(num metal "$R")/$(num pending "$R")/$(ent $IDB)"
check "stock plein : indicateur 'plein' vrai" oui "$(yn grep -q '"full":true' <<<"$R")"
$SCLI state $IDB >/dev/null
check "stock plein : les lectures suivantes n'ecrivent rien" "200/3" "$(wal $IDB)/$(ent $IDB)"
check "registre du joueur B intact" CLEAN "$($LCLI verify $IDB)"

IDC=$(mkuser zz_test_ec)
$LCLI apply $IDC 150 extraction "test-fill-c-0001" >/dev/null
setup_extractor $IDC 120
R=$($SCLI state $IDC)
check "stock a 190, 4 unites dues (reste de la place) : 194 visibles, rien d'ecrit" "194/4/2/190" "$(num metal "$R")/$(num pending "$R")/$(ent $IDC)/$(wal $IDC)"
setup_extractor $IDC 300
R=$($SCLI state $IDC)
check "stock a 190, 10 unites dues = place restante : inscrit, 200, plein" "200/0/3" "$(num metal "$R")/$(num pending "$R")/$(ent $IDC)"
check "registre du joueur C intact" CLEAN "$($LCLI verify $IDC)"

# --- E. Retour apres 24 h : plafonne, une seule ecriture
IDD=$(mkuser zz_test_ed)
setup_extractor $IDD 86400
R=$($SCLI state $IDD)
check "retour apres 24 h : plafonne a 200, une seule ecriture" "200/2" "$(num metal "$R")/$(ent $IDD)"

# --- F. Un ajustement du personnel regle d'abord l'extraction en attente
# Ordre voulu : tout ce qui est lent (comptes du HQ, attente de la seconde calme du cron) AVANT de mettre l'extraction en attente,
# sinon le nombre d'unites dues dependrait de la seconde ou l'on lance le test.
STAFF1=$($HELP create zz_test_hq1 admin 'Phrase-Test-Staff-Un-4812' 0 | sed -n 's/^ID=//p')
STAFF2=$($HELP create zz_test_hq2 founder 'Phrase-Test-Staff-Deux-7391' 0 | sed -n 's/^ID=//p')
check "membres du HQ de test crees" oui "$(yn test -n "$STAFF1" -a -n "$STAFF2")"
IDE=$(mkuser zz_test_ee)
wait_quiet
setup_extractor $IDE 150
R=$($SCLI state $IDE)
check "avant ajustement : 45 visibles (40 + 5 en attente), 40 inscrits" "45/5/40" "$(num metal "$R")/$(num pending "$R")/$(wal $IDE)"
sql "INSERT INTO hq_adjustments (user_id, delta, reason, requested_by, status, expires_at, decided_by, decided_at)
     VALUES ($IDE, -43, 'zz-test-debit-apres-extraction', $STAFF1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $STAFF2, UTC_TIMESTAMP())"
ADJ=$(sql "SELECT id FROM hq_adjustments WHERE reason='zz-test-debit-apres-extraction'")
OUT=$(cron_run)
EXTR=$(sql "SELECT delta FROM ledger_entries WHERE user_id=$IDE AND reason='extraction'")
check "debit de 43 sur un solde inscrit de 40 (45 visibles) : applique, pas de refus pour solde insuffisant" "applied" "$(sql "SELECT status FROM hq_adjustments WHERE id=$ADJ")"
check "l'extraction reglee avant l'ajustement vaut 5 ou 6 unites (selon la seconde)" oui "$(yn test "${EXTR:-0}" -ge 5 -a "${EXTR:-0}" -le 6)"
check "solde final = 40 + extraction reglee - 43" "$((40 + ${EXTR:-0} - 43))" "$(wal $IDE)"
check "ordre du registre : metal initial, extraction reglee, puis ajustement" "initial_grant,extraction,adjustment" "$(sql "SELECT GROUP_CONCAT(reason ORDER BY seq SEPARATOR ',') FROM ledger_entries WHERE user_id=$IDE")"
check "registre du joueur E intact" CLEAN "$($LCLI verify $IDE)"
R=$($SCLI state $IDE)
check "apres l'ajustement : l'extracteur continue depuis la fenetre reglee (rien de perdu, rien de double)" oui "$(yn test "$(num pending "$R")" -le 1)"

# --- G. Cote joueur (HTTP) : le metal en attente est visible, le contrat de l'API est inchange
IDF=$(mkuser zz_test_ef)
setup_extractor $IDF 95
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
req GET /api/session
req POST /api/login "{\"identifier\":\"zz_test_ef\",\"password\":\"$P\"}"
check "connexion du joueur de test" 200 "$CODE"
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 95 SECOND WHERE user_id=$IDF"
req GET /api/station
J=$(cat "$BODY")
check "API : 200, metal = 43 (40 + 3 en attente)" "200/43/3" "$CODE/$(num metal "$J")/$(num pending "$J")"
check "API : champs historiques inchanges (capacite, relais, energie, extracteur actif)" "200/oui/oui/oui" "$(num capacity "$J")/$(yn grep -q '"state":"repaired"' <<<"$J")/$(yn grep -q '"active":true' <<<"$J")/$(yn grep -q '"margin":2[,}]' <<<"$J")"
check "API : la lecture n'a rien ecrit au registre" "40/1" "$(wal $IDF)/$(ent $IDF)"

# --- H. Le rapprochement ne voit aucune anomalie due aux extractions en attente
OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php 2>&1 | head -n1)
check "rapprochement du registre : aucune anomalie (le metal en attente n'est pas dans le registre)" oui "$(yn grep -q '^OK anomalies=0' <<<"$OUT")"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
