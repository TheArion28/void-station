#!/bin/bash
# Lot 0.1b-8C : evenement d'instabilite (ouverture, calibration a cible cachee, fermeture, effet sur la batterie, prime de metal).
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -") :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-16.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin ; evenements, journal et registre partent avec eux).
# Le temps est avance en modifiant des dates en base (UTC_TIMESTAMP), jamais l'horloge du serveur. Aucun e-mail n'est envoye.
# SECURITE : ce test n'ouvre JAMAIS d'evenement chez un vrai joueur (l'ouverture automatique du cron est restreinte aux comptes de test).
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
JCLI="runuser -u vs-game -- php $V/app/cli_journal.php"
ECLI="runuser -u vs-game -- php $V/app/cli_event_open.php"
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
sql() { $M -N -e "SET time_zone = '+00:00'; $1"; }
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='015_instability'")" = 1 ] || { echo "migration 015_instability non appliquee - STOP"; exit 1; }
[ -f $V/app/Game/Instability.php ] && grep -q 'Instability::' $V/app/Game/Station.php || { echo "Station.php / Instability.php ne sont pas la version 0.1b-8C - STOP"; exit 1; }
# Le declenchement automatique doit etre desactive en production tant qu'il n'a pas ete decide : sinon ce test pourrait en surprendre
if grep -q '^EVENTS_AUTO=1' $V/config/game/.env; then AUTO_ON=1; else AUTO_ON=0; fi

HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
purge() {
  sql "DELETE FROM station_faults WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%';
       DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM station_pauses WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM station_events WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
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
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), evenements orphelins $(sql "SELECT COUNT(*) FROM station_events WHERE user_id NOT IN (SELECT id FROM users)"), faits orphelins $(sql "SELECT COUNT(*) FROM game_events WHERE user_id NOT IN (SELECT id FROM users)") (attendu : 0, 0, 0)"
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
setup_ext() { # joueur secondes_dues batterie heures_de_marche : relais repare, extracteur lance
  sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR, extractor_active=1,
       extractor_started_at=UTC_TIMESTAMP() - INTERVAL ${4:-3} HOUR, last_extracted_at=UTC_TIMESTAMP() - INTERVAL $2 SECOND,
       battery=$3, battery_at=UTC_TIMESTAMP() WHERE user_id=$1"
}
metal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
setmetal() { # joueur nouveau_solde : ajustement du registre (jamais d'ecriture directe du solde)
  local cur d; cur=$(metal "$1"); d=$(( $2 - cur ))
  [ "$d" -ne 0 ] && $LCLI apply "$1" "$d" adjustment "zz-test-set-$1-$RANDOM$RANDOM" >/dev/null
  return 0
}
evid() { sql "SELECT id FROM station_events WHERE user_id=$1 ORDER BY id DESC LIMIT 1"; }
evcol() { sql "SELECT $2 FROM station_events WHERE id=$(evid $1)"; }
evn() { sql "SELECT COUNT(*) FROM station_events WHERE user_id=$1"; }
fact() { sql "SELECT COUNT(*) FROM game_events WHERE user_id=$1 AND type='$2'"; }
nt() { sql "SELECT COUNT(*) FROM notifications WHERE user_id=$1 AND kind='$2' AND priority='$3'"; }
ledn() { sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1 AND reason='$2'"; }
battery() { sql "SELECT battery FROM stations WHERE user_id=$1"; }
unthrottle() { sql "DELETE FROM rate_limits WHERE bucket LIKE 'game:%'"; }
gphp() { runuser -u vs-game -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","game");define("LOG_CHANNEL","game");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/game/.env");'"$1" 2>&1; }

# --- HTTP (memes helpers que test-15)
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
jv() { php -r '$d=json_decode((string)file_get_contents($argv[1]),true);foreach(explode(".",$argv[2]) as $k){if($k==="#"){$d=is_array($d)?count($d):-1;continue;}$d=(is_array($d)&&array_key_exists($k,$d))?$d[$k]:null;}echo is_bool($d)?($d?"true":"false"):(is_null($d)?"null":(is_array($d)?json_encode($d):$d));' "$BODY" "$1"; }
login() { COOKIE=""; CSRF=""; req GET /api/session; req POST /api/login "{\"identifier\":\"$1\",\"password\":\"$P\"}"; local c=$CODE; req GET /api/session; CODE=$c; }
cal() { req POST /api/event/calibrate "{\"value\":$1}"; }

echo "=== Lot 0.1b-8C : evenement d'instabilite ($(hostname))"
CUT=$(sql "SELECT value FROM game_settings WHERE name='journal_cutoff'")
check "date de coupure du journal posee (cli_journal.php cutoff)" oui "$(yn test -n "$CUT")"
check "reglage : EVENTS_AUTO n'est PAS active (ouverture automatique desactivee par defaut)" "0" "$AUTO_ON"
HQ1=$($HELP create zz_test_hq1 admin 'Phrase-Test-Staff-Un-4812' 0 | sed -n 's/^ID=//p')
HQ2=$($HELP create zz_test_hq2 founder 'Phrase-Test-Staff-Deux-7391' 0 | sed -n 's/^ID=//p')
check "membres du HQ de test crees (pour les pannes)" oui "$(yn test -n "$HQ1" -a -n "$HQ2")"

# ===================================================== 1. Ouverture manuelle, secret de la cible
U1=$(mkuser zz_test_e1)
OUT=$($ECLI zz_test_e1); RC=$?
check "ouverture manuelle (cli_event_open.php) : code 0, evenement ouvert" "0/oui" "$RC/$(yn grep -q '^OK ouvert' <<<"$OUT")"
check "la commande n'imprime jamais la cible" non "$(yn grep -q -i -E 'cible|target' <<<"$OUT")"
check "un evenement, origine manuelle, 24 h exactes (86400 s), ouvert, cible entre 1 et 7" "1/manual/86400/open/oui" \
  "$(evn $U1)/$(evcol $U1 origin)/$(evcol $U1 'UNIX_TIMESTAMP(expires_at) - UNIX_TIMESTAMP(opened_at)')/$(evcol $U1 status)/$(yn test "$(evcol $U1 target)" -ge 1 -a "$(evcol $U1 target)" -le 7)"
check "journal : un fait « event_opened », une notification IMPORTANTE (24 h)" "1/1/24" \
  "$(fact $U1 event_opened)/$(nt $U1 event_opened important)/$(sql "SELECT p1 FROM notifications WHERE user_id=$U1 AND kind='event_opened'")"
check "cle du fait : event:<id>:open" "event:$(evid $U1):open" "$(sql "SELECT dedupe_key FROM game_events WHERE user_id=$U1 AND type='event_opened'")"
OUT=$($ECLI zz_test_e1); RC=$?
check "second evenement refuse tant que le premier est ouvert (code 1, event_active)" "1/oui/1" "$RC/$(yn grep -q 'REFUS event_active' <<<"$OUT")/$(evn $U1)"
check "pseudo inconnu : refus (code 1) ; pseudo mal forme : erreur d'usage (code 2)" "1/2" "$($ECLI zz_test_inconnu >/dev/null 2>&1; echo $?)/$($ECLI 'a b;c' >/dev/null 2>&1; echo $?)"
login zz_test_e1
check "connexion du joueur de test" 200 "$CODE"
req GET /api/event
check "GET /api/event : evenement ouvert, 3 essais, 0 utilise, 5 de cout, plage 1 a 7" "200/open/3/0/5/1/7/true" \
  "$CODE/$(jv event.status)/$(jv event.attempts_max)/$(jv event.attempts_used)/$(jv event.attempt_cost)/$(jv event.range_min)/$(jv event.range_max)/$(jv ok)"
check "la CIBLE n'est jamais envoyee avant la fin (null) ; aucun mot « target » avec une valeur" "null/0" "$(jv event.target)/$(grep -c -E '"target":[0-9]' $BODY)"
check "echeance : de l'ordre de 24 h" oui "$(yn test "$(jv event.ends_in)" -gt 86300 -a "$(jv event.ends_in)" -le 86400)"
req GET /api/station
check "etat de la station : resume de l'evenement (ouvert), sans aucune cible" "200/true/0" "$CODE/$(jv event.open)/$(grep -c -i 'target' $BODY)"

# ===================================================== 2. Valeurs invalides et absence d'evenement : rien n'est debite
M0=$(metal $U1)
bad() { req POST /api/event/calibrate "$1"; printf '%s/%s ' "$CODE" "$(jv error)"; }
BADS=$(bad '{"value":"3"}'; bad '{"value":3.5}'; bad '{"value":3.0}'; bad '{"value":0}'; bad '{"value":8}'; bad '{"value":-1}'; bad '{"value":true}'; bad '{"value":null}'; bad '{}'; bad '{"value":[3]}'; bad '{"value":"3abc"}'; bad '{"value":99999999999999999999}')
check "valeur invalide (texte, decimal, 0, 8, negatif, booleen, null, absente, liste, trop grande) : 422 invalid_value x12" \
  "$(printf '422/invalid_value %.0s' $(seq 1 12))" "$BADS"
check "valeurs invalides : rien de debite, aucun essai compte, aucune ecriture, aucun fait" "$M0/0/0/0" "$(metal $U1)/$(evcol $U1 attempts)/$(ledn $U1 calibration)/$(fact $U1 calibration)"
U2=$(mkuser zz_test_e2); login zz_test_e2
cal 3
check "aucun evenement : 409 no_event, rien de debite" "409/no_event/40/0" "$CODE/$(jv error)/$(metal $U2)/$(ledn $U2 calibration)"
req GET /api/event
check "aucun evenement : GET /api/event renvoie null" "200/null" "$CODE/$(jv event)"

# ===================================================== 3. Les 7 cibles : la dichotomie reussit toujours en 3 essais au plus
U3=$(mkuser zz_test_e3); setmetal $U3 100; login zz_test_e3
for t in 1 2 3 4 5 6 7; do
  unthrottle
  $ECLI zz_test_e3 >/dev/null
  EID=$(evid $U3); sql "UPDATE station_events SET target=$t WHERE id=$EID"
  sql "UPDATE stations SET battery=300, battery_at=UTC_TIMESTAMP() WHERE user_id=$U3"
  B0=$(metal $U3); lo=1; hi=7; n=0; hints=""; okh=oui; res=""
  while [ $n -lt 3 ]; do
    g=$(( (lo + hi) / 2 )); n=$((n+1)); cal $g
    h=$(jv calibration.hint); hints="$hints$h "
    if [ $g -lt $t ]; then e=low; elif [ $g -gt $t ]; then e=high; else e=ok; fi
    [ "$h" = "$e" ] || okh=non
    res=$(jv event.status)
    [ "$h" = ok ] && break
    if [ "$h" = low ]; then lo=$((g+1)); else hi=$((g-1)); fi
  done
  check "cible $t : indices exacts ($hints), reussite en $n essai(s) au plus 3" "oui/succeeded/oui" "$okh/$res/$(yn test $n -le 3)"
  check "cible $t : debit de 5 par essai, prime +10 : solde $B0 -> $((B0 - 5*n + 10))" "$((B0 - 5*n + 10))" "$(metal $U3)"
  check "cible $t : batterie PLEINE (1800), effet applique, cible revelee seulement apres la fin ($t)" "1800/oui/$t" \
    "$(battery $U3)/$(yn test -n "$(evcol $U3 effect_applied_at | grep -v NULL)")/$(jv event.target)"
done
check "7 evenements reussis ; 21 essais au plus ; chaque essai a UNE ecriture de registre et UN fait" "7/oui" \
  "$(sql "SELECT COUNT(*) FROM station_events WHERE user_id=$U3 AND status='succeeded'")/$(yn test "$(ledn $U3 calibration)" -le 21 -a "$(ledn $U3 calibration)" = "$(fact $U3 calibration)")"
check "7 primes inscrites au registre (event_bonus), une par evenement, et 7 faits d'effet" "7/7" "$(ledn $U3 event_bonus)/$(fact $U3 event_effect)"
check "essai sur un evenement termine avec succes : 409 event_closed, rien de debite" "409/event_closed/$(metal $U3)" "$(cal 4; echo $CODE)/$(jv error)/$(metal $U3)"

# ===================================================== 4. Echec par essais epuises : batterie videe
U4=$(mkuser zz_test_e4); login zz_test_e4; $ECLI zz_test_e4 >/dev/null
EID=$(evid $U4); sql "UPDATE station_events SET target=7 WHERE id=$EID; UPDATE stations SET battery=1200, battery_at=UTC_TIMESTAMP() WHERE user_id=$U4"
cal 1; H1=$(jv calibration.hint); cal 1; H2=$(jv calibration.hint)
check "deux essais ratees : indices « low », evenement toujours ouvert, 30 de metal, batterie intacte" "low/low/open/30/1200" "$H1/$H2/$(jv event.status)/$(metal $U4)/$(battery $U4)"
cal 2
check "3e essai rate : evenement ECHEC (essais epuises), debit total 15, batterie VIDEE dans le meme appel" "200/failed/attempts/25/0" "$CODE/$(jv event.status)/$(jv event.outcome)/$(metal $U4)/$(battery $U4)"
check "reponse du 3e essai : indice « low », stock affiche 25, batterie affichee 0, cible revelee (7)" "low/25/0/7" "$(jv calibration.hint)/$(jv station.metal)/$(jv station.energy.battery.stored)/$(jv event.target)"
check "journal : 3 calibrations, 1 echec (important), 1 effet ; PAS de prime" "3/1/1/1/0" "$(fact $U4 calibration)/$(fact $U4 event_failed)/$(nt $U4 event_failed important)/$(fact $U4 event_effect)/$(ledn $U4 event_bonus)"
cal 3
check "4e essai : 409 attempts_exhausted, rien de debite" "409/attempts_exhausted/25" "$CODE/$(jv error)/$(metal $U4)"
req GET /api/event
check "GET /api/event apres la fin (moins d'une heure) : resultat visible, 3 essais, cible 7" "failed/3/7" "$(jv event.status)/$(jv event.attempts_used)/$(jv event.target)"
check "essais visibles avec indices recalcules par le serveur (1 low, 1 low, 2 low)" '[{"value":1,"hint":"low"},{"value":1,"hint":"low"},{"value":2,"hint":"low"}]' "$(jv event.tries)"

# ===================================================== 5. Solde insuffisant : tout est annule
U5=$(mkuser zz_test_e5); setmetal $U5 4; login zz_test_e5; $ECLI zz_test_e5 >/dev/null
cal 4
check "4 de metal : essai refuse (409 insufficient_funds)" "409/insufficient_funds" "$CODE/$(jv error)"
check "solde insuffisant : rien d'inscrit (solde 4, 0 essai, 0 ecriture, 0 fait), evenement toujours ouvert" "4/0/0/0/open" \
  "$(metal $U5)/$(evcol $U5 attempts)/$(ledn $U5 calibration)/$(fact $U5 calibration)/$(evcol $U5 status)"
setmetal $U5 9; sql "UPDATE station_events SET target=4 WHERE user_id=$U5"
cal 4
check "9 de metal : l'essai passe, solde 9 - 5 + 10 de prime = 14" "200/ok/14" "$CODE/$(jv calibration.hint)/$(metal $U5)"

# ===================================================== 6. Prime plafonnee a la place restante
U6=$(mkuser zz_test_e6); setmetal $U6 198; login zz_test_e6; $ECLI zz_test_e6 >/dev/null
sql "UPDATE station_events SET target=4 WHERE user_id=$U6"; cal 4
check "198 de metal (capacite 200) : essai -5 = 193, prime plafonnee a 7 (registre et fait) -> 200 exactement" "200/7/7" "$(metal $U6)/$(sql "SELECT delta FROM ledger_entries WHERE user_id=$U6 AND reason='event_bonus'")/$(sql "SELECT v3 FROM game_events WHERE user_id=$U6 AND type='event_effect'")"
check "la cle de la prime est evbonus:<evenement> (au moins 8 caracteres)" "evbonus:$(evid $U6)" "$(sql "SELECT idem_key FROM ledger_entries WHERE user_id=$U6 AND reason='event_bonus'")"
check "cles de calibration : calib:<evenement>:<n>" "calib:$(evid $U6):1" "$(sql "SELECT idem_key FROM ledger_entries WHERE user_id=$U6 AND reason='calibration'")"

# ===================================================== 7. Delai depasse : visible a la lecture, date de l'expiration exacte
U7=$(mkuser zz_test_e7); login zz_test_e7; $ECLI zz_test_e7 >/dev/null
sql "UPDATE station_events SET opened_at = UTC_TIMESTAMP() - INTERVAL 1450 MINUTE, expires_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE user_id=$U7; UPDATE stations SET battery=1200, battery_at=UTC_TIMESTAMP() WHERE user_id=$U7"
EXP=$(evcol $U7 'UNIX_TIMESTAMP(expires_at)')
req GET /api/event
check "delai depasse, lu AVANT le cron : evenement echec (timeout), 0 s restantes" "failed/timeout/0" "$(jv event.status)/$(jv event.outcome)/$(jv event.ends_in)"
check "echec par delai : date de fermeture = expiration exacte, pas l'heure de la lecture" "$EXP" "$(evcol $U7 'UNIX_TIMESTAMP(closed_at)')"
check "fait et notification (important, code 2 = delai) dates de l'expiration exacte" "1/$EXP/1/$EXP/2" \
  "$(fact $U7 event_failed)/$(sql "SELECT UNIX_TIMESTAMP(occurred_at) FROM game_events WHERE user_id=$U7 AND type='event_failed'")/$(nt $U7 event_failed important)/$(sql "SELECT UNIX_TIMESTAMP(created_at) FROM notifications WHERE user_id=$U7 AND kind='event_failed'")/$(sql "SELECT p1 FROM notifications WHERE user_id=$U7 AND kind='event_failed'")"
check "effet de l'echec : batterie videe, appliquee une seule fois" "0/1" "$(battery $U7)/$(fact $U7 event_effect)"
req GET /api/event; req GET /api/station
check "relectures : rien en double (1 fait de fin, 1 effet)" "1/1" "$(fact $U7 event_failed)/$(fact $U7 event_effect)"
cal 4
check "essai apres le delai : 409 event_closed, rien de debite" "409/event_closed/40" "$CODE/$(jv error)/$(metal $U7)"

# ===================================================== 8. Le cron ferme l'evenement d'un joueur qui ne se connecte pas
U8=$(mkuser zz_test_e8); $ECLI zz_test_e8 >/dev/null
sql "UPDATE station_events SET opened_at = UTC_TIMESTAMP() - INTERVAL 1450 MINUTE, expires_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE user_id=$U8; UPDATE stations SET battery=1200, battery_at=UTC_TIMESTAMP() WHERE user_id=$U8"
OUT=$(gphp 'echo json_encode(App\Game\Instability::cron(false));')
check "cron : ferme l'evenement expire sans que le joueur se connecte" "failed/timeout/0/1" "$(evcol $U8 status)/$(evcol $U8 outcome)/$(battery $U8)/$(fact $U8 event_failed)"
OUT2=$(gphp 'echo json_encode(App\Game\Instability::cron(false));'); gphp 'App\Game\Instability::cron(false);' >/dev/null
check "cron rejoue : rien de plus (1 fait de fin, 1 effet)" "1/1" "$(fact $U8 event_failed)/$(fact $U8 event_effect)"

# ===================================================== 9. Pendant une panne : l'effet attend, puis s'applique UNE fois
U9=$(mkuser zz_test_e9); setmetal $U9 60
sql "UPDATE stations SET battery=600, battery_at=UTC_TIMESTAMP() - INTERVAL 60 SECOND WHERE user_id=$U9"
sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at, fault_from, fault_until, start_battery)
     VALUES ($U9, 30, 'zz-test-event', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP() - INTERVAL 60 SECOND,
             UTC_TIMESTAMP() - INTERVAL 60 SECOND, UTC_TIMESTAMP() + INTERVAL 29 MINUTE, 600)"
FID9=$(sql "SELECT id FROM station_faults WHERE user_id=$U9")
$ECLI zz_test_e9 >/dev/null; sql "UPDATE station_events SET target=3 WHERE user_id=$U9"
login zz_test_e9; cal 3
check "panne en cours : l'essai reussit et se debite (60 - 5 = 55), evenement reussi" "200/ok/succeeded/55" "$CODE/$(jv calibration.hint)/$(jv event.status)/$(metal $U9)"
check "panne en cours : EFFET EN ATTENTE (non applique), pas de prime, batterie non pleine" "oui/oui/0/0" \
  "$(yn test "$(jv event.effect_pending)" = true)/$(yn test "$(evcol $U9 effect_applied_at)" = NULL)/$(ledn $U9 event_bonus)/$(fact $U9 event_effect)"
check "la batterie n'a pas ete reglee (reste sous 1800)" oui "$(yn test "$(jv station.energy.battery.stored)" -lt 1800)"
req GET /api/station
check "etat de la station pendant la panne : effet en attente, evenement plus ouvert" "true/false" "$(jv event.effect_pending)/$(jv event.open)"
cal 3
check "pendant l'attente de l'effet : un nouvel essai est refuse (event_closed)" "409/event_closed" "$CODE/$(jv error)"
OUT=$($ECLI zz_test_e9)
check "pendant l'attente de l'effet : pas d'ouverture d'un autre evenement (event_active)" "oui" "$(yn grep -q 'REFUS event_active' <<<"$OUT")"
sql "UPDATE station_faults SET fault_from = UTC_TIMESTAMP() - INTERVAL 31 MINUTE, fault_until = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$FID9; UPDATE stations SET battery_at = UTC_TIMESTAMP() - INTERVAL 31 MINUTE WHERE user_id=$U9"
req GET /api/station; req GET /api/station; req GET /api/event
check "panne finie : l'effet s'applique UNE fois (batterie pleine, prime +10 : 65, un fait)" "1800/65/1/1/oui" "$(battery $U9)/$(metal $U9)/$(ledn $U9 event_bonus)/$(fact $U9 event_effect)/$(yn test -n "$(evcol $U9 effect_applied_at | grep -v NULL)")"
check "panne finie : plus d'effet en attente" "false" "$(jv event.effect_pending)"

# ===================================================== 10. Ouverture automatique : regles
mkauto() { local u; u=$(mkuser "$1"); setup_ext $u 0 1800 "$2"; echo $u; }
A1=$(mkauto zz_test_a1 3); OUT=$($SCLI event_open $A1 auto)
check "auto : extracteur lance depuis 3 h, hors panne, aucun evenement : OUVERT (origine auto)" "1/auto/open" "$(evn $A1)/$(evcol $A1 origin)/$(evcol $A1 status)"
check "auto : un second est refuse tant que le premier est ouvert" "ERR event_active" "$($SCLI event_open $A1 auto)"
A2=$(mkauto zz_test_a2 1)
check "auto : extracteur lance depuis 1 h seulement (< 2 h) : refuse" "ERR event_not_eligible/0" "$($SCLI event_open $A2 auto)/$(evn $A2)"
A3=$(mkuser zz_test_a3)
check "auto : extracteur a l'arret : refuse" "ERR event_not_eligible/0" "$($SCLI event_open $A3 auto)/$(evn $A3)"
A4=$(mkauto zz_test_a4 3)
sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at, fault_from, fault_until, start_battery)
     VALUES ($A4, 30, 'zz-test-event', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP() - INTERVAL 60 SECOND,
             UTC_TIMESTAMP() - INTERVAL 60 SECOND, UTC_TIMESTAMP() + INTERVAL 29 MINUTE, 1800)"
check "auto : pendant une panne : refuse" "ERR event_not_eligible/0" "$($SCLI event_open $A4 auto)/$(evn $A4)"
A5=$(mkauto zz_test_a5 3)
sql "INSERT INTO station_events (user_id, origin, status, is_open, opened_at, expires_at, closed_at, outcome, effect, effect_applied_at, target)
     VALUES ($A5, 'auto', 'failed', NULL, UTC_TIMESTAMP() - INTERVAL 3 DAY, UTC_TIMESTAMP() - INTERVAL 2 DAY, UTC_TIMESTAMP() - INTERVAL 2 DAY, 'timeout', 'failure', UTC_TIMESTAMP() - INTERVAL 2 DAY, 4)"
check "auto : un evenement ouvert il y a 3 jours (< 7 jours) : refuse (un par semaine)" "ERR event_not_eligible/1" "$($SCLI event_open $A5 auto)/$(evn $A5)"
sql "UPDATE station_events SET opened_at = UTC_TIMESTAMP() - INTERVAL 8 DAY, expires_at = UTC_TIMESTAMP() - INTERVAL 7 DAY, closed_at = UTC_TIMESTAMP() - INTERVAL 7 DAY, effect_applied_at = UTC_TIMESTAMP() - INTERVAL 7 DAY WHERE user_id=$A5"
OUT=$($SCLI event_open $A5 auto)
check "auto : le precedent date de 8 jours (> 7 jours) : OUVERT" "2/open" "$(evn $A5)/$(evcol $A5 status)"
check "manuel : ignore les regles d'eligibilite (extracteur a l'arret) mais pas l'unicite" "1/ERR event_active" "$($SCLI event_open $A3 manual >/dev/null; evn $A3)/$($SCLI event_open $A3 manual)"
check "origine invalide : refusee avant toute ecriture" "ERR invalid_value" "$($SCLI event_open $A3 hq)"
# Cron : le declenchement automatique ne se fait que s'il est active, et ici SEULEMENT pour des comptes de test
A6=$(mkauto zz_test_a6 3)
gphp 'App\Game\Instability::cron(false, 50, ['"$A6"']);' >/dev/null
check "cron, ouverture automatique DESACTIVEE : aucun evenement ouvert" 0 "$(evn $A6)"
OUT=$(gphp 'echo json_encode(App\Game\Instability::cron(true, 50, ['"$A6"']));')
check "cron, ouverture automatique ACTIVEE (limitee au compte de test) : un evenement ouvert" "1/auto" "$(evn $A6)/$(evcol $A6 origin)"
gphp 'App\Game\Instability::cron(true, 50, ['"$A6"']);' >/dev/null
check "cron rejoue : toujours un seul evenement" 1 "$(evn $A6)"
rc_cron=$(runuser -u vs-game -- php $V/app/cron.php >/dev/null 2>&1; echo $?)
check "cron.php (EVENTS_AUTO desactive) : s'execute sans erreur, n'ouvre rien pour un compte eligible" "0/0" "$rc_cron/$(evn $(mkauto zz_test_a7 3))"
gphp 'App\Game\Instability::cron(false);' >/dev/null
check "cron.php : aucun evenement ouvert pour le compte eligible (le declenchement reste manuel)" 0 "$(evn $(sql "SELECT id FROM users WHERE username='zz_test_a7'"))"

# ===================================================== 11. Rapport de retour et inbox : les essais ne sont PAS des resultats
U11=$(mkuser zz_test_e11)
sql "UPDATE users SET created_at = UTC_TIMESTAMP() - INTERVAL 3 HOUR WHERE id=$U11"
sql "INSERT INTO notification_prefs (user_id, report_ack_at) VALUES ($U11, UTC_TIMESTAMP() - INTERVAL 2 HOUR)"
$ECLI zz_test_e11 >/dev/null; sql "UPDATE station_events SET target=4 WHERE user_id=$U11"
login zz_test_e11; cal 2; cal 4
req GET /api/report
check "rapport de retour : 1 evenement ouvert, 1 reussi, 0 rate ; les 2 essais ne comptent pas comme resultats" "200/1/1/0/non" \
  "$CODE/$(jv report.events_opened)/$(jv report.events_succeeded)/$(jv report.events_failed)/$(yn grep -q -i 'calibration' $BODY)"
req GET /api/inbox
check "inbox : « event_opened » important [24] et « event_succeeded » information [2], rien d'autre, aucun texte du serveur" "2/oui/oui/non" \
  "$(jv 'items.#')/$(yn grep -q '"kind":"event_opened","priority":"important"' $BODY)/$(yn grep -q '"kind":"event_succeeded","priority":"info"' $BODY)/$(yn grep -q -i -E '"(text|message|title|body)"' $BODY)"
check "parametres : ouverture [24, 0, 0, 0], reussite [2, 0, 0, 0]" "[24,0,0,0]/[2,0,0,0]" \
  "$(php -r '$d=json_decode(file_get_contents($argv[1]),true);foreach($d["items"] as $i){if($i["kind"]==="event_opened")echo json_encode($i["params"]);}' $BODY)/$(php -r '$d=json_decode(file_get_contents($argv[1]),true);foreach($d["items"] as $i){if($i["kind"]==="event_succeeded")echo json_encode($i["params"]);}' $BODY)"

# ===================================================== 12. Routes : rien pour ouvrir ou resoudre un evenement ; session et CSRF exiges
login zz_test_e11; MB=$(metal $U11); AB=$(evcol $U11 attempts)
req POST /api/event/open '{}'; R1=$CODE
req POST /api/event/resolve '{}'; R2=$CODE
req POST /api/event '{"target":3}'; R3=$CODE
check "aucune route d'ouverture ni de resolution : 404 / 404 / 405 (la route /api/event n'existe qu'en lecture)" "404/404/405" "$R1/$R2/$R3"
check "aucune action possible par ces appels : solde et essais inchanges" "$MB/$AB" "$(metal $U11)/$(evcol $U11 attempts)"
req POST /api/event/calibrate '{"value":3,"target":3,"cost":0,"balance":999,"attempts":0}'
check "evenement deja termine : essai refuse (409 event_closed) ; champs superflus (cout, solde, cible, essais) ignores" "409/event_closed/$MB" "$CODE/$(jv error)/$(metal $U11)"
SAVEC=$COOKIE; SAVET=$CSRF
CSRF=""; req POST /api/event/calibrate '{"value":3}'
check "sans jeton CSRF : refuse (419), rien de debite" "419/$MB" "$CODE/$(metal $U11)"
CSRF=$SAVET; COOKIE=""; req GET /api/event; G1=$CODE; req POST /api/event/calibrate '{"value":3}'; G2=$CODE
check "sans session : GET /api/event refuse (401) ; POST sans session ni jeton CSRF valide refuse (419)" "401/419/$MB" "$G1/$G2/$(metal $U11)"
COOKIE=$SAVEC

# ===================================================== 13. Deux requetes simultanees : serialisees par le verrou de la station
U13=$(mkuser zz_test_e13); login zz_test_e13; $ECLI zz_test_e13 >/dev/null
sql "UPDATE station_events SET target=7 WHERE user_id=$U13"
for v in 1 2; do
  ( curl "${H[@]}" -s -m 20 -o $T/par$v -w '%{http_code}' -X POST -H "Cookie: $COOKIE" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' --data "{\"value\":$v}" http://voidstation.shendow.fr/api/event/calibrate > $T/parc$v ) &
done
wait
check "deux essais simultanes : tous deux acceptes, 2 essais, 10 de metal, valeurs differentes enregistrees" "200200/2/30/oui" \
  "$(cat $T/parc1)$(cat $T/parc2)/$(evcol $U13 attempts)/$(metal $U13)/$(yn test "$(evcol $U13 'try1 <> try2')" = 1)"
check "deux essais simultanes : 2 ecritures de registre (calib:<id>:1 et :2), 2 faits" "2/2" "$(ledn $U13 calibration)/$(fact $U13 calibration)"

# ===================================================== 14. Invariants : solde jamais negatif, registre = portefeuille, journal exact
BAD=$(sql "SELECT COUNT(*) FROM wallets w WHERE w.user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%')
           AND (w.metal < 0 OR w.metal > 200 OR w.metal <> (SELECT COALESCE(SUM(delta),0) FROM ledger_entries l WHERE l.user_id=w.user_id))")
check "aucun solde negatif ni au-dessus de la capacite ; portefeuille = somme du registre (tous les comptes de test)" 0 "$BAD"
CAL=$(sql "SELECT (SELECT COUNT(*) FROM ledger_entries l LEFT JOIN game_events g ON g.user_id=l.user_id AND g.dedupe_key=l.idem_key AND g.type='calibration'
                   WHERE l.reason='calibration' AND l.user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') AND (g.id IS NULL OR g.v4 <> -l.delta))
           + (SELECT COUNT(*) FROM game_events g LEFT JOIN ledger_entries l ON l.user_id=g.user_id AND l.idem_key=g.dedupe_key AND l.reason='calibration'
                   WHERE g.type='calibration' AND g.user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') AND l.id IS NULL)")
check "chaque essai du registre a son fait (meme cle, meme montant), et inversement" 0 "$CAL"
OPENN=$(sql "SELECT COUNT(*) FROM (SELECT user_id FROM station_events WHERE is_open=1 GROUP BY user_id HAVING COUNT(*) > 1) x")
check "jamais deux evenements ouverts pour un meme joueur (toute la base)" 0 "$OPENN"
OUT=$($JCLI verify 2>&1); RC=$?
check "cli_journal.php verify (registre, calibrations, primes, fins d'evenement) : conforme" "0/oui" "$RC/$(yn grep -q '^OK ' <<<"$OUT")"
check "aucun evenement d'un compte de test n'a un effet applique deux fois (effets <= evenements fermes)" 0 \
  "$(sql "SELECT COUNT(*) FROM game_events g WHERE g.type='event_effect' AND g.user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') GROUP BY g.user_id, g.v1 HAVING COUNT(*) > 1" | wc -l)"
