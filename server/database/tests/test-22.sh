#!/bin/bash
# Lot 0.2-5 : cycle de vie des guildes. Presence des joueurs (last_seen_at), succession du fondateur absent, embleme du
# catalogue, dissolution par le dernier membre avec partage du stock (anciennete, place libre, gel), dissolution par la moderation
# en classe C (demande, approbation par un AUTRE compte, partage fait par le cron du jeu), registres et audit.
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -"), APRES la migration 021 et ses droits :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-22.sh)
# Comptes de test : zz_test_* (joueurs, guildes et personnel du HQ, supprimes a la fin). Les entrees du journal d'audit RESTENT.
# Reglage : le plafond de dons par jour est porte a 1000 le temps du test (stock a partager), puis REMIS a sa valeur de depart,
# meme en cas d'arret (trap).
set -u
V=/var/www/voidstation.shendow.fr
HOSTHQ=hq-voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
GCLI="runuser -u vs-game -- php $V/database/tests/guild-cli.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0
PWF='Fondateur-Phrase-Test-Alpha-71'; PWA='Admin-Phrase-Test-Beta-92'; PWM='Auditeur-Phrase-Test-Delta-55'; PWO='Moderateur-Phrase-Test-Gamma-38'
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')

command -v runuser >/dev/null || { echo "runuser introuvable : ouvrez le shell root avec \"su -\" - STOP"; exit 1; }
LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
[ -z "$LINT" ] || { echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP :"; echo "$LINT"; exit 1; }
[ "$(php $V/database/tests/check-load.php 2>&1)" = OK ] || { echo "UNE CLASSE NE SE CHARGE PAS - STOP"; exit 1; }
sql() { $M -N -e "SET time_zone = '+00:00'; $1"; }
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='021_guild_lifecycle'")" = 1 ] || { echo "migration 021_guild_lifecycle non appliquee - STOP"; exit 1; }
[ "$(sql "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='voidstation' AND TRIGGER_NAME='guilds_guard_update' AND ACTION_STATEMENT LIKE '%dissolving%'")" = 1 ] \
  || { echo "declencheur guilds_guard_update de 021 absent (droits 021 non appliques) - STOP"; exit 1; }
[ -s $V/app/Game/GuildLife.php ] && [ -s $V/hq/Security/GuildDissolutions.php ] && grep -q "guild_dissolving" $V/app/Game/Guild.php \
  || { echo "le code n'est pas la version 0.2-5 - STOP"; exit 1; }
D0=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_donation_daily_cap'")
CAPJ=$(runuser -u vs-game -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","game");define("LOG_CHANNEL","game");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/game/.env");echo App\Game\StorageRules::capacity(1);')
[ -n "$D0" ] && [ "$CAPJ" -ge 200 ] 2>/dev/null || { echo "plafond de dons ou capacite des joueurs illisible ($D0 / $CAPJ) - STOP"; exit 1; }
SD=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_share_min_days'"); SU0=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_succession_days'")

TEST_USERS="SELECT id FROM users WHERE username LIKE 'zz\_test\_%'"
TEST_STAFF="SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%'"
purge() {
  sql "DELETE FROM hq_dissolve_requests WHERE requested_by IN ($TEST_STAFF) OR guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM hq_tunable_requests WHERE requested_by IN ($TEST_STAFF);
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%';
       DELETE FROM guild_unlocks WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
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
       DELETE FROM rate_limits WHERE bucket LIKE 'hq:%' OR bucket LIKE 'game:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
cleanup() {
  sql "UPDATE game_tunables SET int_value = $D0 WHERE name = 'guild_donation_daily_cap'"
  purge
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- reglage remis : plafond de dons $(sql "SELECT int_value FROM game_tunables WHERE name='guild_donation_daily_cap'") (depart $D0)"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), HQ $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'")"
  echo "--- chaine d'audit apres nettoyage : $(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
}
trap cleanup EXIT

CODE=""; HDR=$T/h; BODY=$T/b
UA='Mozilla/5.0 (TestHQ22)'
req() { # methode chemin cookie [champs...]
  local method=$1 path=$2 cookie=$3; shift 3
  local a=(-s -m 25 -D "$HDR" -o "$BODY" -w '%{http_code}' --resolve $HOSTHQ:80:${IPSRC:-127.0.0.1}
           -H 'X-Forwarded-Proto: https' -H "User-Agent: $UA" -H "Origin: https://$HOSTHQ" -H 'Sec-Fetch-Site: same-origin' -X "$method")
  [ -n "$cookie" ] && a+=(-H "Cookie: $cookie")
  local f; for f in "$@"; do a+=(--data-urlencode "$f"); done
  CODE=$(curl "${a[@]}" "http://$HOSTHQ$path")
}
cookie_of() { grep -i '^set-cookie: __Host-vshq_sess=' "$HDR" | head -n1 | sed -E 's/^[^:]+: ([^;]*).*/\1/' | tr -d '\r'; }
csrf_of() { sed -n 's/.*name="_csrf" value="\([^"]*\)".*/\1/p' "$BODY" | head -n1; }
has() { grep -q -- "$1" "$BODY"; }
yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
reset_limits() { sql "DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'"; }
loc() { grep -i '^location:' "$HDR" | head -n1 | tr -d '\r' | sed -E 's/^[^:]+: *//; s#^https?://[^/]+##'; }
audit_n() { sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='$1' AND $2"; }
CK=""
tlogin() {
  sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"
  sql "DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'"
  req GET /connexion ""; local c0 cs; c0=$(cookie_of); cs=$(csrf_of)
  req POST /connexion "$c0" "_csrf=$cs" "identifier=$1" "password=$2" "code=$($HELP code "$1" 0)"
  CK=$(cookie_of)
}
page() { req GET "$1" "$2"; CS=$(csrf_of); }
stepup() { sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"; printf 'password=%s\ncode=%s\n' "$2" "$($HELP code "$1" 0)"; }
mkstaff() { $HELP create "$1" "$2" "$3" 1 | sed -n 's/^ID=//p'; }
mkuser() { # pseudo -> id (compte actif, portefeuille ouvert avec 40 metal, station creee : batterie 10 UE)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  echo "$id"
}

gof() { sql "SELECT IFNULL((SELECT guild_id FROM guild_members WHERE user_id=$1), 0)"; }
gname() { sql "SELECT name FROM guilds WHERE id=$1"; }
gstatus() { sql "SELECT status FROM guilds WHERE id=$1"; }
tun() { sql "SELECT int_value FROM game_tunables WHERE name='$1'"; }
gphp() { runuser -u vs-game -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","game");define("LOG_CHANNEL","game");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/game/.env");'"$1" 2>&1; }
hphp() { runuser -u vs-hq -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","hq");define("LOG_CHANNEL","hq");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/hq/.env");'"$1" 2>&1; }
donate() { gphp 'try{App\Game\Station::run('"$1"',"guild_donate",["amount"=>'"$2"',"id"=>"'"$3"'"]);echo "OK";}catch(Throwable $e){echo $e->errorCode ?? $e->getMessage();}'; }
gmaker() { # pseudo -> id (joueur actif, relais repare, 200 metal)
  local id; id=$(mkuser "$1")
  sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE user_id=$id"
  $LCLI apply "$id" 160 adjustment "zz-test-$id-m" >/dev/null
  echo "$id"
}
modpost() { # cookie compte motdepasse chemin champs...
  local ck=$1 who=$2 pw=$3 path=$4; shift 4
  page "/guildes/$GA" "$ck"
  mapfile -t SU < <(stepup "$who" "$pw")
  req POST "$path" "$ck" "_csrf=$CS" "$@" "${SU[0]}" "${SU[1]}"
}
setpost() { # cookie compte motdepasse reglage valeur motif
  page "/reglages" "$1"
  mapfile -t SU < <(stepup "$2" "$3")
  req POST "/reglages/$4" "$1" "_csrf=$CS" "value=$5" "reason=$6" "${SU[0]}" "${SU[1]}"
}
decpost() { # cookie compte motdepasse demande decision
  page "/reglages/demande/$4/decision" "$1"
  mapfile -t SU < <(stepup "$2" "$3")
  req POST "/reglages/demande/$4/decision" "$1" "_csrf=$CS" "decision=$5" "${SU[0]}" "${SU[1]}"
}

seen_ago() { sql "UPDATE users SET last_seen_at = UTC_TIMESTAMP() - INTERVAL $2, last_login_at = UTC_TIMESTAMP() - INTERVAL $2 WHERE id=$1"; }
joined_ago() { sql "UPDATE guild_members SET joined_at = UTC_TIMESTAMP() - INTERVAL $2 WHERE user_id=$1"; }
roleof() { sql "SELECT IFNULL((SELECT role FROM guild_members WHERE user_id=$1), '-')"; }
metal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
gmetal() { sql "SELECT IFNULL((SELECT metal FROM guild_wallets WHERE guild_id=$1), -1)"; }
nt() { sql "SELECT COUNT(*) FROM notifications WHERE user_id=$1 AND kind='$2'"; }
ntp() { sql "SELECT CONCAT(p2, '/', p3) FROM notifications WHERE user_id=$1 AND kind='guild_dissolved' ORDER BY id DESC LIMIT 1"; }
share_of() { sql "SELECT IFNULL((SELECT delta FROM ledger_entries WHERE user_id=$1 AND reason='guild_dissolve_share' AND ref_id='$2'), 0)"; }
glog() { sql "SELECT IFNULL((SELECT detail FROM guild_log WHERE guild_id=$1 AND action='$2' ORDER BY id DESC LIMIT 1), '-')"; }
dissolve_entry() { sql "SELECT IFNULL((SELECT delta FROM guild_ledger_entries WHERE guild_id=$1 AND reason='dissolution' AND idem_key=CONCAT('gdis:', $1, ':guild')), 0)"; }
life() { gphp 'try{echo json_encode(App\Game\GuildLife::'"$1"');}catch(Throwable $e){echo $e->errorCode ?? $e->getMessage();}'; }
mkguild() { # fondateur nom -> numero de la guilde (mode libre) ; le cout de fondation est rendu (le fondateur garde 200 metal)
  local c; c=$(tun guild_create_cost)
  $GCLI create "$1" "$2" open >/dev/null
  [ "$c" -gt 0 ] && $LCLI apply "$1" "$c" adjustment "zz-test-$1-fond" >/dev/null
  gof "$1"
}
dispost() { # cookie compte motdepasse guilde motif
  page "/guildes/$4?action=dissolve" "$1"
  mapfile -t SU < <(stepup "$2" "$3")
  req POST "/guildes/$4/dissoudre" "$1" "_csrf=$CS" "reason=$5" "${SU[0]}" "${SU[1]}"
}
disdec() { # cookie compte motdepasse demande decision
  page "/dissolutions/$4/decision" "$1"
  mapfile -t SU < <(stepup "$2" "$3")
  req POST "/dissolutions/$4/decision" "$1" "_csrf=$CS" "decision=$5" "${SU[0]}" "${SU[1]}"
}
lastreq() { sql "SELECT MAX(id) FROM hq_dissolve_requests WHERE guild_id=$1"; }

# --- HTTP du jeu (noms distincts des aides du HQ : GH, GCOOKIE, GCSRF ; jamais H ni P)
GH=(--resolve voidstation.shendow.fr:80:127.0.0.1 -H 'X-Forwarded-Proto: https' -H 'Accept: application/json'
    -H 'X-Requested-With: XMLHttpRequest' -H 'Origin: https://voidstation.shendow.fr' -H 'Sec-Fetch-Site: same-origin')
GCOOKIE=""; GCSRF=""
greq() { # methode chemin [json]
  local a=("${GH[@]}" -s -m 20 -D "$HDR" -o "$BODY" -w '%{http_code}' -X "$1")
  [ -n "$GCOOKIE" ] && a+=(-H "Cookie: $GCOOKIE")
  [ -n "$GCSRF" ] && a+=(-H "X-CSRF-Token: $GCSRF")
  [ -n "${3:-}" ] && a+=(-H 'Content-Type: application/json' --data "$3")
  CODE=$(curl "${a[@]}" "http://voidstation.shendow.fr$2")
  local c t
  c=$(grep -i '^set-cookie: __Host-vs_sess=' "$HDR" | head -n1 | sed -E 's/^[^:]+: ([^;]*).*/\1/' | tr -d '\r')
  [ -n "$c" ] && GCOOKIE="$c"
  t=$(sed -n 's/.*"csrf":"\([^"]*\)".*/\1/p' "$BODY")
  [ -n "$t" ] && GCSRF="$t"
  return 0
}
jv() { php -r '$d=json_decode((string)file_get_contents($argv[1]),true);foreach(explode(".",$argv[2]) as $k){$d=(is_array($d)&&array_key_exists($k,$d))?$d[$k]:null;}echo is_bool($d)?($d?"true":"false"):(is_scalar($d)?$d:($d===null?"null":json_encode($d)));' "$BODY" "$1"; }
glogin() { sql "DELETE FROM rate_limits WHERE bucket LIKE 'game:%'"; GCOOKIE=""; GCSRF=""; greq GET /api/session
  greq POST /api/login "{\"identifier\":\"$1\",\"password\":\"Un-Mot-De-Passe-Solide-42\"}"; local c=$CODE; greq GET /api/session; CODE=$c; }

echo "=== Lot 0.2-5 : cycle de vie des guildes ($(hostname)) ; capacite joueur $CAPJ, anciennete $SD j, succession $SU0 j"
S0=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")
sql "UPDATE game_tunables SET int_value = 1000 WHERE name = 'guild_donation_daily_cap'"
H1=$(mkstaff zz_test_h1 admin "$PWA"); H2=$(mkstaff zz_test_h2 founder "$PWF"); H3=$(mkstaff zz_test_h3 auditor "$PWM"); H4=$(mkstaff zz_test_h4 moderator "$PWO")
check "personnel de test cree (administrateur, fondateur, auditeur, moderateur)" oui "$(yn test -n "$H1" -a -n "$H2" -a -n "$H3" -a -n "$H4")"

# ===================================================== 1. Presence des joueurs
P1=$(gmaker zz_test_p1)
glogin zz_test_p1
check "connexion du jeu : last_seen_at renseigne a la connexion" "200/oui" "$CODE/$(yn test "$(sql "SELECT last_seen_at > UTC_TIMESTAMP() - INTERVAL 1 MINUTE FROM users WHERE id=$P1")" = 1)"
sql "UPDATE users SET last_seen_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE id=$P1"
greq GET /api/guild
check "requete du jeu apres 2 h : presence remise a maintenant" "200/1" "$CODE/$(sql "SELECT last_seen_at > UTC_TIMESTAMP() - INTERVAL 1 MINUTE FROM users WHERE id=$P1")"
sql "UPDATE users SET last_seen_at = UTC_TIMESTAMP() - INTERVAL 30 MINUTE WHERE id=$P1"
greq GET /api/guild
check "requete du jeu apres 30 min : pas de nouvelle ecriture (une par heure au plus)" "200/1" "$CODE/$(sql "SELECT last_seen_at < UTC_TIMESTAMP() - INTERVAL 29 MINUTE FROM users WHERE id=$P1")"

# ===================================================== 2. Succession du fondateur absent
A=$(gmaker zz_test_sa); B=$(gmaker zz_test_sb); C=$(gmaker zz_test_sc)
GS=$(mkguild $A "Zz Relève")
$GCLI join $C $GS >/dev/null; $GCLI join $B $GS >/dev/null; $GCLI role $A $B officer >/dev/null
joined_ago $C "20 DAY"; joined_ago $B "5 DAY"
seen_ago $A "13 DAY"; seen_ago $B "1 DAY"; seen_ago $C "1 DAY"
check "fondateur absent depuis 13 jours (moins de $SU0) : rien ne change" "null/founder" "$(life "succeedOne($GS)")/$(roleof $A)"
seen_ago $A "15 DAY"
check "cron : une succession faite (fondateur absent depuis 15 jours)" "oui" "$(yn test "$(life 'succeedDue()')" -ge 1)"
check "l'officier present passe fondateur AVANT le membre plus ancien ; l'ancien fondateur devient officier" "founder/officer/member" "$(roleof $B)/$(roleof $A)/$(roleof $C)"
check "historique : « founder_succeeded » sans acteur, vise le successeur, detail auto" "1/oui/auto" \
  "$(sql "SELECT COUNT(*) FROM guild_log WHERE guild_id=$GS AND action='founder_succeeded'")/$(yn test "$(sql "SELECT target_id FROM guild_log WHERE guild_id=$GS AND action='founder_succeeded'")" = "$B")/$(glog $GS founder_succeeded)"
check "notifications : le successeur et l'ancien fondateur sont prevenus" "1/1" "$(nt $B guild_founder_succeeded)/$(nt $A guild_founder_replaced)"
check "relance immediate : rien de plus (le nouveau fondateur est present)" "null" "$(life "succeedOne($GS)")"
seen_ago $B "20 DAY"; seen_ago $A "20 DAY"
check "fondateur et officier absents : le membre present prend la releve" "$C/officer/officer" "$(life "succeedOne($GS)")/$(roleof $B)/$(roleof $A)"
check "le membre est maintenant fondateur" founder "$(roleof $C)"
seen_ago $C "20 DAY"
check "plus personne de present : rien ne change (la guilde attend)" "null/founder" "$(life "succeedOne($GS)")/$(roleof $C)"
seen_ago $A "1 DAY"; sql "UPDATE guilds SET status='frozen' WHERE id=$GS"
check "guilde gelee : pas de succession (la moderation decide)" "null/founder" "$(life "succeedOne($GS)")/$(roleof $C)"
sql "UPDATE guilds SET status='active' WHERE id=$GS"
seen_ago $C "1 DAY"; sql "UPDATE users SET status='suspended' WHERE id=$C"
check "fondateur suspendu : remplace meme s'il etait la hier" "$A" "$(life "succeedOne($GS)")"
sql "UPDATE users SET status='active' WHERE id=$C"

# ===================================================== 3. Embleme collectif
check "embleme : refuse tant que le reacteur n'est pas restaure" "ERR emblem_locked" "$($GCLI emblem $A 3 5)"
check "la vue ne propose pas l'embleme" "non/false" "$(yn grep -q '"set_emblem"' <<<"$($GCLI view $A)")/$(grep -o '"emblem_unlocked":[a-z]*' <<<"$($GCLI view $A)" | cut -d: -f2)"
# Deblocage pose a la main (un evenement clos sert de reference ; « failed » : pas d'installation attendue au registre)
EV=$(sql "INSERT INTO guild_events (guild_id, kind, status, is_open, opened_at, expires_at, closed_at, active_snapshot, effective_members, metal_target, analyses_target, formula, installed_by)
  VALUES ($GS, 'reactor', 'failed', NULL, UTC_TIMESTAMP() - INTERVAL 2 DAY, UTC_TIMESTAMP() + INTERVAL 5 DAY, UTC_TIMESTAMP(), 1, 1, 300, 1, 'reactor-v1', NULL); SELECT LAST_INSERT_ID()")
sql "INSERT INTO guild_unlocks (guild_id, unlock_code, value, event_id) VALUES ($GS, 'emblem_reactor', 0, $EV)"
check "officier : choisir l'embleme est refuse" "ERR forbidden_role" "$($GCLI emblem $C 3 5)"
R1=$($GCLI emblem $A 13 5); R2=$($GCLI emblem $A 3 9); R3=$($GCLI emblem $A '"3"' 5); R4=$($GCLI emblem $A 3.0 5)
check "hors catalogue (13, couleur 9) et types refuses (\"3\", 3.0) : invalid_value" "ERR invalid_value/ERR invalid_value/ERR invalid_value/ERR invalid_value" "$R1/$R2/$R3/$R4"
check "fondateur : embleme 3/5 choisi" "OK null/3/5" "$($GCLI emblem $A 3 5)/$(sql "SELECT emblem_symbol FROM guilds WHERE id=$GS")/$(sql "SELECT emblem_color FROM guilds WHERE id=$GS")"
check "historique « emblem_set » 3:5 ; le meme choix rejoue n'ecrit rien" "3:5/OK null/1" "$(glog $GS emblem_set)/$($GCLI emblem $A 3 5)/$(sql "SELECT COUNT(*) FROM guild_log WHERE guild_id=$GS AND action='emblem_set'")"
check "la vue montre l'embleme et le propose au fondateur" "oui/oui" "$(yn grep -q '"emblem":{"symbol":3,"color":5}' <<<"$($GCLI view $B)")/$(yn grep -q '"set_emblem"' <<<"$($GCLI view $A)")"
glogin zz_test_sa
greq POST /api/guild/emblem '{"symbol":"7","color":2}'
check "HTTP : symbole envoye en texte refuse (422), embleme inchange" "422/3" "$CODE/$(sql "SELECT emblem_symbol FROM guilds WHERE id=$GS")"
greq POST /api/guild/emblem '{"symbol":7,"color":2}'
check "HTTP : embleme 7/2 choisi, la reponse porte la vue" "200/7/2" "$CODE/$(jv guild.emblem.symbol)/$(jv guild.emblem.color)"

# ===================================================== 4. Dissolution par le dernier membre : partage
D=$(gmaker zz_test_d1)
GD=$(mkguild $D "Zz Solo")
check "don de 150 au stock de la guilde" "OK/150/50" "$(donate $D 150 zz-d1-00000001-test)/$(gmetal $GD)/$(metal $D)"
joined_ago $D "8 DAY"
check "le fondateur seul part : la guilde est dissoute" "OK" "$($GCLI leave $D | cut -c1-2)"
check "part : 150 versee (anciennete 8 jours, place libre 150)" "150/200" "$(share_of $D $GD)/$(metal $D)"
check "registre de la guilde : une ecriture « dissolution » de -150, stock a 0" "-150/0" "$(dissolve_entry $GD)/$(gmetal $GD)"
check "notification : 150 verses, 0 perdu ; historique « dissolved » detail player" "150/0/player/dissolved" "$(ntp $D)/$(glog $GD dissolved)/$(sql "SELECT status FROM guilds WHERE id=$GD")"
check "fait du journal « guild_share » de meme cle que le registre" 1 "$(sql "SELECT COUNT(*) FROM game_events WHERE user_id=$D AND type='guild_share' AND dedupe_key=CONCAT('gdis:', $GD, ':', $D) AND v1=150")"
D2=$(gmaker zz_test_d2)
GD2=$(mkguild $D2 "Zz Neuve")
donate $D2 100 zz-d2-00000001-test >/dev/null
check "guilde de moins de $SD jours : le fondateur part, rien n'est verse, le stock est perdu" "0/100/-100" "$(sed 's/.*//' <<<"$($GCLI leave $D2)")$(share_of $D2 $GD2)/$(metal $D2)/$(dissolve_entry $GD2)"
check "notification : 0 verse, 0 perdu (aucun eligible : le stock part sans part)" "0/0" "$(ntp $D2)"
D3=$(gmaker zz_test_d3)
GD3=$(mkguild $D3 "Zz Pleine")
donate $D3 100 zz-d3-00000001-test >/dev/null
$LCLI apply "$D3" 80 adjustment "zz-test-$D3-f" >/dev/null
joined_ago $D3 "10 DAY"
$GCLI leave $D3 >/dev/null
C3=$(( CAPJ - 180 < 100 ? CAPJ - 180 : 100 ))
check "place limitee : stock 100, solde 180 sur $CAPJ -> $C3 verses, le reste perdu et annonce" "$C3/$((180 + C3))/$C3/$((100 - C3))" "$(share_of $D3 $GD3)/$(metal $D3)/$(ntp $D3)"
D4=$(gmaker zz_test_d4)
GD4=$(mkguild $D4 "Zz Gelée")
donate $D4 120 zz-d4-00000001-test >/dev/null; joined_ago $D4 "10 DAY"
sql "UPDATE guilds SET status='frozen' WHERE id=$GD4"
$GCLI leave $D4 >/dev/null
check "guilde gelee : le fondateur peut partir, rien n'est partage (detail player_noshare)" "dissolved/0/80/player_noshare" "$(gstatus $GD4)/$(share_of $D4 $GD4)/$(metal $D4)/$(glog $GD4 dissolved)"
D5=$(gmaker zz_test_d5)
GD5=$(mkguild $D5 "Zz Http")
donate $D5 60 zz-d5-00000001-test >/dev/null; joined_ago $D5 "9 DAY"
glogin zz_test_d5
greq POST /api/guild/leave '{}'
check "HTTP : depart du fondateur seul, la reponse donne le partage (verse, perdu) et plus de guilde" "200/60/0/null" "$CODE/$(jv dissolution.paid)/$(jv dissolution.lost)/$(jv guild)"

# ===================================================== 5. Dissolution par la moderation (classe C)
F=$(gmaker zz_test_f1); G=$(gmaker zz_test_f2); J=$(gmaker zz_test_f3)
GH2=$(mkguild $F "Zz Moderée")
$GCLI join $G $GH2 >/dev/null; $GCLI join $J $GH2 >/dev/null; $GCLI role $F $G officer >/dev/null
donate $F 100 zz-f1-00000001-test >/dev/null; donate $G 101 zz-f2-00000001-test >/dev/null
joined_ago $F "10 DAY"; joined_ago $G "10 DAY"; joined_ago $J "2 DAY"
check "mise en place : stock 201, trois membres" "201/3" "$(gmetal $GH2)/$(sql "SELECT COUNT(*) FROM guild_members WHERE guild_id=$GH2")"
tlogin zz_test_h3 "$PWM"; CMK=$CK
req GET "/guildes/$GH2" "$CMK"
check "auditeur : fiche sans bloc de dissolution" "200/0" "$CODE/$(grep -c 'dissoudre\|Dissolution</h2>' $BODY)"
dispost "$CMK" zz_test_h3 "$PWM" "$GH2" "zz-test-auditeur"
check "auditeur : demander la dissolution refuse (403)" "403/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_dissolve_requests WHERE guild_id=$GH2")"
tlogin zz_test_h4 "$PWO"; COK=$CK
dispost "$COK" zz_test_h4 "$PWO" "$GH2" "abc"
check "motif trop court : 422, aucune demande" "422/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_dissolve_requests WHERE guild_id=$GH2")"
page "/guildes/$GH2?action=dissolve" "$COK"
mapfile -t SU < <(stepup zz_test_h4 "mauvais-mot-de-passe-xx")
req POST "/guildes/$GH2/dissoudre" "$COK" "_csrf=$CS" "reason=zz-test-dissolution" "${SU[0]}" "${SU[1]}"
check "mauvaise ressaisie : 403, aucune demande" "403/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_dissolve_requests WHERE guild_id=$GH2")"
dispost "$COK" zz_test_h4 "$PWO" "$GH2" "zz-test-dissolution-abus"
RD=$(lastreq $GH2)
check "moderateur : demande deposee (redirection), en attente, la guilde reste active" "302/pending/active" "$CODE/$(sql "SELECT status FROM hq_dissolve_requests WHERE id=$RD")/$(gstatus $GH2)"
dispost "$COK" zz_test_h4 "$PWO" "$GH2" "zz-test-doublon"
check "seconde demande pour la meme guilde : 422" 422 "$CODE"
req GET "/dissolutions/$RD/decision" "$COK"
check "moderateur : pas de droit d'approbation (403)" 403 "$CODE"
check "service : le demandeur ne peut pas approuver (seconde barriere)" "same_person/active" \
  "$(hphp 'try{Hq\Security\GuildDissolutions::decide(["id"=>'$H4',"username"=>"zz_test_h4","role_slug"=>"moderator"],'$RD',"approve");echo "ACCEPTE";}catch(Throwable $e){echo $e->getMessage();}')/$(gstatus $GH2)"
tlogin zz_test_h1 "$PWA"; CAK=$CK
req GET "/guildes/$GH2" "$CAK"
check "administrateur : la fiche montre la demande et le lien d'examen" "200/oui" "$CODE/$(yn has "/dissolutions/$RD/decision")"
req GET "/dissolutions/$RD/decision" "$CAK"
check "examen : stock, membres, motif ; aucune decision cochee" "200/oui/oui/0" "$CODE/$(yn has '201 métal')/$(yn has 'zz-test-dissolution-abus')/$(grep -c 'checked' $BODY)"
disdec "$CAK" zz_test_h1 "$PWA" "$RD" ""
check "decision absente : 422, rien ne change" "422/active/pending" "$CODE/$(gstatus $GH2)/$(sql "SELECT status FROM hq_dissolve_requests WHERE id=$RD")"
disdec "$CAK" zz_test_h1 "$PWA" "$RD" approve
check "approbation par un AUTRE compte : guilde « dissolving », demande approuvee" "302/dissolving/approved" "$CODE/$(gstatus $GH2)/$(sql "SELECT status FROM hq_dissolve_requests WHERE id=$RD")"
check "historique : « dissolving » ecrit par le HQ, etat d'avant « active », sans acteur" "active/NULL" "$(glog $GH2 dissolving)/$(sql "SELECT IFNULL(actor_id,'NULL') FROM guild_log WHERE guild_id=$GH2 AND action='dissolving'")"
check "audit : guild.dissolve.request puis guild.dissolve.approve" "1/1" "$(audit_n guild.dissolve.request "result='ok' AND target_id='$GH2'")/$(audit_n guild.dissolve.approve "result='ok' AND target_id='$GH2'")"
check "en dissolution : un don est refuse (guild_dissolving)" guild_dissolving "$(donate $G 10 zz-f2-00000002-test)"
check "en dissolution : quitter attend la fin du partage (guild_dissolving)" "ERR guild_dissolving" "$($GCLI leave $J)"
check "en dissolution : la vue le dit et ne propose aucune action" "oui/oui" "$(yn grep -q '"dissolving":true' <<<"$($GCLI view $J)")/$(yn grep -q '"can":\[\]' <<<"$($GCLI view $J)")"
check "en dissolution : la succession ne s'y applique pas" "null" "$(seen_ago $F '30 DAY'; life "succeedOne($GH2)")"
req GET "/guildes/$GH2" "$CAK"
check "HQ : la fiche annonce la dissolution en cours, une seule fois (0.2-6), plus de bloc de moderation" "200/oui/1/0" \
  "$CODE/$(yn has 'Dissolution approuvée')/$(grep -c 'dissout la guilde dans la minute' $BODY)/$(grep -c '?action=rename' $BODY)"
check "declencheur : le HQ ne remet pas la guilde active (1644)" 1644 "$(hphp 'try{App\Core\Db::exec("UPDATE guilds SET status = '"'"'active'"'"' WHERE id = '$GH2'");echo "ACCEPTE";}catch(PDOException $e){echo $e->errorInfo[1];}')"
check "declencheur : le jeu ne la remet pas active non plus (1644)" 1644 "$(gphp 'try{App\Core\Db::exec("UPDATE guilds SET status = '"'"'active'"'"' WHERE id = '$GH2'");echo "ACCEPTE";}catch(PDOException $e){echo $e->errorInfo[1];}')"
check "declencheur : le jeu ne met pas une autre guilde en dissolution (1644)" 1644 "$(gphp 'try{App\Core\Db::exec("UPDATE guilds SET status = '"'"'dissolving'"'"' WHERE id = '$GS'");echo "ACCEPTE";}catch(PDOException $e){echo $e->errorInfo[1];}')"
FM0=$(metal $F); GM0=$(metal $G); JM0=$(metal $J)
check "cron : la dissolution est terminee" "oui/dissolved" "$(yn test "$(life 'dissolveDue()')" -ge 1)/$(gstatus $GH2)"
check "partage : 201 entre 2 membres anciens -> 100 chacun ; le membre de 2 jours n'a rien" "100/100/0" "$(share_of $F $GH2)/$(share_of $G $GH2)/$(share_of $J $GH2)"
check "soldes : +100, +100, inchange" "$((FM0 + 100))/$((GM0 + 100))/$JM0" "$(metal $F)/$(metal $G)/$(metal $J)"
check "registre de la guilde : -201 ; historique « dissolved » detail hq ; trois notifications" "-201/hq/3" "$(dissolve_entry $GH2)/$(glog $GH2 dissolved)/$(sql "SELECT COUNT(*) FROM notifications WHERE kind='guild_dissolved' AND p1=$GH2")"
check "plus aucun membre, nom libere" "0/NULL" "$(sql "SELECT COUNT(*) FROM guild_members WHERE guild_id=$GH2")/$(sql "SELECT IFNULL(name_key,'NULL') FROM guilds WHERE id=$GH2")"
check "relance du cron : rien de plus (pas de double partage)" "0/1" "$(life 'dissolveDue()')/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$F AND reason='guild_dissolve_share'")"

# --- Guilde gelee dissoute par la moderation : rien n'est partage
K=$(gmaker zz_test_k1)
GK=$(mkguild $K "Zz Abus")
donate $K 90 zz-k1-00000001-test >/dev/null; joined_ago $K "30 DAY"
sql "UPDATE guilds SET status='frozen' WHERE id=$GK"
dispost "$COK" zz_test_h4 "$PWO" "$GK" "zz-test-dissolution-gel"
RK=$(lastreq $GK)
req GET "/dissolutions/$RK/decision" "$CAK"
check "examen d'une guilde gelee : le HQ previent que rien ne sera partage" "200/oui" "$CODE/$(yn has 'rien n’est partagé')"
disdec "$CAK" zz_test_h1 "$PWA" "$RK" approve
check "approuvee : etat d'avant « frozen » inscrit" "dissolving/frozen" "$(gstatus $GK)/$(glog $GK dissolving)"
life 'dissolveDue()' >/dev/null
check "cron : dissoute sans partage (detail hq_noshare), le stock est perdu" "dissolved/0/hq_noshare/-90" "$(gstatus $GK)/$(share_of $K $GK)/$(glog $GK dissolved)/$(dissolve_entry $GK)"

# --- Refus, retrait, demande perimee
L=$(gmaker zz_test_l1)
GL=$(mkguild $L "Zz Garde")
dispost "$COK" zz_test_h4 "$PWO" "$GL" "zz-test-refus"; RL=$(lastreq $GL)
disdec "$CAK" zz_test_h1 "$PWA" "$RL" reject
check "refus : guilde active, demande « rejected », audit guild.dissolve.reject" "active/rejected/1" "$(gstatus $GL)/$(sql "SELECT status FROM hq_dissolve_requests WHERE id=$RL")/$(audit_n guild.dissolve.reject "result='ok'")"
dispost "$COK" zz_test_h4 "$PWO" "$GL" "zz-test-retrait"; RL2=$(lastreq $GL)
page "/guildes/$GL" "$COK"
req POST "/dissolutions/$RL2/retirer" "$COK" "_csrf=$CS"
check "retrait par le demandeur : « cancelled », guilde active" "cancelled/active" "$(sql "SELECT status FROM hq_dissolve_requests WHERE id=$RL2")/$(gstatus $GL)"
dispost "$COK" zz_test_h4 "$PWO" "$GL" "zz-test-perimee"; RL3=$(lastreq $GL)
$GCLI leave $L >/dev/null
disdec "$CAK" zz_test_h1 "$PWA" "$RL3" approve
check "guilde dissoute entre-temps par son dernier membre : rien n'est ecrit, demande « stale »" "dissolved/stale/1" "$(gstatus $GL)/$(sql "SELECT status FROM hq_dissolve_requests WHERE id=$RL3")/$(audit_n guild.dissolve.stale "result='ok'")"
L2=$(gmaker zz_test_l2)
GL2=$(mkguild $L2 "Zz Echue")
dispost "$COK" zz_test_h4 "$PWO" "$GL2" "zz-test-echue"; RL4=$(lastreq $GL2)
sql "UPDATE hq_dissolve_requests SET created_at = UTC_TIMESTAMP() - INTERVAL 2 DAY, expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$RL4"
disdec "$CAK" zz_test_h1 "$PWA" "$RL4" approve
check "demande echue (24 h) : l'approbation ne change rien" "active/pending" "$(gstatus $GL2)/$(sql "SELECT status FROM hq_dissolve_requests WHERE id=$RL4")"
dispost "$COK" zz_test_h4 "$PWO" "$GL2" "zz-test-apres-echeance"
check "une demande echue ne bloque pas une nouvelle demande" "302/cancelled" "$CODE/$(sql "SELECT status FROM hq_dissolve_requests WHERE id=$RL4")"

# ===================================================== 6. Integrite
check "chaine d'audit du HQ intacte" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
OUT=$(runuser -u vs-game -- php $V/app/cli_journal.php verify 2>&1); RC=$?
check "cli_journal.php verify (registres, guildes, parts de dissolution) : conforme" "0" "$RC"
check "verify : aucune part sans guilde videe, aucune guilde ayant verse plus que son stock" "oui" "$(yn grep -q 'parts de dissolution sans guilde videe 0, guildes ayant verse plus que leur stock 0' <<<"$OUT")"
