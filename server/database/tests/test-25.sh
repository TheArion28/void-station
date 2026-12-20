#!/bin/bash
# Lot 0.2-7 : niveaux du stock de metal (migration 022). Vraie base MariaDB, vrai code deploye :
#   1. etat de depart (niveau 1, capacite 200, prochain niveau annonce par le serveur) ; refus (relais, solde) sans aucun debit ;
#   2. agrandissement : debit unique au registre, travaux, capacite inchangee pendant les travaux ; double clic ; RAFALE de 10
#      demandes simultanees d'un meme joueur (un seul debit) ;
#   3. fin des travaux : niveau atteint a la lecture, journal date de la fin exacte, notification ; capacite effective AVANT toute
#      lecture (ajustement du personnel) ; fin par le cron sans le joueur ; niveau maximal (refus storage_max) ;
#   4. tout ce qui depend de la capacite suit le niveau DU joueur : extraction et veille, prime d'evenement, part de dissolution ;
#   5. HTTP : POST /api/station/storage (aucun corps lu), reponse, double envoi, /api/wallet ; lecture du HQ (compte void_hq) ;
#   6. toute la base : cli_journal verify (dont la coherence niveaux / debits), et la verification detecte un niveau non paye.
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -"), APRES la migration 022, ses droits et le code 0.2-7 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-25.sh)
# Comptes de test : zz_test_* (joueurs et guildes, supprimes a la fin avec stocks, registres, evenements et notifications).
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
GCLI="runuser -u vs-game -- php $V/database/tests/guild-cli.php"
JCLI="runuser -u vs-game -- php $V/app/cli_journal.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0

# --- Arret net si le code deploye ne compile pas, ne se charge pas, ou si la base n'est pas prete
command -v runuser >/dev/null || { echo "runuser introuvable : ouvrez le shell root avec \"su -\" - STOP"; exit 1; }
LINT=$(find $V/app $V/hq $V/database/tests -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
[ -z "$LINT" ] || { echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP :"; echo "$LINT"; exit 1; }
[ "$(php $V/database/tests/check-load.php 2>&1)" = OK ] || { echo "UNE CLASSE NE SE CHARGE PAS - STOP"; exit 1; }
sql() { $M -N -e "SET time_zone = '+00:00'; $1"; }
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='022_storage_levels'")" = 1 ] || { echo "migration 022_storage_levels non appliquee - STOP"; exit 1; }
[ "$(sql "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='voidstation' AND TRIGGER_NAME='stations_guard_storage'")" = 1 ] \
  || { echo "declencheur stations_guard_storage absent : grants/022_storage_levels.sql non applique - STOP"; exit 1; }
grep -q "'storage_upgrade'" $V/app/Game/Station.php && [ -s $V/app/Game/StorageRules.php ] || { echo "le code deploye n'est pas la version 0.2-7 - STOP"; exit 1; }
COST=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_create_cost'")
SHD=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_share_min_days'")
[ -n "$COST" ] && [ -n "$SHD" ] || { echo "reglages des guildes illisibles - STOP"; exit 1; }
[ "$COST" -le 190 ] || { echo "cout de creation $COST > 190 : adapter le test - STOP"; exit 1; }

TEST_USERS="SELECT id FROM users WHERE username LIKE 'zz\_test\_%'"
purge() {
  sql "DELETE FROM guild_ledger_entries WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_wallets WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_log WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_requests WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS)) OR user_id IN ($TEST_USERS);
       DELETE FROM guild_members WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS)) OR user_id IN ($TEST_USERS);
       DELETE FROM guilds WHERE created_by IN ($TEST_USERS);
       DELETE FROM notifications WHERE user_id IN ($TEST_USERS);
       DELETE FROM notification_prefs WHERE user_id IN ($TEST_USERS);
       DELETE FROM game_events WHERE user_id IN ($TEST_USERS);
       DELETE FROM station_events WHERE user_id IN ($TEST_USERS);
       DELETE FROM ledger_entries WHERE user_id IN ($TEST_USERS);
       DELETE FROM wallets WHERE user_id IN ($TEST_USERS);
       DELETE FROM station_pauses WHERE user_id IN ($TEST_USERS);
       DELETE FROM station_faults WHERE user_id IN ($TEST_USERS);
       DELETE FROM stations WHERE user_id IN ($TEST_USERS);
       DELETE FROM users WHERE username LIKE 'zz\_test\_%';"
}
purge
cleanup() {
  purge
  if [ -s "$T/inattendu" ]; then echo "--- sorties inattendues (premieres lignes, par nombre) :"; sort "$T/inattendu" | uniq -c | sort -rn | head -n 5; fi
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), guildes de test $(sql "SELECT COUNT(*) FROM guilds WHERE name LIKE 'Zz %'")"
}
trap cleanup EXIT

yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
mk() { # pseudo [broken] -> id (joueur actif, 200 metal ; relais repare sauf « broken »)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  [ "${2:-}" = broken ] || sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE user_id=$id"
  setmetal "$id" 200
  echo "$id"
}
metal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
setmetal() { # uid montant : ajustement au registre (signe) jusqu'au montant voulu
  # cle unique tiree au hasard : un compteur ne survit pas aux sous-shells $(...) (cle reutilisee = conflit d'idempotence)
  local d k; d=$(( $2 - $(metal $1) )); k=$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
  [ "$d" -eq 0 ] && return 0
  [ "$($LCLI apply "$1" "$d" adjustment "zz-test-$1-$k" | cut -c1-2)" = OK ] || { echo "setmetal $1 $2 : ajustement refuse - STOP" >&2; exit 1; }
}
lvl() { sql "SELECT CONCAT(storage_level, '/', IFNULL(storage_target, '-'), '/', storage_ready_at IS NOT NULL) FROM stations WHERE user_id=$1"; }
debits() { sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1 AND reason='storage_upgrade'"; }
# Valeur d'une cle dans la derniere sortie JSON (« OK {...} ») d'un fichier ou d'une variable
jf() { php -r '$s=(string)file_get_contents($argv[1]);$s=preg_replace("/^OK /","",trim($s));$d=json_decode($s,true);foreach(explode(".",$argv[2]) as $k){$d=(is_array($d)&&array_key_exists($k,$d))?$d[$k]:null;}echo is_bool($d)?($d?"true":"false"):(is_scalar($d)?$d:($d===null?"null":json_encode($d)));' "$1" "$2"; }
js() { local f=$T/js; printf '%s' "$1" > "$f"; jf "$f" "$2"; }
finish() { sql "UPDATE stations SET storage_ready_at = UTC_TIMESTAMP() - INTERVAL ${2:-5} SECOND WHERE user_id=$1 AND storage_target IS NOT NULL"; }
# Niveau 2 par le vrai chemin (paiement, travaux, fin a la lecture), puis le metal voulu
to2() { $SCLI storage_upgrade "$1" >/dev/null; finish "$1"; $SCLI state "$1" >/dev/null; setmetal "$1" "$2"; }
ledgerclean() { local n=0 u; for u in "$@"; do [ "$($LCLI verify "$u")" = CLEAN ] || n=$((n+1)); done; echo $n; }

SNAP=$(sql "SELECT @@innodb_snapshot_isolation" 2>/dev/null || echo "?")
echo "=== Lot 0.2-7 : niveaux du stock ($(hostname), innodb_snapshot_isolation=$SNAP)"

# ===================================================== 1. Depart et refus
A=$(mk zz_test_sa)
S=$($SCLI state $A)
check "etat de depart : niveau 1 sur 4, capacite 200, prochain niveau 2 (400) pour 150 metal et 1800 s, aucun travaux" \
  "1/4/200/2/400/150/1800/null/0" \
  "$(js "$S" storage.tier)/$(js "$S" storage.tier_max)/$(js "$S" capacity)/$(js "$S" storage.next_tier)/$(js "$S" storage.next_capacity)/$(js "$S" storage.upgrade_cost)/$(js "$S" storage.upgrade_seconds)/$(js "$S" storage.works_tier)/$(js "$S" storage.works_left)"
B=$(mk zz_test_sb broken)
check "relais casse : refus relay_not_ready, rien debite, aucun travaux" "ERR relay_not_ready/200/0/1/-/0" \
  "$($SCLI storage_upgrade $B)/$(metal $B)/$(debits $B)/$(lvl $B)"
C=$(mk zz_test_sc); setmetal $C 149
check "solde insuffisant (149 < 150) : refus, rien debite, aucun travaux, registre intact" "ERR insufficient_funds/149/0/1/-/0/0" \
  "$($SCLI storage_upgrade $C)/$(metal $C)/$(debits $C)/$(lvl $C)/$(ledgerclean $C)"

# ===================================================== 2. Agrandissement, double clic, rafale
S=$($SCLI storage_upgrade $A)
check "agrandissement : accepte, metal 200 -> 50, travaux vers le niveau 2, capacite encore 200" "OK/false/50/2/400/200/1/2/1" \
  "${S:0:2}/$(js "$S" already)/$(metal $A)/$(js "$S" storage.works_tier)/$(js "$S" storage.works_capacity)/$(js "$S" capacity)/$(lvl $A)"
WL=$(js "$S" storage.works_left)
check "duree des travaux decidee par le serveur : 1800 s (a 5 s pres)" oui "$(yn test "$WL" -ge 1795 -a "$WL" -le 1800)"
check "une seule ecriture au registre : -150, motif storage_upgrade, cle stor:<joueur>:2, ref station/storage" "1/-150/stor:$A:2/station/storage" \
  "$(debits $A)/$(sql "SELECT CONCAT(delta, '/', idem_key, '/', ref_type, '/', ref_id) FROM ledger_entries WHERE user_id=$A AND reason='storage_upgrade'")"
check "journal : fait storage_upgrade (niveau vise 2, cout 150) sous la cle du registre" "2/150" \
  "$(sql "SELECT CONCAT(v1, '/', v2) FROM game_events WHERE user_id=$A AND type='storage_upgrade' AND dedupe_key='stor:$A:2'")"
S=$($SCLI storage_upgrade $A)
check "double clic : deja en cours (already=true), aucun second debit, metal 50" "true/1/50" "$(js "$S" already)/$(debits $A)/$(metal $A)"
check "pendant les travaux : pas de prochain niveau propose" "null/null" "$($SCLI state $A > $T/s; jf $T/s storage.next_tier)/$(jf $T/s storage.upgrade_cost)"
R=$(mk zz_test_sr)
for i in 1 2 3 4 5 6 7 8 9 10; do ( $SCLI storage_upgrade $R > $T/r$i 2>&1 ) & done; wait
NFALSE=$(grep -l '"already":false' $T/r* | wc -l); NTRUE=$(grep -l '"already":true' $T/r* | wc -l)
for f in $(grep -L '^OK' $T/r*); do head -n 1 "$f" | cut -c1-160 >> "$T/inattendu"; done
check "rafale de 10 demandes simultanees : 10 reponses OK, une seule a debite (1 false, 9 true)" "10/1/9" "$(grep -l '^OK' $T/r* | wc -l)/$NFALSE/$NTRUE"
check "... un seul debit, metal 50, travaux vers 2, registre intact" "1/50/1/2/1/0" "$(debits $R)/$(metal $R)/$(lvl $R)/$(ledgerclean $R)"

# ===================================================== 3. Fin des travaux, capacite effective, cron, niveau maximal
finish $A 120; READY=$(sql "SELECT UNIX_TIMESTAMP(storage_ready_at) FROM stations WHERE user_id=$A")
S=$($SCLI state $A)
check "fin des travaux constatee a la lecture : niveau 2, capacite 400, travaux effaces, prochain niveau 3 (700) pour 350 et 7200 s" \
  "2/400/null/0/3/700/350/7200/2/-/0" \
  "$(js "$S" storage.tier)/$(js "$S" capacity)/$(js "$S" storage.works_tier)/$(js "$S" storage.works_left)/$(js "$S" storage.next_tier)/$(js "$S" storage.next_capacity)/$(js "$S" storage.upgrade_cost)/$(js "$S" storage.upgrade_seconds)/$(lvl $A)"
check "journal : fait storage_upgraded (niveau 2, capacite 400) date de la FIN des travaux, pas de la lecture" "2/400/$READY" \
  "$(sql "SELECT CONCAT(v1, '/', v2, '/', UNIX_TIMESTAMP(occurred_at)) FROM game_events WHERE user_id=$A AND type='storage_upgraded'")"
check "notification storage_upgraded (info, niveau 2, capacite 400), une seule meme apres deux lectures" "info/2/400/1" \
  "$($SCLI state $A >/dev/null; sql "SELECT CONCAT(priority, '/', p1, '/', p2) FROM notifications WHERE user_id=$A AND kind='storage_upgraded'")/$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$A AND kind='storage_upgraded'")"
E=$(mk zz_test_se); $SCLI storage_upgrade $E >/dev/null; finish $E
OUT=$($LCLI apply $E 300 adjustment "zz-test-$E-eff" 2>&1)
check "travaux finis mais jamais relus : un credit de 300 (50 -> 350 > 200) passe, la capacite effective est deja 400" "OK/350/1/2/1" \
  "${OUT:0:2}/$(metal $E)/$(lvl $E)"
check "... au-dela de 400 : refus over_capacity" "over_capacity/350" "$($LCLI apply $E 60 adjustment "zz-test-$E-eff2" 2>&1 | grep -o over_capacity | head -n1)/$(metal $E)"
F=$(mk zz_test_sf); $SCLI storage_upgrade $F >/dev/null; finish $F 30
COUT=$(runuser -u vs-game -- php $V/app/cron.php 2>&1 | tail -n 1)
check "cron : les travaux finis sont regles sans le joueur (niveau 2, journal, notification) ; resume « stocks= »" "2/-/0/1/1/oui" \
  "$(lvl $F)/$(sql "SELECT COUNT(*) FROM game_events WHERE user_id=$F AND type='storage_upgraded'")/$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$F AND kind='storage_upgraded'")/$(yn grep -q -E 'stocks=[1-9]' <<<"$COUT")"
check "... le cron ne touche pas aux travaux non finis (joueur R, travaux en cours)" "1/2/1" "$(lvl $R)"
X=$(mk zz_test_sx); to2 $X 350
$SCLI storage_upgrade $X >/dev/null; finish $X; $SCLI state $X >/dev/null; setmetal $X 700
$SCLI storage_upgrade $X >/dev/null; finish $X; S=$($SCLI state $X)
check "trois agrandissements successifs : niveau 4, capacite 1000, aucun prochain niveau, 3 debits (150, 350, 650)" "4/1000/null/null/3/1150" \
  "$(js "$S" storage.tier)/$(js "$S" capacity)/$(js "$S" storage.next_tier)/$(js "$S" storage.upgrade_cost)/$(debits $X)/$(sql "SELECT -SUM(delta) FROM ledger_entries WHERE user_id=$X AND reason='storage_upgrade'")"
setmetal $X 900
check "niveau maximal : refus storage_max, rien debite, niveau 4" "ERR storage_max/900/3/4/-/0" "$($SCLI storage_upgrade $X)/$(metal $X)/$(debits $X)/$(lvl $X)"

# ===================================================== 4. Ce qui depend de la capacite suit le niveau DU joueur
P=$(mk zz_test_sp); to2 $P 380
Q=$(mk zz_test_sq); setmetal $Q 180
for u in $P $Q; do sql "UPDATE stations SET extractor_active=1, extractor_started_at=UTC_TIMESTAMP() - INTERVAL 40 MINUTE, last_extracted_at=UTC_TIMESTAMP() - INTERVAL 40 MINUTE, battery_at=UTC_TIMESTAMP() WHERE user_id=$u"; done
$SCLI state $P > $T/p; $SCLI state $Q > $T/q
check "extraction de 40 min (80 unites) : niveau 2 rempli a 400, niveau 1 a 200 ; les deux pleins, en veille" "400/400/true/200/200/true" \
  "$(metal $P)/$(jf $T/p capacity)/$(jf $T/p extractor.full)/$(metal $Q)/$(jf $T/q capacity)/$(jf $T/q extractor.full)"
check "... veille du joueur Q ouverte avec sa capacite (fait storage_full, v1 = 200)" "1/200" \
  "$(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$Q AND paused_until IS NULL")/$(sql "SELECT v1 FROM game_events WHERE user_id=$Q AND type='storage_full' ORDER BY id DESC LIMIT 1")"
K=$(mk zz_test_sk); to2 $K 250
sql "UPDATE stations SET extractor_active=1, extractor_started_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE, last_extracted_at=UTC_TIMESTAMP() - INTERVAL 1 MINUTE, battery_at=UTC_TIMESTAMP() WHERE user_id=$K"
S=$($SCLI state $K)
check "niveau 2 avec 250 metal (plus que 200, moins que 400) : ni plein ni en veille, aucune periode de veille ouverte" "false/false/0" \
  "$(js "$S" extractor.full)/$(js "$S" extractor.paused)/$(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$K")"
S=$($SCLI storage_upgrade $Q)
check "stock plein et en veille : payer l'agrandissement libere de la place et ferme la veille aussitot" "50/false/false/0" \
  "$(metal $Q)/$(js "$S" extractor.full)/$(js "$S" extractor.paused)/$(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$Q AND paused_until IS NULL")"
H=$(mk zz_test_sh); to2 $H 395
$SCLI event_open $H manual >/dev/null; sql "UPDATE station_events SET target=7 WHERE user_id=$H AND status='open'"
$SCLI calibrate $H 7 >/dev/null; $SCLI state $H >/dev/null
check "prime d'evenement plafonnee a la place du niveau 2 : 395 - 5 (essai) + 10 (prime) = 400 (au niveau 1 : aucune prime)" "400/10" \
  "$(metal $H)/$(sql "SELECT IFNULL(SUM(delta), 0) FROM ledger_entries WHERE user_id=$H AND reason='event_bonus'")"
D=$(mk zz_test_sd); to2 $D 350
$GCLI create $D "Zz Stock" open >/dev/null; GD=$(sql "SELECT guild_id FROM guild_members WHERE user_id=$D")
$GCLI donate $D 100 "zz25-don-$D-0000000001" >/dev/null; setmetal $D 350
sql "UPDATE guild_members SET joined_at = UTC_TIMESTAMP() - INTERVAL $((SHD + 1)) DAY WHERE guild_id=$GD"
$GCLI leave $D >/dev/null
check "dissolution : la part tient dans la place du niveau 2 du joueur (350 + 50 = 400), 50 perdus et annonces" "50/400/50/50" \
  "$(sql "SELECT IFNULL(SUM(delta), 0) FROM ledger_entries WHERE user_id=$D AND reason='guild_dissolve_share'")/$(metal $D)/$(sql "SELECT p2 FROM notifications WHERE user_id=$D AND kind='guild_dissolved'")/$(sql "SELECT p3 FROM notifications WHERE user_id=$D AND kind='guild_dissolved'")"

# ===================================================== 5. HTTP et HQ
HDR=$T/h; BODY=$T/b
CURLO=(--resolve voidstation.shendow.fr:80:127.0.0.1 -H 'X-Forwarded-Proto: https' -H 'Accept: application/json'
   -H 'X-Requested-With: XMLHttpRequest' -H 'Origin: https://voidstation.shendow.fr' -H 'Sec-Fetch-Site: same-origin')
COOKIE=""; CSRF=""; CODE=""
req() {
  local a=("${CURLO[@]}" -s -m 20 -D "$HDR" -o "$BODY" -w '%{http_code}' -X "$1")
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
jv() { jf "$BODY" "$1"; }
W=$(mk zz_test_sw)
sql "DELETE FROM rate_limits WHERE bucket LIKE 'game:%'"
req GET /api/session; req POST /api/login '{"identifier":"zz_test_sw","password":"Un-Mot-De-Passe-Solide-42"}'; req GET /api/session
req GET /api/station
check "HTTP GET /api/station : bloc « storage » (niveau 1, prochain 2 pour 150)" "200/1/2/150" "$CODE/$(jv storage.tier)/$(jv storage.next_tier)/$(jv storage.upgrade_cost)"
req POST /api/station/storage '{"level":4,"cost":0,"seconds":1,"tier":4}'
check "HTTP POST /api/station/storage avec un corps truque : ignore, le serveur debite 150 et vise le niveau 2 pour 1800 s" "200/false/2/50/-150" \
  "$CODE/$(jv already)/$(jv storage.works_tier)/$(jv metal)/$(sql "SELECT delta FROM ledger_entries WHERE user_id=$W AND reason='storage_upgrade'")"
check "... travaux d'environ 1800 s (pas 1 s)" oui "$(yn test "$(jv storage.works_left)" -ge 1795)"
req POST /api/station/storage
check "HTTP double envoi : 200, already=true, un seul debit" "200/true/1" "$CODE/$(jv already)/$(debits $W)"
req GET /api/wallet
check "HTTP /api/wallet : capacite du joueur (200 pendant les travaux)" "200/200" "$CODE/$(jv capacity)"
finish $W; req GET /api/wallet
check "... 400 des que les travaux sont finis, avant meme une lecture de la station" "200/400" "$CODE/$(jv capacity)"
SAVEC=$CSRF; CSRF=""; req POST /api/station/storage
check "HTTP sans jeton CSRF : refuse (419), aucun second debit" "419/1" "$CODE/$(debits $W)"
COOKIE=""; CSRF=""; req GET /api/session; req POST /api/station/storage
check "HTTP sans connexion (session neuve, jeton valide) : refuse (401)" 401 "$CODE"
HQR=$(runuser -u vs-hq -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","hq");define("LOG_CHANNEL","hq");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/hq/.env");
  $r=App\Core\Db::one("SELECT s.storage_level, s.storage_target FROM users u LEFT JOIN stations s ON s.user_id = u.id WHERE u.id = ?",['"$A"']);echo $r["storage_level"]."/".($r["storage_target"]??"-");
  try{App\Core\Db::exec("UPDATE stations SET storage_level = storage_level WHERE user_id = 0");echo "/ecrit";}catch(Throwable $e){echo "/refuse";}' 2>&1)
check "HQ (compte void_hq) : lit le niveau du stock du joueur A, ne peut pas l'ecrire" "2/-/refuse" "$HQR"

# ===================================================== 6. Toute la base
ALLU="$A $B $C $R $E $F $X $P $Q $K $H $D $W"
check "registres signes des joueurs du test : tous intacts" 0 "$(ledgerclean $ALLU)"
OUT=$($JCLI verify 2>&1); RC=$?
check "cli_journal.php verify : conforme, aucun agrandissement incoherent, aucune station au niveau non paye" "0/oui/oui" \
  "$RC/$(yn grep -q '^OK ' <<<"$OUT")/$(yn grep -q 'agrandissements du stock incoherents 0, stations au niveau non paye 0' <<<"$OUT")"
# Le controle detecte bien un niveau monte sans paiement (ecrit par root : le declencheur ne garde que le compte du jeu)
Z=$(mk zz_test_sz); sql "UPDATE stations SET storage_level = 2 WHERE user_id=$Z"
OUT=$($JCLI verify 2>&1); RC=$?
check "... et il detecte un niveau monte sans paiement (code 1, « stations au niveau non paye 1 »)" "1/oui" \
  "$RC/$(yn grep -q 'stations au niveau non paye 1' <<<"$OUT")"
sql "UPDATE stations SET storage_level = 1 WHERE user_id=$Z"
check "journal applicatif : aucune erreur « storage_settle_failed » ni « station_error » pendant ce test" 0 \
  "$(grep -c -E "storage_settle_failed|\"station_error\".*\"user\":($(echo $ALLU | tr ' ' '|'))[,}]" $V/storage/logs/game/app.log 2>/dev/null || true)"
