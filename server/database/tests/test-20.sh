#!/bin/bash
# Lot 0.2-3 : premier evenement de guilde, restauration du reacteur (ouverture automatique, objectif fige a l'ouverture d'apres les
# membres actifs des 7 jours, analyses, installation qui consomme le metal, deblocages, echec et nouvel essai).
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -") :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-20.sh)
# Comptes de test : zz_test_* (supprimes a la fin avec leurs guildes, evenements, analyses, deblocages, stocks et registres).
# L'ouverture est appelee pour les SEULES guildes de test (GuildEvents::openOne). La cloture des evenements echus
# (GuildEvents::closeExpired) est celle du cron : elle ne touche que des evenements reellement echus. Le temps est avance en
# reculant des dates de lignes de test en base, jamais l'horloge du serveur. Les reglages ne sont pas modifies.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
GCLI="runuser -u vs-game -- php $V/database/tests/guild-cli.php"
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
sql() { $M -N -e "SET time_zone = '+00:00'; $1"; }
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='019_guild_events'")" = 1 ] || { echo "migration 019_guild_events non appliquee - STOP"; exit 1; }
[ -s $V/app/Game/GuildEvents.php ] && grep -q 'GuildEvents::openDue' $V/app/cron.php \
  || { echo "le code n'est pas la version 0.2-3 (GuildEvents absent du code ou du cron) - STOP"; exit 1; }
for n in base step days min_age_days retry_hours storage_bonus; do eval "R_$n=\$(sql \"SELECT int_value FROM game_tunables WHERE name='guild_reactor_$n'\")"; done
[ "$R_base/$R_step/$R_days/$R_retry_hours" = "300/100/7/24" ] || { echo "reglages du reacteur $R_base/$R_step/$R_days/$R_retry_hours (le test suppose 300/100/7/24) - STOP"; exit 1; }
COST=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_create_cost'")
MAXM=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_max_members'")
[ -n "$COST" ] && [ -n "$MAXM" ] || { echo "reglages des guildes absents de game_tunables - STOP"; exit 1; }
[ "$COST" -le 190 ] || { echo "cout de creation $COST > 190 : un compte de test (capacite 200) ne peut pas le payer ; adapter le test - STOP"; exit 1; }
DCAP=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_donation_daily_cap'")
GCAP=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_metal_cap'")
[ "$DCAP" = 100 ] || { echo "plafond journalier $DCAP (le test suppose 100, la valeur posee par la migration) - STOP"; exit 1; }

TEST_USERS="SELECT id FROM users WHERE username LIKE 'zz\_test\_%'"
purge() {
  sql "DELETE FROM guild_unlocks WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_event_analyses WHERE event_id IN (SELECT id FROM guild_events WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS))) OR user_id IN ($TEST_USERS);
       DELETE FROM guild_events WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_ledger_entries WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_wallets WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_log WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_requests WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS)) OR user_id IN ($TEST_USERS);
       DELETE FROM guild_members WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS)) OR user_id IN ($TEST_USERS);
       DELETE FROM guilds WHERE created_by IN ($TEST_USERS);
       DELETE FROM ledger_entries WHERE user_id IN ($TEST_USERS);
       DELETE FROM wallets WHERE user_id IN ($TEST_USERS);
       DELETE FROM station_pauses WHERE user_id IN ($TEST_USERS);
       DELETE FROM stations WHERE user_id IN ($TEST_USERS);
       DELETE FROM users WHERE username LIKE 'zz\_test\_%';
       DELETE FROM login_history WHERE identifier LIKE 'zz%test%'; DELETE FROM rate_limits WHERE bucket LIKE 'game:%';
       DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), guildes de test $(sql "SELECT COUNT(*) FROM guilds WHERE name LIKE 'Zz %'"), dons de test $(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE idem_key LIKE 'gdon:%' AND guild_id NOT IN (SELECT id FROM guilds)")"
  echo "--- registre et guildes (toute la base) : $($JCLI verify 2>&1 | grep -o '^[A-Z]*\|guildes.*' | tr '\n' ' ')"
}
trap cleanup EXIT

yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
mkuser() { # pseudo [relais] -> id (compte actif, portefeuille ouvert, station creee ; relais repare sauf « broken »)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  [ "${2:-}" = broken ] || sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE user_id=$id"
  echo "$id"
}
give() { $LCLI apply "$1" "$2" adjustment "zz-test-$1-$3" >/dev/null; } # uid montant etiquette (credit de test, via le registre signe)
metal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
ledn() { sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1 AND reason='$2'"; }
gof() { sql "SELECT IFNULL((SELECT guild_id FROM guild_members WHERE user_id=$1), 0)"; }
roleof() { sql "SELECT IFNULL((SELECT role FROM guild_members WHERE user_id=$1), '-')"; }
nmem() { sql "SELECT COUNT(*) FROM guild_members WHERE guild_id=$1"; }
nt() { sql "SELECT COUNT(*) FROM notifications WHERE user_id=$1 AND kind='$2'"; }
logn() { sql "SELECT COUNT(*) FROM guild_log WHERE guild_id=$1 AND action='$2'"; }
unthrottle() { sql "DELETE FROM rate_limits WHERE bucket LIKE 'game:%'"; }

# --- HTTP (memes helpers que test-15 et test-16)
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
jv() { php -r '$d=json_decode((string)file_get_contents($argv[1]),true);foreach(explode(".",$argv[2]) as $k){if($k==="#"){$d=is_array($d)?count($d):-1;continue;}$d=(is_array($d)&&array_key_exists($k,$d))?$d[$k]:null;}echo is_bool($d)?($d?"true":"false"):(is_scalar($d)?$d:($d===null?"null":json_encode($d)));' "$BODY" "$1"; }
err() { jv error; }
login() { unthrottle; COOKIE=""; CSRF=""; req GET /api/session; req POST /api/login "{\"identifier\":\"$1\",\"password\":\"$P\"}"; local c=$CODE; req GET /api/session; CODE=$c; }
post() { req POST "$1" "$2"; }


donate() { post /api/guild/donate "{\"amount\":$1,\"donation_id\":\"$2\"}"; }
gmetal() { sql "SELECT IFNULL((SELECT metal FROM guild_wallets WHERE guild_id=$1), -1)"; }
gentries() { sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$1"; }
did() { printf 'zz-%s-%08d-test' "$1" "$2"; } # identifiant de don lisible : 16 a 40 caracteres
gphp() { runuser -u vs-game -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","game");define("LOG_CHANNEL","game");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/game/.env");'"$1" 2>&1; }


evphp() { gphp "$1"; }
open1() { evphp 'echo App\Game\GuildEvents::openOne('"$1"', "auto") ?? "null";'; }
evid() { sql "SELECT IFNULL((SELECT id FROM guild_events WHERE guild_id=$1 AND is_open=1), 0)"; }
evcol() { sql "SELECT $2 FROM guild_events WHERE id=$1"; }
donateu() { evphp 'try{$r=App\Game\Station::run('"$1"',"guild_donate",["amount"=>'"$2"',"id"=>"'"$3"'"]);echo "OK";}catch(Throwable $e){echo $e->errorCode ?? $e->getMessage();}'; }
age() { sql "UPDATE guilds SET created_at = UTC_TIMESTAMP() - INTERVAL $2 DAY WHERE id=$1"; }

echo "=== Lot 0.2-3 : evenement de guilde ($(hostname)) ; reacteur : $R_base + $R_step par actif, $R_days jours, essai suivant apres $R_retry_hours h, stock +$R_storage_bonus"

# ===================================================== 1. Une guilde, des membres actifs, inactif, suspendu
A=$(mkuser zz_test_ea); B=$(mkuser zz_test_eb); C=$(mkuser zz_test_ec); D=$(mkuser zz_test_ed); E=$(mkuser zz_test_ee)
give $A 160 e1
$GCLI create $A "Zz Reacteur" open >/dev/null; GA=$(gof $A)
for u in $B $C $D $E; do $GCLI join $u $GA >/dev/null; done
give $B 160 e1
check "B donne 10 (action de sa propre initiative)" OK "$(donateu $B 10 zz-eb-00000001-test)"
sql "UPDATE guild_log SET created_at = created_at - INTERVAL 8 DAY WHERE guild_id=$GA AND actor_id=$C"
sql "UPDATE users SET status='suspended' WHERE id=$E"
check "guilde de moins de $R_min_age_days jours : aucun evenement ouvert" "null/0" "$(open1 $GA)/$(sql "SELECT COUNT(*) FROM guild_events WHERE guild_id=$GA")"
age $GA 8
check "membres actifs des 7 jours : fondateur, donateur, membre entre recemment = 3 (inactif et suspendu exclus)" 3 \
  "$(evphp 'echo App\Game\GuildEvents::activeCount('$GA');')"
OUT=$(open1 $GA); EA=$(evid $GA)
check "guilde de 8 jours : l'evenement s'ouvre (origine auto)" "$EA/auto/open" "$OUT/$(evcol $EA origin)/$(evcol $EA status)"
check "objectif fige : 3 actifs, 3 retenus, 500 metal, 3 analyses, formule reactor-v1, $R_days jours" "3/3/500/3/reactor-v1/$R_days" \
  "$(evcol $EA active_snapshot)/$(evcol $EA effective_members)/$(evcol $EA metal_target)/$(evcol $EA analyses_target)/$(evcol $EA formula)/$(evcol $EA 'TIMESTAMPDIFF(DAY, opened_at, expires_at)')"
check "chaque membre est notifie (guild_event_opened), y compris l'inactif" "1/1/1/1" "$(nt $A guild_event_opened)/$(nt $B guild_event_opened)/$(nt $C guild_event_opened)/$(nt $D guild_event_opened)"
check "historique : event_opened (detail reactor:500)" "reactor:500" "$(sql "SELECT detail FROM guild_log WHERE guild_id=$GA AND action='event_opened'")"
check "seconde ouverture : rien (un seul evenement ouvert)" "null/1" "$(open1 $GA)/$(sql "SELECT COUNT(*) FROM guild_events WHERE guild_id=$GA")"

# ===================================================== 2. L'objectif ne change pas apres une entree ou une exclusion
G=$(mkuser zz_test_eg); $GCLI join $G $GA >/dev/null
G2=$(mkuser zz_test_eg2); $GCLI join $G2 $GA >/dev/null
G3=$(mkuser zz_test_eg3); $GCLI join $G3 $GA >/dev/null
$GCLI kick $A $D >/dev/null
check "les actifs ont change depuis l'ouverture (5 aujourd'hui) ..." 5 "$(evphp 'echo App\Game\GuildEvents::activeCount('$GA');')"
check "... mais trois entrees et une exclusion apres l'ouverture ne changent pas l'objectif (3 / 500 / 3)" "3/500/3" "$(evcol $EA effective_members)/$(evcol $EA metal_target)/$(evcol $EA analyses_target)"

# ===================================================== 3. Analyses et installation : droits et conditions (HTTP)
login zz_test_eb
req GET /api/guild
check "vue de l'evenement : ouvert, 500 metal, 0/3 analyses, echeance ~7 jours" "open/500/0/3/oui" \
  "$(jv event.status)/$(jv event.metal_target)/$(jv event.analyses_done)/$(jv event.analyses_target)/$(yn test "$(jv event.expires_in)" -gt 600000)"
post /api/guild/event/install '{}'
check "un simple membre ne lance pas l'installation (403 forbidden_role)" "403/forbidden_role" "$CODE/$(err)"
post /api/guild/event/analyze '{}'
check "analyse d'un membre : 200, 1/3, la sienne est notee" "200/1/true" "$CODE/$(jv event.analyses_done)/$(jv event.my_analysis)"
post /api/guild/event/analyze '{}'
check "seconde analyse du meme membre : 409 already_analyzed" "409/already_analyzed/1" "$CODE/$(err)/$(sql "SELECT COUNT(*) FROM guild_event_analyses WHERE event_id=$EA")"
login zz_test_ea
post /api/guild/event/install '{}'
check "installation avec 1/3 analyses : 409 analyses_missing, rien consomme" "409/analyses_missing/open" "$CODE/$(err)/$(evcol $EA status)"
post /api/guild/event/analyze '{}'
login zz_test_ec
post /api/guild/event/analyze '{}'
check "l'inactif (non compte a l'ouverture) peut quand meme analyser : 3/3" "200/3" "$CODE/$(jv event.analyses_done)"
login zz_test_ea
post /api/guild/event/install '{}'
check "3/3 analyses mais stock de 10 < 500 : 409 guild_metal_missing, rien consomme" "409/guild_metal_missing/10/open" "$CODE/$(err)/$(gmetal $GA)/$(evcol $EA status)"
X=$(mkuser zz_test_ex)
login zz_test_ex
post /api/guild/event/analyze '{}'
check "hors guilde : 409 not_in_guild" "409/not_in_guild" "$CODE/$(err)"

# ===================================================== 4. Reunir le metal, installer : consommation exacte et deblocages
HH=$(mkuser zz_test_eh); II=$(mkuser zz_test_ei)
for u in $HH $II; do $GCLI join $u $GA >/dev/null; done
for u in $A $C $G $HH $II; do give $u 60 e2; done
for u in $A $C $G $HH; do donateu $u 100 "zz-e$u-00000002-test" >/dev/null; done
donateu $II 90 "zz-ei-00000002-test" >/dev/null
check "stock de la guilde reuni : 10 + 4 x 100 + 90 = 500" 500 "$(gmetal $GA)"
CAP0=$(evphp 'echo App\Game\GuildBank::capacity('$GA');')
login zz_test_ea
post /api/guild/event/install '{}'
check "installation par le fondateur : 200, evenement reussi, installe par lui" "200/succeeded/$A" "$CODE/$(evcol $EA status)/$(evcol $EA installed_by)"
check "le metal fige (500) est consomme du stock de la guilde, une seule ecriture reactor_install" "0/1/-500/greactor:$EA" \
  "$(gmetal $GA)/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$GA AND reason='reactor_install'")/$(sql "SELECT delta FROM guild_ledger_entries WHERE guild_id=$GA AND reason='reactor_install'")/$(sql "SELECT idem_key FROM guild_ledger_entries WHERE guild_id=$GA AND reason='reactor_install'")"
check "deblocages : embleme collectif et stock agrandi (+$R_storage_bonus)" "emblem_reactor,storage_bonus/$((CAP0 + R_storage_bonus))" \
  "$(sql "SELECT GROUP_CONCAT(unlock_code ORDER BY unlock_code) FROM guild_unlocks WHERE guild_id=$GA")/$(evphp 'echo App\Game\GuildBank::capacity('$GA');')"
check "la vue le montre : reussi, deblocages, capacite agrandie" "succeeded/2/$((CAP0 + R_storage_bonus))" "$(jv event.status)/$(jv event.unlocks.#)/$(jv citadel.capacity)"
check "notification guild_event_succeeded aux membres presents, historique event_succeeded" "1/1/1" "$(nt $B guild_event_succeeded)/$(nt $HH guild_event_succeeded)/$(logn $GA event_succeeded)"
post /api/guild/event/install '{}'
check "seconde installation : 409 no_guild_event, rien de plus consomme" "409/no_guild_event/1" "$CODE/$(err)/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$GA AND reason='reactor_install'")"
sql "UPDATE guild_events SET closed_at = closed_at - INTERVAL 30 DAY, opened_at = opened_at - INTERVAL 30 DAY, expires_at = expires_at - INTERVAL 30 DAY WHERE id=$EA"
check "apres une reussite, l'evenement ne se rouvre jamais (meme 30 jours plus tard)" "null/1" "$(open1 $GA)/$(sql "SELECT COUNT(*) FROM guild_events WHERE guild_id=$GA")"

# ===================================================== 5. Echec a l'echeance, rien n'est pris, nouvel essai apres 24 h
J=$(mkuser zz_test_ej); give $J 160 e1
$GCLI create $J "Zz Echec" open >/dev/null; GB=$(gof $J)
donateu $J 40 zz-ej-00000001-test >/dev/null
age $GB 9
open1 $GB >/dev/null; EB=$(evid $GB)
check "seconde guilde, 1 seul actif : objectif plancher (1 retenu, 300 metal, 1 analyse)" "1/300/1" "$(evcol $EB effective_members)/$(evcol $EB metal_target)/$(evcol $EB analyses_target)"
sql "UPDATE guild_events SET opened_at = UTC_TIMESTAMP() - INTERVAL 8 DAY, expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$EB"
login zz_test_ej
post /api/guild/event/analyze '{}'
check "evenement echu mais pas encore clos : l'analyse est refusee (409 guild_event_expired)" "409/guild_event_expired" "$CODE/$(err)"
N=$(evphp 'echo App\Game\GuildEvents::closeExpired();')
check "cloture des echus (cron) : echec, rien de consomme (stock 40), notification guild_event_failed" "failed/40/1/1" \
  "$(evcol $EB status)/$(gmetal $GB)/$(nt $J guild_event_failed)/$(logn $GB event_failed)"
check "aucun deblocage apres un echec" 0 "$(sql "SELECT COUNT(*) FROM guild_unlocks WHERE guild_id=$GB")"
check "nouvel essai avant $R_retry_hours h : rien" "null" "$(open1 $GB)"
sql "UPDATE guild_events SET closed_at = UTC_TIMESTAMP() - INTERVAL 25 HOUR WHERE id=$EB"
OUT=$(open1 $GB)
check "nouvel essai apres $R_retry_hours h : un nouvel evenement s'ouvre" "oui/open" "$(yn test "$OUT" -gt "$EB")/$(evcol $(evid $GB) status)"

# ===================================================== 6. Guilde sans activite : pas d'evenement
K=$(mkuser zz_test_ek); give $K 160 e1
$GCLI create $K "Zz Endormie" open >/dev/null; GK=$(gof $K)
age $GK 30
sql "UPDATE ledger_entries SET created_at = created_at - INTERVAL 10 DAY WHERE user_id=$K AND reason='guild_create'"
sql "UPDATE guild_log SET created_at = created_at - INTERVAL 10 DAY WHERE guild_id=$GK"
check "guilde ancienne sans aucune action depuis 7 jours : aucun evenement (et elle n'est pas detruite)" "null/active" "$(open1 $GK)/$(sql "SELECT status FROM guilds WHERE id=$GK")"
sql "UPDATE ledger_entries SET created_at = created_at + INTERVAL 10 DAY WHERE user_id=$K AND reason='guild_create'"

# ===================================================== 7. Invariants
VB=0; for x in $A $B $C $G $HH $II $J $K; do [ "$($LCLI verify $x)" = CLEAN ] || VB=$((VB+1)); done
check "registres signes des joueurs intacts (dates remises)" 0 "$VB"
OUT=$($JCLI verify 2>&1); RC=$?
check "cli_journal.php verify (installations, dons, registres de guilde) : conforme" "0/oui" "$RC/$(yn grep -q '^OK ' <<<"$OUT")"
