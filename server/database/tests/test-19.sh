#!/bin/bash
# Lot 0.2-2 : CITADEL, stock de metal de la guilde et dons plafonnes (24 h glissantes), registres signes, acces simultanes.
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -") :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-19.sh)
# Comptes de test : zz_test_* (crees en base, supprimes a la fin avec leurs guildes, stocks, registres et notifications).
# Les reglages (game_tunables) ne sont PAS modifies. La fenetre de 24 h est simulee en reculant puis en remettant EXACTEMENT les dates
# des dons d'UN compte de test (la chaine signee est reverifiee apres) ; le stock plein est essaye dans une transaction annulee.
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
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='018_citadel'")" = 1 ] || { echo "migration 018_citadel non appliquee - STOP"; exit 1; }
grep -q 'guild_donate' $V/app/Game/Station.php && [ -s $V/app/Game/GuildBank.php ] && [ -s $V/app/Game/GuildLedger.php ] \
  || { echo "le code n'est pas la version 0.2-2 (Station, GuildBank ou GuildLedger absent) - STOP"; exit 1; }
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

echo "=== Lot 0.2-2 : CITADEL et dons ($(hostname)) ; reglages : $DCAP metal par jour et par joueur, stock de guilde $GCAP"

# ===================================================== 1. Mise en place : une guilde, deux membres, un joueur hors guilde
A=$(mkuser zz_test_da); B=$(mkuser zz_test_db); C=$(mkuser zz_test_dc); X=$(mkuser zz_test_dx); Q=$(mkuser zz_test_dp)
give $A 160 d1
OUT=$($GCLI create $A "Zz Citadelle" open); GA=$(gof $A)
check "guilde fondee : son stock existe des la fondation, vide" "0/0" "$(gmetal $GA)/$(gentries $GA)"
for u in $B $C $Q; do $GCLI join $u $GA >/dev/null; done
give $B 160 d1; give $C 160 d1
login zz_test_db
req GET /api/guild
check "un membre voit la CITADEL : stock 0 / $GCAP, $DCAP a donner aujourd'hui" "0/$GCAP/$DCAP/0" "$(jv citadel.metal)/$(jv citadel.capacity)/$(jv citadel.can_give)/$(jv citadel.given_today)"

# ===================================================== 2. Refus : hors guilde, valeurs invalides
login zz_test_dx
donate 10 "$(did x 1)"
check "hors guilde : don refuse (409 not_in_guild), rien debite" "409/not_in_guild/40" "$CODE/$(err)/$(metal $X)"
req GET /api/guild
check "hors guilde : aucune CITADEL dans la vue" null "$(jv citadel)"
login zz_test_db
post /api/guild/donate "{\"amount\":\"10\",\"donation_id\":\"$(did b 1)\"}"
check "montant envoye en texte : 422" "422/invalid_value" "$CODE/$(err)"
donate 0 "$(did b 1)"; check "montant nul : 422" 422 "$CODE"
donate -5 "$(did b 1)"; check "montant negatif : 422" 422 "$CODE"
donate 10.5 "$(did b 1)"; check "montant decimal : 422" 422 "$CODE"
post /api/guild/donate '{"amount":10}'; check "sans identifiant de don : 422" 422 "$CODE"
donate 10 "court"; check "identifiant trop court : 422" 422 "$CODE"
check "apres les refus : rien ecrit (metal 200, stock 0)" "200/0/0" "$(metal $B)/$(gmetal $GA)/$(ledn $B guild_donation)"

# ===================================================== 3. Don, rejeu, conflit, plafond journalier
donate 30 "$(did b 2)"
check "don de 30 : 200 ; joueur 170, guilde 30, une ecriture de chaque cote" "200/170/30/1/1" "$CODE/$(metal $B)/$(gmetal $GA)/$(ledn $B guild_donation)/$(gentries $GA)"
check "la reponse donne la station du joueur (170) et la CITADEL (30) : deux stocks distincts" "170/30/30/70" "$(jv station.metal)/$(jv citadel.metal)/$(jv citadel.given_today)/$(jv citadel.can_give)"
check "meme cle dans les deux registres, montants opposes" "gdon:$B:$(did b 2)/-30/30" \
  "$(sql "SELECT idem_key FROM ledger_entries WHERE user_id=$B AND reason='guild_donation'")/$(sql "SELECT delta FROM ledger_entries WHERE user_id=$B AND reason='guild_donation'")/$(sql "SELECT delta FROM guild_ledger_entries WHERE guild_id=$GA")"
check "journal : un fait « guild_donation » (montant, numero de la guilde)" "1/30/$GA" "$(sql "SELECT COUNT(*) FROM game_events WHERE user_id=$B AND type='guild_donation'")/$(sql "SELECT v1 FROM game_events WHERE user_id=$B AND type='guild_donation'")/$(sql "SELECT v2 FROM game_events WHERE user_id=$B AND type='guild_donation'")"
donate 30 "$(did b 2)"
check "meme identifiant rejoue : 200, rien de plus (joueur 170, guilde 30, 1 ecriture), marque « deja inscrit »" "200/170/30/1/1/true" \
  "$CODE/$(metal $B)/$(gmetal $GA)/$(ledn $B guild_donation)/$(gentries $GA)/$(jv donation.replayed)"
donate 40 "$(did b 2)"
check "meme identifiant, autre montant : 409 idempotency_conflict, rien de plus" "409/idempotency_conflict/170/30" "$CODE/$(err)/$(metal $B)/$(gmetal $GA)"
donate 80 "$(did b 3)"
check "30 + 80 > $DCAP : 409 donation_cap, rien ecrit" "409/donation_cap/170/30/1" "$CODE/$(err)/$(metal $B)/$(gmetal $GA)/$(ledn $B guild_donation)"
donate 70 "$(did b 4)"
check "30 + 70 = $DCAP : accepte ; plus rien a donner aujourd'hui" "200/100/100/0" "$CODE/$(metal $B)/$(gmetal $GA)/$(jv citadel.can_give)"
donate 1 "$(did b 5)"
check "1 de plus : 409 donation_cap" "409/donation_cap" "$CODE/$(err)"

# ===================================================== 4. Fenetre de 24 h glissantes (dates reculees puis remises exactement)
sql "UPDATE ledger_entries SET created_at = created_at - INTERVAL 25 HOUR WHERE user_id=$B AND reason='guild_donation'"
req GET /api/guild
check "dons de plus de 24 h : ils ne comptent plus ($DCAP a donner)" "$DCAP/0" "$(jv citadel.can_give)/$(jv citadel.given_today)"
donate 10 "$(did b 6)"
check "nouveau don accepte apres 24 h" "200/90" "$CODE/$(metal $B)"
sql "UPDATE ledger_entries SET created_at = created_at + INTERVAL 25 HOUR WHERE user_id=$B AND reason='guild_donation' AND idem_key <> 'gdon:$B:$(did b 6)'"
check "dates remises : registre du joueur intact (chaine signee reverifiee)" CLEAN "$($LCLI verify $B)"

# ===================================================== 5. Solde insuffisant, dons simultanes
login zz_test_dp
donate 50 "$(did p 1)"
check "joueur a 40 metal donne 50 : 409 insufficient_funds, la guilde ne recoit rien" "409/insufficient_funds/40/110/0" "$CODE/$(err)/$(metal $Q)/$(gmetal $GA)/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE actor_id=$Q")"
login zz_test_dc
G0=$(gmetal $GA)
for i in $(seq 1 10); do
  ( curl "${H[@]}" -s -m 30 -o $T/d$i -w '%{http_code}' -X POST -H "Cookie: $COOKIE" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' \
      --data "{\"amount\":20,\"donation_id\":\"$(did c $i)\"}" http://voidstation.shendow.fr/api/guild/donate > $T/dc$i ) &
done
wait
OKS=0; CAPS=0; for i in $(seq 1 10); do [ "$(cat $T/dc$i)" = 200 ] && OKS=$((OKS+1)); grep -q donation_cap $T/d$i && CAPS=$((CAPS+1)); done
check "10 dons simultanes de 20 (plafond $DCAP) : exactement 5 acceptes, 5 « donation_cap »" "5/5" "$OKS/$CAPS"
check "... joueur 200 -> 100, guilde +100, 5 ecritures de chaque cote" "100/$((G0 + 100))/5/5" "$(metal $C)/$(gmetal $GA)/$(ledn $C guild_donation)/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE actor_id=$C")"
sql "UPDATE ledger_entries SET created_at = created_at - INTERVAL 25 HOUR WHERE user_id=$C AND reason='guild_donation'"
G1=$(gmetal $GA)
for i in 1 2 3 4 5; do
  ( curl "${H[@]}" -s -m 30 -o $T/r$i -w '%{http_code}' -X POST -H "Cookie: $COOKIE" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' \
      --data "{\"amount\":15,\"donation_id\":\"$(did c 99)\"}" http://voidstation.shendow.fr/api/guild/donate > $T/rc$i ) &
done
wait
check "5 requetes simultanees avec le MEME identifiant : un seul don (15)" "$((G1 + 15))/85/1" "$(gmetal $GA)/$(metal $C)/$(sql "SELECT COUNT(*) FROM guild_ledger_entries WHERE idem_key='gdon:$C:$(did c 99)'")"
sql "UPDATE ledger_entries SET created_at = created_at + INTERVAL 25 HOUR WHERE user_id=$C AND reason='guild_donation' AND idem_key <> 'gdon:$C:$(did c 99)'"
check "registre du joueur intact apres les rafales" CLEAN "$($LCLI verify $C)"

# ===================================================== 6. Stock de guilde plein (essai dans une transaction annulee)
OUT=$(gphp '$pdo=App\Core\Db::pdo();$pdo->beginTransaction();try{App\Core\Db::exec("UPDATE guild_wallets SET metal = ? WHERE guild_id = ?",['$((GCAP - 5))','$GA']);
  App\Game\GuildBank::donateLocked('$A', 10, "zz-full-00000000-test", (int)App\Core\Db::val("SELECT UNIX_TIMESTAMP()"));echo "ACCEPTE";}
  catch(Throwable $e){echo $e->errorCode ?? get_class($e);}finally{$pdo->rollBack();}')
check "stock de guilde a $((GCAP - 5)) / $GCAP : un don de 10 est refuse (guild_storage_full)" guild_storage_full "$OUT"
check "... et la transaction d'essai n'a rien laisse" "$((G1 + 15))" "$(gmetal $GA)"

# ===================================================== 7. Depart, exclusion : le metal donne reste a la guilde
login zz_test_da
post /api/guild/kick "{\"user_id\":$B}"
GM=$(gmetal $GA)
login zz_test_db
donate 5 "$(did b 7)"
check "membre exclu : il ne peut plus donner (409 not_in_guild)" "409/not_in_guild" "$CODE/$(err)"
check "le metal qu'il a donne reste a la guilde (aucun remboursement)" "$GM/90" "$(gmetal $GA)/$(metal $B)"
req GET /api/station
check "GET /api/station ne montre que le metal du joueur (pas celui de la guilde)" 90 "$(jv metal)"

# ===================================================== 7b. Le plafond vaut toutes guildes confondues
D=$(mkuser zz_test_dd); give $D 160 d1
$GCLI create $D "Zz Seconde" open >/dev/null; GD=$(gof $D)
login zz_test_dc
post /api/guild/leave '{}'
post /api/guild/join "{\"guild_id\":$GD}"
check "le donateur (115 donnes en 24 h) quitte la guilde et en rejoint une autre" "200/$GD" "$CODE/$(gof $C)"
donate 1 "$(did c 200)"
check "dans la nouvelle guilde, le plafond est deja atteint (409 donation_cap) : changer de guilde ne remet pas a zero" "409/donation_cap/0" \
  "$CODE/$(err)/$(gmetal $GD)"
req GET /api/guild
check "... et la vue le dit (0 a donner)" "0" "$(jv citadel.can_give)"

# ===================================================== 8. Contributions et invariants
login zz_test_da
req GET /api/guild
check "contributions : les membres presents avec leur total (zz_test_da : 0 ; zz_test_dp : 0) ; les partis n'y sont plus" "0/0/absent" \
  "$(php -r '$d=json_decode(file_get_contents($argv[1]),true);$t=[];foreach($d["citadel"]["contributions"] as $c)$t[$c["username"]]=$c["total"];echo ($t["zz_test_da"]??"?")."/".($t["zz_test_dp"]??"?")."/".(isset($t["zz_test_dc"])?"present":"absent");' "$BODY")"
check "le registre de la guilde garde les dons de ceux qui sont partis (115 de zz_test_dc)" 115 "$(sql "SELECT SUM(delta) FROM guild_ledger_entries WHERE guild_id=$GA AND actor_id=$C")"
check "les dons recents sont listes, sans adresse e-mail" "oui/non" "$(yn test "$(jv citadel.recent.#)" -ge 5)/$(yn grep -q '@example.com' "$BODY")"
BAD=$(sql "SELECT COUNT(*) FROM wallets w WHERE w.user_id IN ($TEST_USERS) AND (w.metal < 0 OR w.metal <> (SELECT COALESCE(SUM(delta),0) FROM ledger_entries l WHERE l.user_id=w.user_id))")
check "aucun solde negatif ; portefeuille = somme du registre (comptes de test)" 0 "$BAD"
check "stock de la guilde = somme de son registre ; = somme des dons debites aux joueurs" "$(gmetal $GA)/$(gmetal $GA)" \
  "$(sql "SELECT SUM(delta) FROM guild_ledger_entries WHERE guild_id=$GA")/$(sql "SELECT -SUM(delta) FROM ledger_entries WHERE reason='guild_donation' AND ref_id='$GA'")"
OUT=$($JCLI verify 2>&1); RC=$?
check "cli_journal.php verify (dons, registres de guilde, toute la base) : conforme" "0/oui" "$RC/$(yn grep -q '^OK ' <<<"$OUT")"
sql "UPDATE guild_wallets SET metal = metal + 1 WHERE guild_id=$GA"
OUT=$($JCLI verify 2>&1); RC=$?
check "stock de guilde altere hors procedure (+1) : verify le signale (code 1, 1 registre en ecart)" "1/oui" "$RC/$(yn grep -q 'dont 1 en ecart' <<<"$OUT")"
sql "UPDATE guild_wallets SET metal = metal - 1 WHERE guild_id=$GA"
OUT=$($JCLI verify 2>&1); RC=$?
check "stock remis : verify de nouveau conforme" "0" "$RC"
