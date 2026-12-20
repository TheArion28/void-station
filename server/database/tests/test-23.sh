#!/bin/bash
# Lot 0.2-6 : critere de sortie de l'Alpha 0.2 (cahier V1.5 §14) « deux membres contribuent simultanement sans duplication ».
# Plusieurs membres DIFFERENTS d'une meme guilde agissent en meme temps (processus paralleles, vraie base MariaDB) :
#   1. dons simultanes de 4 membres (20 dons) ; meme identifiant de don chez deux joueurs ;
#   2. dons simultanes avec de l'extraction en attente chez chaque membre (le don inscrit d'abord l'extraction : autre ordre de verrous) ;
#   3. evenement du reacteur : analyses simultanees (deux fois par membre), installations simultanees (fondateur et officier) ;
#   4. dons pendant une dissolution par la moderation (passage en « dissolving » puis partage par le cron, en pleine rafale).
# Invariants verifies a chaque etape : aucun don perdu ni double, registres signes intacts (joueurs et guilde), aucun solde negatif,
# le metal ne se cree pas (stock de la guilde = dons recus ; parts versees <= stock), aucune erreur autre que les refus prevus.
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -"), APRES le deploiement du lot 0.2-6 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-23.sh)
# Comptes de test : zz_test_* (joueurs et guildes, supprimes a la fin avec stocks, registres, evenements et notifications).
# Reglages : guild_reactor_base et guild_reactor_step sont abaisses le temps de la section 3 (objectif atteignable avec les dons du
# test), puis REMIS a leur valeur de depart, meme en cas d'arret (trap). Aucun autre reglage n'est touche.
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
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='021_guild_lifecycle'")" = 1 ] || { echo "migration 021_guild_lifecycle non appliquee - STOP"; exit 1; }
grep -q "'donate' => Station::run" $V/database/tests/guild-cli.php || { echo "guild-cli.php n'est pas la version 0.2-6 (commande donate absente) - STOP"; exit 1; }
COST=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_create_cost'")
DCAP=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_donation_daily_cap'")
MAXM=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_max_members'")
RB0=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_base'")
RS0=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_step'")
RAGE=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_min_age_days'")
SHD=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_share_min_days'")
[ -n "$COST" ] && [ -n "$DCAP" ] && [ -n "$RB0" ] && [ -n "$RS0" ] && [ -n "$RAGE" ] && [ -n "$SHD" ] || { echo "reglages des guildes illisibles - STOP"; exit 1; }
[ "$COST" -le 190 ] || { echo "cout de creation $COST > 190 : adapter le test - STOP"; exit 1; }
[ "$DCAP" -ge 100 ] || { echo "plafond de dons $DCAP < 100 : le test donne 100 par membre - STOP"; exit 1; }
[ "$MAXM" -ge 5 ] || { echo "limite de membres $MAXM < 5 - STOP"; exit 1; }
CAPJ=$(runuser -u vs-game -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","game");define("LOG_CHANNEL","game");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/game/.env");echo App\Game\StorageRules::capacity(1);')
[ "$CAPJ" -ge 200 ] 2>/dev/null || { echo "capacite des joueurs illisible ou < 200 ($CAPJ) - STOP"; exit 1; }

TEST_USERS="SELECT id FROM users WHERE username LIKE 'zz\_test\_%'"
purge() {
  sql "DELETE FROM guild_unlocks WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_event_analyses WHERE event_id IN (SELECT id FROM guild_events WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS))) OR user_id IN ($TEST_USERS);
       DELETE FROM guild_events WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM hq_dissolve_requests WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_ledger_entries WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_wallets WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_log WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS));
       DELETE FROM guild_requests WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS)) OR user_id IN ($TEST_USERS);
       DELETE FROM guild_members WHERE guild_id IN (SELECT id FROM guilds WHERE created_by IN ($TEST_USERS)) OR user_id IN ($TEST_USERS);
       DELETE FROM guilds WHERE created_by IN ($TEST_USERS);
       DELETE FROM notifications WHERE user_id IN ($TEST_USERS);
       DELETE FROM game_events WHERE user_id IN ($TEST_USERS);
       DELETE FROM ledger_entries WHERE user_id IN ($TEST_USERS);
       DELETE FROM wallets WHERE user_id IN ($TEST_USERS);
       DELETE FROM station_pauses WHERE user_id IN ($TEST_USERS);
       DELETE FROM stations WHERE user_id IN ($TEST_USERS);
       DELETE FROM users WHERE username LIKE 'zz\_test\_%';"
}
purge
cleanup() {
  sql "UPDATE game_tunables SET int_value = $RB0 WHERE name = 'guild_reactor_base'; UPDATE game_tunables SET int_value = $RS0 WHERE name = 'guild_reactor_step'"
  purge
  if [ -s "$T/inattendu" ]; then echo "--- sorties inattendues (premieres lignes, par nombre) :"; sort "$T/inattendu" | uniq -c | sort -rn | head -n 5; fi
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- reglages remis : reacteur $(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_base'") + $(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_step'") par membre (depart $RB0 + $RS0)"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), guildes de test $(sql "SELECT COUNT(*) FROM guilds WHERE name LIKE 'Zz %'")"
}
trap cleanup EXIT

yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
gmaker() { # pseudo -> id (joueur actif, relais repare, 200 metal)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE user_id=$id"
  $LCLI apply "$id" 160 adjustment "zz-test-$id-m" >/dev/null
  echo "$id"
}
did() { printf 'zz23-%s-%010d' "$1" "$2"; }              # identifiant de don valide (16 a 40 caracteres)
metal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
gmetal() { sql "SELECT IFNULL((SELECT metal FROM guild_wallets WHERE guild_id=$1), -1)"; }
gof() { sql "SELECT IFNULL((SELECT guild_id FROM guild_members WHERE user_id=$1), 0)"; }
gstat() { sql "SELECT status FROM guilds WHERE id=$1"; }
gverify() { runuser -u vs-game -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","game");define("LOG_CHANNEL","game");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/game/.env");$e=App\Game\GuildLedger::verify('"$1"');echo $e===[]?"CLEAN":implode(",",$e);'; }
allclean() { # uids... -> nombre de registres de joueur NON intacts
  local n=0 u; for u in "$@"; do [ "$($LCLI verify "$u")" = CLEAN ] || n=$((n+1)); done; echo $n
}
# Lance en parallele les commandes du fichier $1 (une par ligne : NOM COMMANDE...), sorties dans $T/<NOM>
burst() {
  local name cmd
  while read -r name cmd; do ( eval "$cmd" > "$T/$name" 2>&1 ) & done < "$1"
  wait
}
nok() { grep -l '^OK' "$T"/$1 2>/dev/null | wc -l; }                 # sorties « OK » parmi les fichiers $1 (motif)
nerr() { grep -l "^ERR $2\$" "$T"/$1 2>/dev/null | wc -l; }          # sorties « ERR <code> »
nother() { # sorties ni OK ni un refus prevu ; leur premiere ligne est gardee pour le bilan de fin (cause d'un echec)
  local f n=0
  for f in $(grep -L -E "^OK|^ERR ($2)\$" "$T"/$1 2>/dev/null); do n=$((n+1)); head -n 1 "$f" | cut -c1-160 >> "$T/inattendu"; done
  echo $n
}

SNAP=$(sql "SELECT @@innodb_snapshot_isolation" 2>/dev/null || echo "?")
echo "=== Lot 0.2-6 : acces simultanes de plusieurs membres ($(hostname), plafond de dons $DCAP, capacite $CAPJ, innodb_snapshot_isolation=$SNAP)"
A=$(gmaker zz_test_ca); B=$(gmaker zz_test_cb); C=$(gmaker zz_test_cc); D=$(gmaker zz_test_cd); E=$(gmaker zz_test_ce)
$GCLI create $A "Zz Concurrence" open >/dev/null; GA=$(gof $A)
for u in $B $C $D $E; do $GCLI join $u $GA >/dev/null; done
$GCLI role $A $B officer >/dev/null
check "preparation : guilde de 5 membres (fondateur, 1 officier, 3 membres), stock vide" "5/0/officer" \
  "$(sql "SELECT COUNT(*) FROM guild_members WHERE guild_id=$GA")/$(gmetal $GA | sed 's/^-1$/0/')/$(sql "SELECT role FROM guild_members WHERE user_id=$B")"

# ===================================================== 1. Dons simultanes de quatre membres differents
: > $T/plan1
for u in $B $C $D $E; do for i in 1 2 3 4 5; do echo "d1_${u}_$i $GCLI donate $u 10 $(did "u$u" $i)" >> $T/plan1; done; done
burst $T/plan1
check "20 dons simultanes (4 membres x 5) : tous acceptes" "20/0" "$(nok 'd1_*')/$(nother 'd1_*' 'x')"
check "... stock de la guilde : 200 (20 x 10), 20 ecritures, numerotees 1 a 20 sans trou" "200/20/1/20/20" \
  "$(gmetal $GA)/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$GA")/$(sql "SELECT MIN(seq) FROM guild_ledger_entries WHERE guild_id=$GA")/$(sql "SELECT MAX(seq) FROM guild_ledger_entries WHERE guild_id=$GA")/$(sql "SELECT COUNT(DISTINCT seq) FROM guild_ledger_entries WHERE guild_id=$GA")"
check "... chaque membre : 200 -> 150, 5 debits « guild_donation »" "150/150/150/150/5/5/5/5" \
  "$(metal $B)/$(metal $C)/$(metal $D)/$(metal $E)/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$B AND reason='guild_donation'")/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$C AND reason='guild_donation'")/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$D AND reason='guild_donation'")/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$E AND reason='guild_donation'")"
check "... registre signe de la guilde intact ; registres des 4 membres intacts" "CLEAN/0" "$(gverify $GA)/$(allclean $B $C $D $E)"
check "... chaque credit de la guilde a son debit chez le joueur (meme cle)" 0 \
  "$(sql "SELECT COUNT(*) FROM guild_ledger_entries g WHERE g.guild_id=$GA AND NOT EXISTS (SELECT 1 FROM ledger_entries l WHERE l.user_id=g.actor_id AND l.idem_key=g.idem_key AND l.delta=-g.delta)")"

# Meme identifiant de don chez deux joueurs : deux dons distincts (les cles sont propres a chaque joueur), jamais confondus
SAME=$(did same 1)
printf 'd1s_b %s donate %s 5 %s\nd1s_c %s donate %s 5 %s\n' "$GCLI" $B "$SAME" "$GCLI" $C "$SAME" > $T/plan1s
burst $T/plan1s
check "meme identifiant envoye en meme temps par deux membres : deux dons de 5, un par joueur" "2/210/145/145" \
  "$(nok 'd1s_*')/$(gmetal $GA)/$(metal $B)/$(metal $C)"
check "... et chacun rejoue le sien sans rien payer de plus (rejeu idempotent)" "OK/OK/210/145/145" \
  "$($GCLI donate $B 5 $SAME | cut -c1-2)/$($GCLI donate $C 5 $SAME | cut -c1-2)/$(gmetal $GA)/$(metal $B)/$(metal $C)"

# ===================================================== 2. Dons simultanes avec de l'extraction en attente
# Chaque membre a l'extracteur lance depuis 40 minutes : le don inscrit d'abord cette extraction (portefeuille verrouille AVANT la
# guilde), alors que la dissolution et l'installation verrouillent la guilde d'abord. Les reprises sur interblocage doivent suffire.
for u in $B $C $D $E; do
  $SCLI extract $u >/dev/null
  sql "UPDATE stations SET extractor_started_at = UTC_TIMESTAMP() - INTERVAL 40 MINUTE, last_extracted_at = UTC_TIMESTAMP() - INTERVAL 40 MINUTE WHERE user_id=$u"
done
X0=$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id IN ($B,$C,$D,$E) AND reason='extraction'")
G0=$(gmetal $GA)
: > $T/plan2
for u in $C $D $E; do for i in 1 2 3 4 5; do echo "d2_${u}_$i $GCLI donate $u 9 $(did "x$u" $i)" >> $T/plan2; done; done
for i in 1 2 3 4; do echo "d2_${B}_$i $GCLI donate $B 10 $(did "x$B" $i)" >> $T/plan2; done
burst $T/plan2
# Plafond : B a donne 55 (5x10 + 5), C 55 aussi ; D et E 50. Dons de 9 x 5 = 45 : C passerait a 100, D et E a 95 ; B 4 x 10 = 40 -> 95.
check "19 dons simultanes, extraction en attente chez chacun : tous acceptes, aucune erreur" "19/0" "$(nok 'd2_*')/$(nother 'd2_*' 'x')"
check "... la guilde a recu exactement 175 (3 x 45 + 40)" "$((G0 + 175))" "$(gmetal $GA)"
check "... l'extraction de chaque membre a ete inscrite (au moins une ecriture de plus par membre)" oui \
  "$(yn test "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id IN ($B,$C,$D,$E) AND reason='extraction'")" -ge $((X0 + 4)))"
check "... registres des membres et de la guilde intacts ; portefeuille = somme du registre" "CLEAN/0/0" \
  "$(gverify $GA)/$(allclean $B $C $D $E)/$(sql "SELECT COUNT(*) FROM wallets w WHERE w.user_id IN ($B,$C,$D,$E) AND (w.metal <> (SELECT SUM(delta) FROM ledger_entries l WHERE l.user_id=w.user_id) OR w.metal > $CAPJ)")"
check "... plafond respecte sous rafale : aucun membre au-dela de $DCAP donnes en 24 h" 0 \
  "$(sql "SELECT COUNT(*) FROM (SELECT user_id, -SUM(delta) AS g FROM ledger_entries WHERE user_id IN ($B,$C,$D,$E) AND reason='guild_donation' GROUP BY user_id) t WHERE t.g > $DCAP")"
: > $T/plan2b
for i in 1 2 3; do echo "d2b_$i $GCLI donate $C 1 $(did "cap$C" $i)" >> $T/plan2b; done
burst $T/plan2b
check "C a donne 100 : 3 dons simultanes de 1 refuses (donation_cap), rien d'ecrit" "0/3/$((G0 + 175))" "$(nok 'd2b_*')/$(nerr 'd2b_*' donation_cap)/$(gmetal $GA)"

# ===================================================== 3. Evenement du reacteur : analyses et installations simultanees
sql "UPDATE guilds SET created_at = UTC_TIMESTAMP() - INTERVAL $((RAGE + 1)) DAY WHERE id=$GA"
sql "UPDATE game_tunables SET int_value = 100 WHERE name = 'guild_reactor_base'; UPDATE game_tunables SET int_value = 20 WHERE name = 'guild_reactor_step'"
EV=$($GCLI event_open $GA | sed -n 's/^OK \([0-9]*\)$/\1/p')
check "evenement ouvert (guilde agee de $((RAGE + 1)) jours) ; objectif fige 5 actifs -> 180 metal, 3 analyses" "oui/5/180/3" \
  "$(yn test -n "$EV")/$(sql "SELECT effective_members FROM guild_events WHERE id=${EV:-0}")/$(sql "SELECT metal_target FROM guild_events WHERE id=${EV:-0}")/$(sql "SELECT analyses_target FROM guild_events WHERE id=${EV:-0}")"
: > $T/plan3
for u in $A $B $C $D $E; do echo "an_${u}_1 $GCLI analyze $u" >> $T/plan3; echo "an_${u}_2 $GCLI analyze $u" >> $T/plan3; done
burst $T/plan3
check "10 analyses simultanees (chaque membre deux fois) : 5 acceptees, 5 « already_analyzed », 5 lignes" "5/5/0/5" \
  "$(nok 'an_*')/$(nerr 'an_*' already_analyzed)/$(nother 'an_*' 'already_analyzed')/$(sql "SELECT COUNT(*) FROM guild_event_analyses WHERE event_id=${EV:-0}")"
GI=$(gmetal $GA)
: > $T/plan4
for i in 1 2 3; do echo "in_a_$i $GCLI install $A" >> $T/plan4; echo "in_b_$i $GCLI install $B" >> $T/plan4; done
echo "in_c_1 $GCLI install $C" >> $T/plan4
burst $T/plan4
check "7 installations simultanees (fondateur x3, officier x3, membre x1) : une seule reussit" 1 "$(nok 'in_*')"
check "... le membre simple est refuse (forbidden_role) ; les autres refus sont « no_guild_event » (plus d'evenement ouvert)" "1/0" \
  "$(nerr 'in_c_*' forbidden_role)/$(nother 'in_[ab]_*' 'no_guild_event')"
check "... une seule ecriture « reactor_install » de 180, stock $GI -> $((GI - 180)), 2 deblocages, evenement reussi" "1/180/$((GI - 180))/2/succeeded" \
  "$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$GA AND reason='reactor_install'")/$(sql "SELECT IFNULL(-SUM(delta),0) FROM guild_ledger_entries WHERE guild_id=$GA AND reason='reactor_install'")/$(gmetal $GA)/$(sql "SELECT COUNT(*) FROM guild_unlocks WHERE guild_id=$GA")/$(sql "SELECT status FROM guild_events WHERE id=${EV:-0}")"
check "... registre de la guilde intact" CLEAN "$(gverify $GA)"
sql "UPDATE game_tunables SET int_value = $RB0 WHERE name = 'guild_reactor_base'; UPDATE game_tunables SET int_value = $RS0 WHERE name = 'guild_reactor_step'"

# ===================================================== 4. Dons pendant une dissolution par la moderation
# Seconde guilde, 4 membres de plus de $SHD jours (eligibles au partage), extraction en attente. En pleine rafale de dons, la
# moderation fait passer la guilde en « dissolving » (ce que fait l'approbation du HQ) et le cron la dissout avec partage.
F=$(gmaker zz_test_cf); G=$(gmaker zz_test_cg); H2=$(gmaker zz_test_ch); I2=$(gmaker zz_test_ci)
$GCLI create $F "Zz Course" open >/dev/null; GB=$(gof $F)
for u in $G $H2 $I2; do $GCLI join $u $GB >/dev/null; $LCLI apply "$u" -100 adjustment "zz-test-$u-low" >/dev/null; done
# G, H et I a 100 metal : leur part rentre toujours dans leur stock (le partage se verifie alors a l'unite pres)
sql "UPDATE guilds SET created_at = UTC_TIMESTAMP() - INTERVAL 30 DAY WHERE id=$GB; UPDATE guild_members SET joined_at = UTC_TIMESTAMP() - INTERVAL $((SHD + 1)) DAY WHERE guild_id=$GB"
$GCLI donate $F 20 "$(did pre$F 1)" >/dev/null
for u in $F $G $H2 $I2; do
  $SCLI extract $u >/dev/null
  sql "UPDATE stations SET extractor_started_at = UTC_TIMESTAMP() - INTERVAL 20 MINUTE, last_extracted_at = UTC_TIMESTAMP() - INTERVAL 20 MINUTE WHERE user_id=$u"
done
SUM0=$(sql "SELECT SUM(metal) FROM wallets WHERE user_id IN ($F,$G,$H2,$I2)")
GS0=$(gmetal $GB)
: > $T/plan5
# Chaque don part apres un delai tire entre 0 et 0,9 s ; la moderation agit a 0,3 s : une partie des dons arrive avant, une partie apres
for u in $F $G $H2 $I2; do for i in 1 2 3 4 5; do echo "rc_${u}_$i sleep 0.$((RANDOM % 10)); $GCLI donate $u 3 $(did "r$u" $i)" >> $T/plan5; done; done
echo "zdis sleep 0.3; $M -N -e \"UPDATE guilds SET status='dissolving' WHERE id=$GB AND status='active'; INSERT INTO guild_log (guild_id, action, detail) VALUES ($GB, 'dissolving', 'active')\"; $GCLI dissolve_due" >> $T/plan5
burst $T/plan5
ACC=$(nok 'rc_*'); REF=$(( $(nerr 'rc_*' guild_dissolving) + $(nerr 'rc_*' not_in_guild) ))
echo "       (course : $ACC don(s) avant la dissolution, $REF refuse(s) apres ; le partage depend de l'ordre reel)"
check "20 dons pendant la dissolution : chacun est accepte OU refuse proprement (guild_dissolving, not_in_guild), aucune autre erreur" "20/0" \
  "$((ACC + REF))/$(nother 'rc_*' 'guild_dissolving|not_in_guild')"
check "... le cron a dissous la guilde (sortie du cron : 1 guilde) ; plus aucun membre" "dissolved/0/OK 1" \
  "$(gstat $GB)/$(sql "SELECT COUNT(*) FROM guild_members WHERE guild_id=$GB")/$(tail -n 1 $T/zdis)"
check "... stock de la guilde : avant + dons acceptes, puis vide en UNE ecriture de dissolution, la derniere de la chaine" \
  "$((GS0 + 3 * ACC))/0/1/dissolution" \
  "$(sql "SELECT -delta FROM guild_ledger_entries WHERE guild_id=$GB AND reason='dissolution'")/$(gmetal $GB)/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$GB AND reason='dissolution'")/$(sql "SELECT reason FROM guild_ledger_entries WHERE guild_id=$GB ORDER BY seq DESC LIMIT 1")"
check "... aucun don inscrit apres la dissolution ; chaque don accepte a ses deux ecritures" "0/$ACC/$ACC" \
  "$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$GB AND reason='donation' AND seq > (SELECT seq FROM guild_ledger_entries WHERE guild_id=$GB AND reason='dissolution')")/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$GB AND reason='donation' AND idem_key LIKE 'gdon:%:zz23-r%'")/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id IN ($F,$G,$H2,$I2) AND reason='guild_donation' AND idem_key LIKE 'gdon:%:zz23-r%'")"
PAID=$(sql "SELECT IFNULL(SUM(delta),0) FROM ledger_entries WHERE user_id IN ($F,$G,$H2,$I2) AND reason='guild_dissolve_share' AND ref_id='$GB'")
STOCK=$(sql "SELECT -delta FROM guild_ledger_entries WHERE guild_id=$GB AND reason='dissolution'")
check "... parts versees ($PAID) <= stock partage ($STOCK) : le metal ne se cree pas" oui "$(yn test "$PAID" -le "${STOCK:-0}")"
check "... chaque membre eligible recoit floor(stock / 4) ; le reste de la division est perdu" "$((4 * (${STOCK:-0} / 4)))" "$PAID"
XT=$(sql "SELECT IFNULL(SUM(delta),0) FROM ledger_entries WHERE user_id IN ($F,$G,$H2,$I2) AND reason='extraction' AND created_at > UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE")
check "... conservation : metal des 4 joueurs = avant - dons acceptes + parts + extraction inscrite pendant la course" \
  "$((SUM0 - 3 * ACC + PAID + XT))" "$(sql "SELECT SUM(metal) FROM wallets WHERE user_id IN ($F,$G,$H2,$I2)")"
check "... registres des 4 joueurs et de la guilde intacts ; portefeuille = somme du registre ; aucun solde negatif" "CLEAN/0/0" \
  "$(gverify $GB)/$(allclean $F $G $H2 $I2)/$(sql "SELECT COUNT(*) FROM wallets w WHERE w.user_id IN ($F,$G,$H2,$I2) AND w.metal <> (SELECT SUM(delta) FROM ledger_entries l WHERE l.user_id=w.user_id)")"
: > $T/plan6
for u in $F $G; do echo "af_$u $GCLI donate $u 3 $(did "after$u" 1)" >> $T/plan6; done
burst $T/plan6
check "dons envoyes apres la dissolution : refuses (not_in_guild), stock et registres inchanges" "2/0/1" \
  "$(nerr 'af_*' not_in_guild)/$(gmetal $GB)/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE guild_id=$GB AND reason='dissolution'")"
check "... chaque membre a recu la notification de dissolution" 4 \
  "$(sql "SELECT COUNT(DISTINCT user_id) FROM notifications WHERE user_id IN ($F,$G,$H2,$I2) AND kind='guild_dissolved'")"

# ===================================================== 5. Depart du dernier membre par l'API : la station relue part avec la reponse
# (0.2-6 : avant, la reponse ne contenait pas la station ; l'ecran gardait l'ancien solde alors que la part etait versee)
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
jv() { php -r '$d=json_decode((string)file_get_contents($argv[1]),true);foreach(explode(".",$argv[2]) as $k){$d=(is_array($d)&&array_key_exists($k,$d))?$d[$k]:null;}echo is_bool($d)?($d?"true":"false"):(is_scalar($d)?$d:($d===null?"null":json_encode($d)));' "$BODY" "$1"; }
J=$(gmaker zz_test_cj)
$GCLI create $J "Zz Depart" open >/dev/null; GJ=$(gof $J)
$GCLI donate $J 30 "$(did "dep$J" 1)" >/dev/null
sql "UPDATE guild_members SET joined_at = UTC_TIMESTAMP() - INTERVAL $((SHD + 1)) DAY WHERE guild_id=$GJ"
sql "DELETE FROM rate_limits WHERE bucket LIKE 'game:%'"
req GET /api/session; req POST /api/login '{"identifier":"zz_test_cj","password":"Un-Mot-De-Passe-Solide-42"}'; req GET /api/session
req POST /api/guild/leave '{}'
check "dernier membre (anciennete suffisante) quitte par l'API : 200, guilde dissoute, part de 30 annoncee" "200/dissolved/30/0" \
  "$CODE/$(gstat $GJ)/$(jv dissolution.paid)/$(jv dissolution.lost)"
check "... la reponse contient la station RELUE : son metal est celui du registre (part comprise)" "$(metal $J)/$((200 - COST - 30 + 30))" \
  "$(jv station.metal)/$(metal $J)"
req POST /api/guild/leave '{}'
check "... un second depart (plus de guilde) est refuse proprement, sans station ni dissolution" "409/not_in_guild/null" "$CODE/$(jv error)/$(jv station)"

# ===================================================== 6. Toute la base
OUT=$($JCLI verify 2>&1); RC=$?
check "cli_journal.php verify (registres, dons, parts de dissolution, toute la base) : conforme" "0/oui" "$RC/$(yn grep -q '^OK ' <<<"$OUT")"
check "journal applicatif : aucune erreur « guild_dissolve_failed » pendant ce test" 0 \
  "$(grep -c "guild_dissolve_failed.*\"guild\":$GB" $V/storage/logs/game/app.log 2>/dev/null || true)"
