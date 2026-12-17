#!/bin/bash
# Lot 0.1b-8B : journal du joueur (game_events), notifications internes (inbox), rapport de retour.
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -") :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-15.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin ; journal et notifications partent avec eux).
# Le temps est avance en modifiant des dates en base (UTC_TIMESTAMP), jamais l'horloge du serveur. Aucun e-mail n'est envoye.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
JCLI="runuser -u vs-game -- php $V/app/cli_journal.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
HDR=$T/h; BODY=$T/b
OK=0; KO=0
P='Un-Mot-De-Passe-Solide-42'

# --- Arret net si le code deploye ne compile pas, ne se charge pas, ou si la base n'est pas prete
command -v runuser >/dev/null || { echo "runuser introuvable : ouvrez le shell root avec \"su -\" (ou export PATH=/usr/sbin:/sbin:\$PATH) - STOP"; exit 1; }
LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
[ -z "$LINT" ] || { echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP :"; echo "$LINT"; exit 1; }
[ "$(php $V/database/tests/check-load.php 2>&1)" = OK ] || { echo "UNE CLASSE NE SE CHARGE PAS - STOP"; exit 1; }
grep -q '^LEDGER_KEY=[a-f0-9]\{64\}$' $V/config/game/.env || { echo "LEDGER_KEY absente - STOP"; exit 1; }
# Toutes les lectures en UTC, comme l'application (le serveur MariaDB peut etre a l'heure locale)
sql() { $M -N -e "SET time_zone = '+00:00'; $1"; }
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='014_journal'")" = 1 ] || { echo "migration 014_journal non appliquee - STOP"; exit 1; }
grep -q 'journalFaultEnd' $V/app/Game/Station.php || { echo "Station.php n'est pas la version 0.1b-8B - STOP"; exit 1; }

HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
purge() {
  sql "DELETE FROM station_faults WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%';
       DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM station_pauses WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM stations WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM users WHERE username LIKE 'zz\_test\_%';
       DELETE FROM login_history WHERE identifier LIKE 'zz%test%'; DELETE FROM rate_limits WHERE bucket LIKE 'game:%' OR bucket LIKE 'hq:%';
       DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), faits orphelins $(sql "SELECT COUNT(*) FROM game_events WHERE user_id NOT IN (SELECT id FROM users)"), notifications orphelines $(sql "SELECT COUNT(*) FROM notifications WHERE user_id NOT IN (SELECT id FROM users)") (attendu : 0, 0, 0)"
  echo "--- somme des faits = somme du registre (toute la base, depuis la coupure) : $($JCLI verify 2>&1)"
}
trap cleanup EXIT

yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
fld() { grep -o "\"$2\":-\\?[0-9]*" <<<"$1" | head -n1 | cut -d: -f2; }
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
mkuser() { # pseudo -> id (compte actif, portefeuille ouvert avec 40 metal, station creee)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  echo "$id"
}
setup_ext() { # joueur secondes_dues batterie : relais repare, extracteur lance, derniere inscription il y a N secondes
  sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR, extractor_active=1,
       extractor_started_at=UTC_TIMESTAMP() - INTERVAL 3 HOUR, last_extracted_at=UTC_TIMESTAMP() - INTERVAL $2 SECOND,
       battery=$3, battery_at=UTC_TIMESTAMP() WHERE user_id=$1"
}
ev() { sql "SELECT COUNT(*) FROM game_events WHERE user_id=$1 AND type='$2'"; }
nt() { sql "SELECT COUNT(*) FROM notifications WHERE user_id=$1 AND kind='$2' AND priority='$3'"; }
ledger_ext() { sql "SELECT COALESCE(SUM(delta), 0) FROM ledger_entries WHERE user_id=$1 AND reason='extraction'"; }
facts_ext() { sql "SELECT COALESCE(SUM(v1), 0) FROM game_events WHERE user_id=$1 AND type='extraction'"; }
keys_match() { # toutes les ecritures d'extraction ont un fait de meme cle et de meme montant, et inversement
  sql "SELECT (SELECT COUNT(*) FROM ledger_entries l LEFT JOIN game_events g ON g.user_id=l.user_id AND g.dedupe_key=l.idem_key AND g.type='extraction'
               WHERE l.user_id=$1 AND l.reason='extraction' AND (g.id IS NULL OR g.v1 <> l.delta))
       + (SELECT COUNT(*) FROM game_events g LEFT JOIN ledger_entries l ON l.user_id=g.user_id AND l.idem_key=g.dedupe_key AND l.reason='extraction'
               WHERE g.user_id=$1 AND g.type='extraction' AND l.id IS NULL)"
}
gphp() { runuser -u vs-game -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","game");define("LOG_CHANNEL","game");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/game/.env");'"$1" 2>&1; }

# --- HTTP (meme helpers que test-11b)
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
# Valeur JSON de la derniere reponse par chemin (a.b.0.c ; « # » = nombre d'elements)
jv() { php -r '$d=json_decode((string)file_get_contents($argv[1]),true);foreach(explode(".",$argv[2]) as $k){if($k==="#"){$d=is_array($d)?count($d):-1;continue;}$d=(is_array($d)&&array_key_exists($k,$d))?$d[$k]:null;}echo is_bool($d)?($d?"true":"false"):(is_null($d)?"null":(is_array($d)?json_encode($d):$d));' "$BODY" "$1"; }
login() { # la connexion renouvelle le jeton CSRF : on le relit ensuite, comme le front
  COOKIE=""; CSRF=""; req GET /api/session; req POST /api/login "{\"identifier\":\"$1\",\"password\":\"$P\"}"; local c=$CODE; req GET /api/session; CODE=$c; }

echo "=== Lot 0.1b-8B : journal du joueur, notifications, rapport de retour ($(hostname))"
CUT=$(sql "SELECT value FROM game_settings WHERE name='journal_cutoff'")
check "date de coupure du journal posee (cli_journal.php cutoff)" oui "$(yn test -n "$CUT")"
HQ1=$($HELP create zz_test_hq1 admin 'Phrase-Test-Staff-Un-4812' 0 | sed -n 's/^ID=//p')
HQ2=$($HELP create zz_test_hq2 founder 'Phrase-Test-Staff-Deux-7391' 0 | sed -n 's/^ID=//p')
check "membres du HQ de test crees (pour les pannes)" oui "$(yn test -n "$HQ1" -a -n "$HQ2")"

# ===================================================== 1. Extraction : un fait par inscription, meme cle que le registre
U1=$(mkuser zz_test_j1); setup_ext $U1 95 1800
R=$($SCLI state $U1)
check "95 s : 3 en attente, rien inscrit, aucun fait" "3/0/0" "$(fld "$R" pending)/$(ledger_ext $U1)/$(ev $U1 extraction)"
$SCLI settle $U1 >/dev/null
check "reglage : 3 inscrits, UN fait de 3, meme cle que l'ecriture du registre" "3/1/3/0" "$(ledger_ext $U1)/$(ev $U1 extraction)/$(facts_ext $U1)/$(keys_match $U1)"
check "cle du fait : ext:<joueur>:<debut de fenetre> (au moins 8 caracteres)" oui "$(yn test "$(sql "SELECT dedupe_key REGEXP '^ext:$U1:[0-9]+\$' AND CHAR_LENGTH(dedupe_key) >= 8 FROM game_events WHERE user_id=$U1 AND type='extraction'")" = 1)"
$SCLI settle $U1 >/dev/null; $SCLI state $U1 >/dev/null
check "relectures sans extraction due : aucun nouveau fait" 1 "$(ev $U1 extraction)"
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 700 SECOND WHERE user_id=$U1"
$SCLI state $U1 >/dev/null
check "bloc du (700 s) inscrit par une simple lecture : un fait de 23" "26/2/26/0" "$(ledger_ext $U1)/$(ev $U1 extraction)/$(facts_ext $U1)/$(keys_match $U1)"
K=$(sql "SELECT dedupe_key FROM game_events WHERE user_id=$U1 AND type='extraction' ORDER BY id LIMIT 1")
gphp "App\\Game\\Journal::fact($U1, 'extraction', '$K', time(), [999]); App\\Game\\Journal::fact($U1, 'extraction', '$K', time(), [999]);" >/dev/null
check "rejouer le meme fait (meme cle) : ignore, montant d'origine conserve" "2/26/0" "$(ev $U1 extraction)/$(facts_ext $U1)/$(keys_match $U1)"
check "aucune notification pour une extraction" 0 "$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$U1")"

# ===================================================== 2. Relais repare : a l'instant exact de la fin de reparation
U2=$(mkuser zz_test_j2)
sql "UPDATE stations SET relay_state='repairing', repair_started_at=UTC_TIMESTAMP() - INTERVAL 300 SECOND, repair_ready_at=UTC_TIMESTAMP() - INTERVAL 120 SECOND WHERE user_id=$U2"
READY=$(sql "SELECT UNIX_TIMESTAMP(repair_ready_at) FROM stations WHERE user_id=$U2")
$SCLI state $U2 >/dev/null; $SCLI state $U2 >/dev/null
check "relais repare : un fait date de la fin EXACTE de reparation (pas de la lecture)" "1/$READY" "$(ev $U2 relay_repaired)/$(sql "SELECT UNIX_TIMESTAMP(occurred_at) FROM game_events WHERE user_id=$U2 AND type='relay_repaired'")"
check "relais repare : une notification informative, meme date" "1/$READY" "$(nt $U2 relay_repaired info)/$(sql "SELECT UNIX_TIMESTAMP(created_at) FROM notifications WHERE user_id=$U2")"

# ===================================================== 3. Stock plein : cle tiree de la periode de veille
U3=$(mkuser zz_test_j3)
$LCLI apply $U3 160 adjustment "zz-test-fill-$U3" >/dev/null
setup_ext $U3 0 1800
$SCLI state $U3 >/dev/null; $SCLI state $U3 >/dev/null
PID=$(sql "SELECT id FROM station_pauses WHERE user_id=$U3 ORDER BY id LIMIT 1")
check "stock plein : periode de veille ouverte, UN fait et UNE notification informative (capacite 200)" "oui/1/1/200" \
  "$(yn test -n "$PID")/$(ev $U3 storage_full)/$(nt $U3 storage_full info)/$(sql "SELECT p1 FROM notifications WHERE user_id=$U3")"
check "cle : pause:<id de la periode>, pas l'heure de la lecture" "pause:$PID" "$(sql "SELECT dedupe_key FROM game_events WHERE user_id=$U3 AND type='storage_full'")"

# ===================================================== 4. Panne approuvee activee : fait et notification critique
U4=$(mkuser zz_test_j4); setup_ext $U4 0 0
sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at)
     VALUES ($U4, 30, 'zz-test-journal', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP())"
FID=$(sql "SELECT id FROM station_faults WHERE user_id=$U4")
$SCLI state $U4 >/dev/null
FF=$(sql "SELECT UNIX_TIMESTAMP(fault_from) FROM station_faults WHERE id=$FID")
check "panne activee : fait (id, 30 min) et notification critique (30)" "1/$FID/30/1/30" \
  "$(ev $U4 fault_started)/$(sql "SELECT v1 FROM game_events WHERE user_id=$U4 AND type='fault_started'")/$(sql "SELECT v2 FROM game_events WHERE user_id=$U4 AND type='fault_started'")/$(nt $U4 fault_started critical)/$(sql "SELECT p1 FROM notifications WHERE user_id=$U4 AND kind='fault_started'")"
sleep 2; $SCLI state $U4 >/dev/null
check "batterie vide, extracteur lance : delestage notifie (important), date du debut exact du delestage" "1/$FF" \
  "$(nt $U4 shed important)/$(sql "SELECT UNIX_TIMESTAMP(created_at) FROM notifications WHERE user_id=$U4 AND kind='shed'")"
$SCLI state $U4 >/dev/null
check "relecture pendant la panne : rien en double" "1/1" "$(nt $U4 shed important)/$(nt $U4 fault_started critical)"

# ===================================================== 5. Fin de panne : minutes EXACTES de delestage
fault_done() { # joueur debut_il_y_a_s duree_min batterie_depart -> panne deja activee (comme si le jeu l'avait activee)
  sql "UPDATE stations SET battery_at = UTC_TIMESTAMP() - INTERVAL $2 SECOND WHERE user_id=$1"
  sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at, fault_from, fault_until, start_battery)
       VALUES ($1, $3, 'zz-test-journal', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP() - INTERVAL $2 SECOND,
               UTC_TIMESTAMP() - INTERVAL $2 SECOND, UTC_TIMESTAMP() - INTERVAL $2 SECOND + INTERVAL $3 MINUTE, $4)"
}
U5=$(mkuser zz_test_j5); setup_ext $U5 0 0; fault_done $U5 2400 30 0
F5=$(sql "SELECT id FROM station_faults WHERE user_id=$U5"); FU5=$(sql "SELECT UNIX_TIMESTAMP(fault_until) FROM station_faults WHERE id=$F5"); FF5=$(sql "SELECT UNIX_TIMESTAMP(fault_from) FROM station_faults WHERE id=$F5")
$SCLI state $U5 >/dev/null; $SCLI state $U5 >/dev/null
check "panne terminee, batterie vide au depart : fin de panne datee de sa fin exacte" "1/$FU5/done" "$(ev $U5 fault_ended)/$(sql "SELECT UNIX_TIMESTAMP(occurred_at) FROM game_events WHERE user_id=$U5 AND type='fault_ended'")/$(sql "SELECT status FROM station_faults WHERE id=$F5")"
check "delestage : 30 minutes exactes (1800 s) sur une panne de 30 min, batterie vide" "1/30/1800" "$(ev $U5 shed)/$(sql "SELECT v1 FROM game_events WHERE user_id=$U5 AND type='shed'")/$(sql "SELECT v2 FROM game_events WHERE user_id=$U5 AND type='shed'")"
check "notifications : delestage (important, date du debut) et fin de panne (important, 30 min)" "1/$FF5/1/30" \
  "$(nt $U5 shed important)/$(sql "SELECT UNIX_TIMESTAMP(created_at) FROM notifications WHERE user_id=$U5 AND kind='shed'")/$(nt $U5 fault_ended important)/$(sql "SELECT p1 FROM notifications WHERE user_id=$U5 AND kind='fault_ended'")"
U6=$(mkuser zz_test_j6); setup_ext $U6 0 600; fault_done $U6 2400 30 600
$SCLI state $U6 >/dev/null
check "panne de 30 min, batterie a 10 UE : aucun delestage de l'extracteur (feuille d'economie), fin de panne a 0 min" "1/0/0/0" \
  "$(ev $U6 fault_ended)/$(sql "SELECT v2 FROM game_events WHERE user_id=$U6 AND type='fault_ended'")/$(ev $U6 shed)/$(nt $U6 shed important)"

# ===================================================== 6. Journal jamais bloquant ; attente de verrou relancee
OUT=$(gphp "App\\Core\\Db::pdo()->beginTransaction(); App\\Game\\Journal::fact($U1, 'extraction', 'zz-test-erreur', -5, [1]); App\\Game\\Journal::notify($U1, 'inconnu', 'zz-test-x', time()); App\\Core\\Db::exec('UPDATE stations SET battery = battery WHERE user_id = $U1'); App\\Core\\Db::pdo()->commit(); echo 'SUITE-OK';")
check "ecriture du journal en erreur (date invalide, type inconnu) : avalee, la transaction continue" "oui/0" "$(yn grep -q 'SUITE-OK' <<<"$OUT")/$(sql "SELECT COUNT(*) FROM game_events WHERE dedupe_key='zz-test-erreur'")"
( $M -e "START TRANSACTION; INSERT INTO game_events (user_id, type, dedupe_key, occurred_at) VALUES ($U1, 'extraction', 'zz-test-verrou', UTC_TIMESTAMP()); SELECT SLEEP(6); ROLLBACK;" >/dev/null 2>&1 & )
sleep 1
OUT=$(gphp "App\\Core\\Db::exec('SET SESSION innodb_lock_wait_timeout = 1'); try { App\\Game\\Journal::fact($U1, 'extraction', 'zz-test-verrou', time(), [1]); echo 'AVALEE'; } catch (PDOException \$e) { echo 'RELANCEE-' . \$e->errorInfo[1]; }")
check "attente de verrou (1205) : relancee a l'appelant (MariaDB a annule sa transaction)" "RELANCEE-1205" "$OUT"
sleep 6

# ===================================================== 7. Parametres : on ecarte d'abord les valeurs invalides, puis on coupe a 4
check "valeurs : invalides ecartees AVANT de couper (positifs / signes)" '[1,2,4,5]/[1,2,-3,4]' \
  "$(gphp 'echo json_encode(App\Game\Journal::cleanValues([1, "x", 2, -3, 4, 5], true));')/$(gphp 'echo json_encode(App\Game\Journal::cleanValues([1, "x", 2, -3, 4, 5], false));')"

# ===================================================== 8. Rapport de retour (HTTP)
U7=$(mkuser zz_test_j7); setup_ext $U7 95 1800
login zz_test_j7
check "connexion du joueur de test" 200 "$CODE"
req GET /api/report
check "compte cree a l'instant : pas de rapport (absence < 5 min), borne renvoyee" "200/null/oui" "$CODE/$(jv report)/$(yn test "$(jv until)" -gt 0)"
# Absence simulee : un acquittement precedent date de 2 h (independant de la date de coupure, posee juste avant le test)
sql "UPDATE users SET created_at = UTC_TIMESTAMP() - INTERVAL 3 HOUR WHERE id=$U7"
sql "INSERT INTO notification_prefs (user_id, report_ack_at) VALUES ($U7, UTC_TIMESTAMP() - INTERVAL 2 HOUR)"
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 125 SECOND WHERE user_id=$U7"
req GET /api/report
UNTIL=$(jv until)
# 7 = 3 inscrits par le premier appel du rapport (l'attente est inscrite avant le calcul) + 4 dus depuis (125 s)
check "absence de 2 h : rapport ; metal 7 (extraction en attente INSCRITE avant le calcul) = registre = faits" "200/7/7/7/0" \
  "$CODE/$(jv report.metal)/$(ledger_ext $U7)/$(facts_ext $U7)/$(keys_match $U7)"
check "rapport : duree d'absence depuis le dernier acquittement (2 h)" oui "$(yn test "$(jv report.away_seconds)" -ge 7200 -a "$(jv report.away_seconds)" -le 7260)"
req POST /api/report/ack "{\"until\":$((UNTIL + 3600))}"
check "acquittement d'une borne future : refuse (422 invalid_value)" "422/invalid_value" "$CODE/$(jv error)"
req POST /api/report/ack '{"until":"abc"}'
check "acquittement non entier : refuse (422)" 422 "$CODE"
req POST /api/report/ack "{\"until\":$(( $(sql "SELECT UNIX_TIMESTAMP(created_at) FROM users WHERE id=$U7") - 10 ))}"
check "acquittement anterieur a la creation du compte : refuse (422)" 422 "$CODE"
req POST /api/report/ack "{\"until\":$UNTIL}"
check "acquittement de la borne recue : enregistre" "200/$UNTIL" "$CODE/$(jv acked)"
req POST /api/report/ack "{\"until\":$((UNTIL - 600))}"
check "acquittement plus ancien : accepte mais ne recule jamais" "200/$UNTIL" "$CODE/$(jv acked)"
req GET /api/report
check "juste apres l'acquittement : pas de rapport" "200/null" "$CODE/$(jv report)"
U8=$(mkuser zz_test_j8)
sql "UPDATE users SET created_at = UTC_TIMESTAMP() - INTERVAL 4 HOUR WHERE id=$U8"
sql "INSERT INTO notification_prefs (user_id, report_ack_at) VALUES ($U8, UTC_TIMESTAMP() - INTERVAL 3 HOUR)"
login zz_test_j8; req GET /api/report
check "longue absence mais rien de notable : pas de rapport (il n'invente rien)" "200/null" "$CODE/$(jv report)"

# ===================================================== 9. Masquer les informatives et acquitter : jamais l'un sur l'autre
login zz_test_j7
req POST /api/inbox/prefs '{"mute_info":true}'
check "masquer les informatives : n'efface pas l'acquittement" "200/true/$UNTIL" "$CODE/$(jv mute_info)/$(sql "SELECT UNIX_TIMESTAMP(report_ack_at) FROM notification_prefs WHERE user_id=$U7")"
sql "UPDATE notification_prefs SET report_ack_at = report_ack_at - INTERVAL 1 HOUR WHERE user_id=$U7"
A1=$(sql "SELECT UNIX_TIMESTAMP(report_ack_at) FROM notification_prefs WHERE user_id=$U7")
req POST /api/report/ack "{\"until\":$UNTIL}"
check "acquitter : ne touche pas au reglage de masquage" "200/1/$UNTIL" "$CODE/$(sql "SELECT mute_info FROM notification_prefs WHERE user_id=$U7")/$(sql "SELECT UNIX_TIMESTAMP(report_ack_at) FROM notification_prefs WHERE user_id=$U7")"
req POST /api/inbox/prefs '{"mute_info":false}'
check "demasquer : acquittement toujours intact" "200/0/$UNTIL" "$CODE/$(sql "SELECT mute_info FROM notification_prefs WHERE user_id=$U7")/$(sql "SELECT UNIX_TIMESTAMP(report_ack_at) FROM notification_prefs WHERE user_id=$U7")"
req POST /api/inbox/prefs '{"mute_info":"oui"}'
check "reglage non booleen : refuse (422)" 422 "$CODE"

# ===================================================== 10. Inbox (HTTP)
mkn() { sql "INSERT INTO notifications (user_id, kind, priority, dedupe_key, p1, created_at) VALUES ($1, '$2', '$3', '$4', $5, UTC_TIMESTAMP() - INTERVAL $6 SECOND)"; }
mkn $U7 relay_repaired info zz-n1 0 500; mkn $U7 storage_full info zz-n2 200 400; mkn $U7 fault_started critical zz-n3 30 300
mkn $U7 shed important zz-n4 0 200; mkn $U7 fault_ended important zz-n5 12 100
OTHER=$(sql "SELECT id FROM notifications WHERE user_id=$U4 AND kind='fault_started'")
req GET /api/inbox
check "liste : 5 notifications, 5 non lues, la plus recente d'abord, 4 parametres entiers" "200/5/5/fault_ended/[12,0,0,0]" "$CODE/$(jv 'items.#')/$(jv unread)/$(jv items.0.kind)/$(jv items.0.params)"
check "liste : max_id = plus grand identifiant du joueur (la borne de « tout marquer lu »)" "oui" "$(yn test "$(jv max_id)" = "$(sql "SELECT MAX(id) FROM notifications WHERE user_id=$U7")")"
check "chaque element : identifiant, type, priorite, date, lu ; aucun texte venant du serveur" "oui/non" \
  "$(yn grep -q '"priority":"important"' $BODY)/$(yn grep -q -i -E '"(text|message|title|body)"' $BODY)"
N3=$(sql "SELECT id FROM notifications WHERE user_id=$U7 AND dedupe_key='zz-n3'")
req POST /api/inbox/read "{\"ids\":[$N3, $OTHER]}"
check "marquer lu : sa notification oui, celle d'un autre joueur non" "200/1/4/NULL" "$CODE/$(jv marked)/$(jv unread)/$(sql "SELECT IFNULL(read_at,'NULL') FROM notifications WHERE id=$OTHER")"
req POST /api/inbox/read '{"ids":["1"]}'; C1=$CODE
req POST /api/inbox/read '{"ids":[]}'; C2=$CODE
req POST /api/inbox/read "{\"ids\":[$(seq -s, 1 51)]}"; C3=$CODE
req POST /api/inbox/read "{\"ids\":[$N3],\"upto\":1}"; C4=$CODE
req POST /api/inbox/read '{}'; C5=$CODE
check "marquer lu : texte, liste vide, plus de 50, les deux formes, rien : refuses (422)" "422/422/422/422/422" "$C1/$C2/$C3/$C4/$C5"
req POST /api/inbox/read '{"all":true}'; D1=$CODE
req POST /api/inbox/read '{"upto":"5"}'; D2=$CODE
req POST /api/inbox/read '{"upto":0}'; D3=$CODE
req POST /api/inbox/read '{"upto":-1}'; D4=$CODE
req POST /api/inbox/read '{"upto":1.5}'; D5=$CODE
req POST /api/inbox/read '{"upto":true}'; D6=$CODE
check "tout marquer lu : l'ancienne forme all, borne texte, 0, negative, decimale, booleenne : refusees (422)" "422/422/422/422/422/422" "$D1/$D2/$D3/$D4/$D5/$D6"
check "ces refus n'ont rien marque (4 non lues comme avant)" "4" "$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$U7 AND read_at IS NULL")"
req POST /api/inbox/prefs '{"mute_info":true}'
check "informatives masquees : critiques et importantes toujours visibles (3), non lues (2)" "3/2/non" "$(jv 'items.#')/$(jv unread)/$(yn grep -q '"priority":"info"' $BODY)"
UPTO=$(jv max_id)
req POST /api/inbox/read "{\"upto\":$UPTO}"
check "tout marquer lu, informatives masquees : seules les visibles sont marquees" "200/2/0/2" "$CODE/$(jv marked)/$(jv unread)/$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$U7 AND priority='info' AND read_at IS NULL")"
req POST /api/inbox/prefs '{"mute_info":false}'
check "demasquer : les informatives reapparaissent, non lues, rien n'a ete supprime" "5/2" "$(jv 'items.#')/$(jv unread)"
for i in $(seq 10 44); do mkn $U7 relay_repaired info "zz-m$i" 0 $((1000 + i)); done
req GET /api/inbox
check "liste limitee a 30 elements (40 notifications en base)" "30/40" "$(jv 'items.#')/$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$U7")"
# --- 0.1b-8C-bis : « tout marquer lu » ne marque QUE jusqu'a la borne de la liste affichee
req GET /api/inbox; M0=$(jv max_id); UNREAD0=$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$U7 AND read_at IS NULL")
mkn $U7 event_failed important zz-tard1 1 0; mkn $U7 shed important zz-tard2 0 99999
check "avant l'arrivee tardive : la liste annonce autant de non lues que la base (37)" "37/37" "$(jv unread)/$UNREAD0"
req POST /api/inbox/read "{\"upto\":$M0}"
check "tout marquer lu jusqu'a la borne : les 37 d'avant, pas les 2 arrivees apres (meme celle datee d'il y a un jour)" "200/37/2/2" \
  "$CODE/$(jv marked)/$(jv unread)/$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$U7 AND dedupe_key IN ('zz-tard1','zz-tard2') AND read_at IS NULL")"
check "la reponse donne la nouvelle borne et affiche l'arrivee tardive en non lue" "oui/oui" \
  "$(yn test "$(jv max_id)" -gt "$M0")/$(yn grep -q '"kind":"event_failed"' $BODY)"
req POST /api/inbox/read "{\"upto\":999999999}"
check "borne tres grande : marque ses propres notifications seulement, jamais celles d'un autre joueur" "200/2/0/NULL" \
  "$CODE/$(jv marked)/$(jv unread)/$(sql "SELECT IFNULL(read_at,'NULL') FROM notifications WHERE id=$OTHER")"

COOKIE=""; CSRF=""; req GET /api/inbox; R1=$CODE; req GET /api/report; R2=$CODE
check "sans session : inbox et rapport refuses (401)" "401/401" "$R1/$R2"

# ===================================================== 11. Purge : faits a 90 jours, notifications a 60 jours
sql "INSERT INTO game_events (user_id, type, dedupe_key, occurred_at) VALUES ($U8, 'relay_repaired', 'zz-vieux', UTC_TIMESTAMP() - INTERVAL 91 DAY), ($U8, 'relay_repaired', 'zz-recent', UTC_TIMESTAMP() - INTERVAL 89 DAY)"
mkn $U8 relay_repaired info zz-vieille 0 $((61 * 86400)); mkn $U8 relay_repaired info zz-recente 0 $((59 * 86400))
gphp 'App\Game\Journal::purge();' >/dev/null
check "purge : fait de 91 jours supprime, 89 jours garde ; notification de 61 jours supprimee, 59 gardee" "0/1/0/1" \
  "$(sql "SELECT COUNT(*) FROM game_events WHERE dedupe_key='zz-vieux'")/$(sql "SELECT COUNT(*) FROM game_events WHERE dedupe_key='zz-recent'")/$(sql "SELECT COUNT(*) FROM notifications WHERE dedupe_key='zz-vieille'")/$(sql "SELECT COUNT(*) FROM notifications WHERE dedupe_key='zz-recente'")"

# ===================================================== 12. Somme des faits = somme du registre
ALL=0; for u in $U1 $U2 $U3 $U4 $U5 $U6 $U7 $U8; do ALL=$((ALL + $(keys_match $u))); done
check "joueurs de test : chaque ecriture d'extraction a son fait (meme cle, meme montant), et inversement" 0 "$ALL"
OUT=$($JCLI verify 2>&1); RC=$?
check "cli_journal.php verify (toute la base depuis la coupure) : conforme" "0/oui" "$RC/$(yn grep -q '^OK ' <<<"$OUT")"
