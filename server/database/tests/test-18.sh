#!/bin/bash
# Lot 0.2-1 : fondations des guildes (depuis 0.2-2, le nettoyage retire aussi le stock et le registre des guildes de test) (creation payante, modes d'entree, invitations, demandes, roles, depart, exclusion,
# transmission, dissolution, limite de membres sous acces simultanes, une guilde par joueur, historique, notifications).
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -") :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-18.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin avec leurs guildes, leur registre et leurs notifications).
# Aucun vrai joueur ni aucune vraie guilde n'est touche. Les reglages (game_tunables) ne sont PAS modifies : la limite testee est
# la vraie (20 par defaut). Le temps est avance en modifiant des dates en base, jamais l'horloge du serveur.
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
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='017_guilds'")" = 1 ] || { echo "migration 017_guilds non appliquee - STOP"; exit 1; }
grep -q 'guild_create' $V/app/Game/Station.php && [ -s $V/app/Http/GuildController.php ] && [ -s $V/database/tests/guild-cli.php ] \
  || { echo "le code n'est pas la version 0.2-1 (Station, GuildController ou guild-cli absent) - STOP"; exit 1; }
COST=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_create_cost'")
MAXM=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_max_members'")
[ -n "$COST" ] && [ -n "$MAXM" ] || { echo "reglages des guildes absents de game_tunables - STOP"; exit 1; }
[ "$COST" -le 190 ] || { echo "cout de creation $COST > 190 : un compte de test (capacite 200) ne peut pas le payer ; adapter le test - STOP"; exit 1; }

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
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), guildes de test $(sql "SELECT COUNT(*) FROM guilds WHERE name LIKE 'Zz %'")"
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

echo "=== Lot 0.2-1 : guildes ($(hostname)) ; reglages : creation $COST metal, $MAXM membres au plus"

# ===================================================== 1. Creation : conditions, cout decide par le serveur, debit unique
A=$(mkuser zz_test_ga); B=$(mkuser zz_test_gb); C=$(mkuser zz_test_gc); D=$(mkuser zz_test_gd); E=$(mkuser zz_test_ge broken)
COOKIE=""; CSRF=""; req GET /api/guild
check "sans session : GET /api/guild refuse (401)" 401 "$CODE"
login zz_test_ge; give $E 150 g1
post /api/guild/create '{"name":"Zz Relais","mode":"open"}'
check "relais non repare : creation refusee (409 relay_not_ready), rien debite, aucune guilde" "409/relay_not_ready/190/0" "$CODE/$(err)/$(metal $E)/$(gof $E)"
login zz_test_ga
post /api/guild/create '{"name":"Zz Ordre","mode":"invite"}'
check "metal insuffisant (40) : creation refusee (409 insufficient_funds), aucune guilde, aucune ecriture" "409/insufficient_funds/40/0/0" \
  "$CODE/$(err)/$(metal $A)/$(gof $A)/$(ledn $A guild_create)"
check "... et aucune ligne laissee dans guilds" 0 "$(sql "SELECT COUNT(*) FROM guilds WHERE created_by=$A")"
give $A 160 g1
post /api/guild/create '{"name":"ab","mode":"invite"}'
check "nom trop court : 422 guild_name_invalid" "422/guild_name_invalid" "$CODE/$(err)"
post /api/guild/create '{"name":"Les Admins","mode":"invite"}'
check "nom reserve : 422 guild_name_invalid" "422/guild_name_invalid" "$CODE/$(err)"
post /api/guild/create '{"name":"Zz Ordre","mode":"ferme"}'
check "mode inconnu : 422 invalid_value" "422/invalid_value" "$CODE/$(err)"
post /api/guild/create '{"name":["Zz"],"mode":"invite"}'
check "nom qui n'est pas un texte : 422" 422 "$CODE"
check "apres les refus : metal intact (200), aucune ecriture guild_create" "200/0" "$(metal $A)/$(ledn $A guild_create)"
post /api/guild/create '{"name":"Zz Ordre","mode":"invite","cost":0,"guild_create_cost":0,"max_members":99}'
check "creation : 200, fondateur, mode invitation" "200/founder/invite/Zz Ordre" "$CODE/$(jv guild.role)/$(jv guild.mode)/$(jv guild.name)"
check "le cout envoye par le client est ignore : debit = $COST (reglage du serveur), une seule ecriture" "$((200 - COST))/1/-$COST" \
  "$(metal $A)/$(ledn $A guild_create)/$(sql "SELECT delta FROM ledger_entries WHERE user_id=$A AND reason='guild_create'")"
check "la reponse porte la station a jour (metal) et les reglages du serveur" "$((200 - COST))/$COST/$MAXM" "$(jv station.metal)/$(jv settings.create_cost)/$(jv settings.max_members)"
GA=$(gof $A)
check "guilde : cout paye enregistre, cle du registre guild_create:<numero>" "$COST/guild_create:$GA/guild/$GA" \
  "$(sql "SELECT create_cost FROM guilds WHERE id=$GA")/$(sql "SELECT CONCAT(idem_key,'/',ref_type,'/',ref_id) FROM ledger_entries WHERE user_id=$A AND reason='guild_create'")"
check "historique : « created » par le fondateur" 1 "$(logn $GA created)"
post /api/guild/create '{"name":"Zz Autre","mode":"open"}'
check "deja dans une guilde : seconde creation refusee (409 already_in_guild), aucun second debit" "409/already_in_guild/1" "$CODE/$(err)/$(ledn $A guild_create)"
check "le registre du fondateur reste integre (chaine signee)" CLEAN "$($LCLI verify $A)"

# ===================================================== 2. Creations simultanees
login zz_test_gb; give $B 160 g1
for i in 1 2 3 4 5; do
  ( curl "${H[@]}" -s -m 20 -o $T/c$i -w '%{http_code}' -X POST -H "Cookie: $COOKIE" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' \
      --data "{\"name\":\"Zz Rafale $i\",\"mode\":\"open\"}" http://voidstation.shendow.fr/api/guild/create > $T/cc$i ) &
done
wait
OKS=0; for i in 1 2 3 4 5; do [ "$(cat $T/cc$i)" = 200 ] && OKS=$((OKS+1)); done
check "5 creations simultanees (meme joueur, noms differents) : une seule reussit, un seul debit, une seule guilde" "1/1/1/$((200 - COST))" \
  "$OKS/$(ledn $B guild_create)/$(sql "SELECT COUNT(*) FROM guilds WHERE created_by=$B")/$(metal $B)"
GB=$(gof $B)
give $C 160 g1; give $D 160 g1
( $GCLI create $C "Zz Jumeaux" open > $T/j1 ) & ( $GCLI create $D "zz JUMEAUX" open > $T/j2 ) &
wait
check "meme nom (casse differente) par deux joueurs en meme temps : une reussite, un « guild_name_taken »" "1/1" \
  "$(cat $T/j1 $T/j2 | grep -c '^OK')/$(cat $T/j1 $T/j2 | grep -c 'guild_name_taken')"
check "... et un seul debit au total (l'autre est annule avec sa transaction)" 1 "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id IN ($C,$D) AND reason='guild_create'")"
for x in $C $D; do [ "$(gof $x)" != 0 ] && $GCLI leave $x >/dev/null; done
check "le joueur seul qui quitte sa guilde la dissout (nom libere)" "0/0/dissolved" \
  "$(gof $C)/$(gof $D)/$(sql "SELECT status FROM guilds WHERE name='Zz Jumeaux' OR name='zz JUMEAUX' LIMIT 1")"

# ===================================================== 3. Modes d'entree
login zz_test_gc
post /api/guild/join "{\"guild_id\":$GA}"
check "guilde « sur invitation » : entree directe refusee (409 join_closed)" "409/join_closed/0" "$CODE/$(err)/$(gof $C)"
post /api/guild/request "{\"guild_id\":$GA}"
check "guilde « sur invitation » : demande refusee (409 join_closed)" "409/join_closed" "$CODE/$(err)"
post /api/guild/join '{"guild_id":"1"}'
check "identifiant envoye en texte : 422" 422 "$CODE"
post /api/guild/join '{"guild_id":999999999}'
check "guilde inconnue : 404 guild_not_found" "404/guild_not_found" "$CODE/$(err)"
login zz_test_ga
post /api/guild/mode '{"mode":"open"}'
check "le fondateur passe la guilde en « libre »" "200/open/1" "$CODE/$(jv guild.mode)/$(logn $GA mode_changed)"
login zz_test_gc
post /api/guild/join "{\"guild_id\":$GA}"
check "guilde libre : entree directe (membre)" "200/member/$GA" "$CODE/$(jv guild.role)/$(gof $C)"
check "la vue d'un membre ne montre ni les demandes en attente ni les adresses e-mail" "0/non" "$(jv guild.pending.#)/$(yn grep -q '@example.com' "$BODY")"
post /api/guild/join "{\"guild_id\":$GB}"
check "deja dans une guilde : entrer dans une seconde refuse (409 already_in_guild)" "409/already_in_guild/$GA" "$CODE/$(err)/$(gof $C)"
post /api/guild/mode '{"mode":"invite"}'
check "un membre ne change pas le mode (403 forbidden_role)" "403/forbidden_role" "$CODE/$(err)"
post /api/guild/invite '{"username":"zz_test_gd"}'
check "un membre n'invite pas (403 forbidden_role)" "403/forbidden_role" "$CODE/$(err)"
post /api/guild/kick "{\"user_id\":$A}"
check "un membre n'exclut pas (403)" "403/$A" "$CODE/$(sql "SELECT user_id FROM guild_members WHERE user_id=$A")"
login zz_test_ga
post /api/guild/mode '{"mode":"request"}'
login zz_test_gd
post /api/guild/request "{\"guild_id\":$GA}"
check "guilde « sur demande » : demande enregistree (en attente), le joueur la voit" "200/1/0" "$CODE/$(jv requests.#)/$(gof $D)"
check "fondateur notifie (guild_request), le membre simple ne l'est pas" "1/0" "$(nt $A guild_request)/$(nt $C guild_request)"
post /api/guild/request "{\"guild_id\":$GA}"
check "seconde demande identique : 409 already_requested" "409/already_requested" "$CODE/$(err)"
RQ=$(sql "SELECT id FROM guild_requests WHERE user_id=$D AND kind='request' AND is_pending=1")
post /api/guild/answer "{\"request_id\":$RQ,\"accept\":true}"
check "le demandeur ne peut pas accepter sa propre demande (404 request_not_found)" "404/0" "$CODE/$(gof $D)"
login zz_test_gc
post /api/guild/answer "{\"request_id\":$RQ,\"accept\":true}"
check "un simple membre ne traite pas une demande (403)" "403/0" "$CODE/$(gof $D)"
login zz_test_ga
post /api/guild/answer "{\"request_id\":$RQ,\"accept\":\"oui\"}"
check "reponse qui n'est pas un booleen : 422" 422 "$CODE"
post /api/guild/answer "{\"request_id\":$RQ,\"accept\":true}"
check "le fondateur accepte : le demandeur est membre, demande « accepted », notification guild_accepted" "200/$GA/accepted/1" \
  "$CODE/$(gof $D)/$(sql "SELECT status FROM guild_requests WHERE id=$RQ")/$(nt $D guild_accepted)"
post /api/guild/answer "{\"request_id\":$RQ,\"accept\":true}"
check "une demande deja traitee ne se traite pas deux fois (404) ; 3 membres" "404/3" "$CODE/$(nmem $GA)"

# ===================================================== 4. Invitations
F=$(mkuser zz_test_gf); G=$(mkuser zz_test_gg)
login zz_test_gb
post /api/guild/mode '{"mode":"request"}'
login zz_test_ga
post /api/guild/mode '{"mode":"invite"}'
check "quitter le mode « sur demande » : 200" 200 "$CODE"
post /api/guild/invite '{"username":"zz_test_inconnu"}'
check "inviter un pseudo inconnu : 409 unknown_player" "409/unknown_player" "$CODE/$(err)"
post /api/guild/invite '{"username":"zz_test_ga"}'
check "s'inviter soi-meme : 409 cannot_target_self" "409/cannot_target_self" "$CODE/$(err)"
post /api/guild/invite '{"username":"zz_test_gb"}'
check "inviter un joueur deja en guilde : 409 player_in_guild" "409/player_in_guild" "$CODE/$(err)"
post /api/guild/invite '{"username":"zz_test_gf"}'
check "invitation envoyee : visible dans les demandes en attente du fondateur, notification guild_invite (importante)" "200/1/1" \
  "$CODE/$(jv guild.pending.#)/$(sql "SELECT COUNT(*) FROM notifications WHERE user_id=$F AND kind='guild_invite' AND priority='important'")"
post /api/guild/invite '{"username":"zz_test_gf"}'
check "seconde invitation identique : 409 already_invited" "409/already_invited" "$CODE/$(err)"
INV=$(sql "SELECT id FROM guild_requests WHERE user_id=$F AND kind='invite' AND is_pending=1")
login zz_test_gg
post /api/guild/answer "{\"request_id\":$INV,\"accept\":true}"
check "accepter l'invitation d'un autre joueur : 404 (rien ne fuit), personne n'entre" "404/0/0" "$CODE/$(gof $G)/$(gof $F)"
login zz_test_gf
post /api/guild/request "{\"guild_id\":$GB}"
check "le joueur invite peut demander a entrer ailleurs (autre guilde « sur demande »)" "200/1" "$CODE/$(nt $B guild_request)"
check "le joueur invite voit l'invitation recue dans GET /api/guild" "1/Zz Ordre" "$(req GET /api/guild; jv invites.#)/$(jv invites.0.guild_name)"
post /api/guild/answer "{\"request_id\":$INV,\"accept\":false}"
check "refuser : 200, pas membre, invitation « declined »" "200/0/declined" "$CODE/$(gof $F)/$(sql "SELECT status FROM guild_requests WHERE id=$INV")"
login zz_test_ga
post /api/guild/invite '{"username":"zz_test_gf"}'
INV2=$(sql "SELECT id FROM guild_requests WHERE user_id=$F AND kind='invite' AND is_pending=1")
post /api/guild/cancel "{\"request_id\":$INV2}"
check "annuler une invitation (fondateur) : « cancelled »" "200/cancelled" "$CODE/$(sql "SELECT status FROM guild_requests WHERE id=$INV2")"
post /api/guild/invite '{"username":"zz_test_gf"}'
INV3=$(sql "SELECT id FROM guild_requests WHERE user_id=$F AND kind='invite' AND is_pending=1")
sql "UPDATE guild_requests SET created_at = UTC_TIMESTAMP() - INTERVAL 8 DAY, expires_at = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE id=$INV3"
login zz_test_gf
post /api/guild/answer "{\"request_id\":$INV3,\"accept\":true}"
check "invitation echue (7 jours) : 409 request_expired, marquee « expired », pas membre" "409/request_expired/expired/0" \
  "$CODE/$(err)/$(sql "SELECT status FROM guild_requests WHERE id=$INV3")/$(gof $F)"
login zz_test_ga
post /api/guild/invite '{"username":"zz_test_gf"}'
INV4=$(sql "SELECT id FROM guild_requests WHERE user_id=$F AND kind='invite' AND is_pending=1")
sql "UPDATE guild_requests SET created_at = UTC_TIMESTAMP() - INTERVAL 8 DAY, expires_at = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE id=$INV4"
check "balayage du cron (Guild::expire) : invitation echue passee en « expired »" "expired" "$($GCLI expire >/dev/null; sql "SELECT status FROM guild_requests WHERE id=$INV4")"
post /api/guild/invite '{"username":"zz_test_gf"}'
INV5=$(sql "SELECT id FROM guild_requests WHERE user_id=$F AND kind='invite' AND is_pending=1")
login zz_test_gf
post /api/guild/answer "{\"request_id\":$INV5,\"accept\":true}"
check "accepter une invitation valide : membre" "200/member/$GA" "$CODE/$(jv guild.role)/$(gof $F)"
check "entrer annule ses autres demandes en attente (demande vers une autre guilde)" 0 "$(sql "SELECT COUNT(*) FROM guild_requests WHERE user_id=$F AND is_pending=1")"

# ===================================================== 5. Roles, exclusion, transmission, depart
login zz_test_ga
post /api/guild/role "{\"user_id\":$C,\"role\":\"officer\"}"
check "le fondateur nomme un officier" "200/officer/1" "$CODE/$(roleof $C)/$(logn $GA role_changed)"
post /api/guild/role "{\"user_id\":$C,\"role\":\"founder\"}"
check "nommer « fondateur » par le changement de role : 422 (il faut la transmission)" "422/officer" "$CODE/$(roleof $C)"
post /api/guild/transfer "{\"user_id\":$D}"
check "transmettre a un simple membre : 409 target_not_officer" "409/target_not_officer/founder" "$CODE/$(err)/$(roleof $A)"
post /api/guild/leave '{}'
check "le fondateur ne quitte pas une guilde peuplee : 409 founder_must_transfer" "409/founder_must_transfer/$GA" "$CODE/$(err)/$(gof $A)"
login zz_test_gc
post /api/guild/invite '{"username":"zz_test_gg"}'
check "un officier invite" "200/1" "$CODE/$(nt $G guild_invite)"
post /api/guild/role "{\"user_id\":$D,\"role\":\"officer\"}"
check "un officier ne nomme pas (403)" "403/member" "$CODE/$(roleof $D)"
post /api/guild/kick "{\"user_id\":$A}"
check "personne n'exclut le fondateur (403)" "403/founder" "$CODE/$(roleof $A)"
post /api/guild/kick "{\"user_id\":$F}"
check "un officier exclut un simple membre ; le joueur exclu est notifie (guild_kicked)" "200/0/1/1" "$CODE/$(gof $F)/$(nt $F guild_kicked)/$(logn $GA kicked)"
login zz_test_ga
post /api/guild/role "{\"user_id\":$D,\"role\":\"officer\"}"
login zz_test_gc
post /api/guild/kick "{\"user_id\":$D}"
check "un officier n'exclut pas un autre officier (403)" "403/$GA" "$CODE/$(gof $D)"
login zz_test_ga
post /api/guild/transfer "{\"user_id\":$C}"
check "transmission a un officier : il devient fondateur, l'ancien devient officier, un seul fondateur" "200/founder/officer/1" \
  "$CODE/$(roleof $C)/$(roleof $A)/$(sql "SELECT COUNT(*) FROM guild_members WHERE guild_id=$GA AND role='founder'")"
post /api/guild/leave '{}'
check "l'ancien fondateur (officier) peut maintenant partir" "200/0/1" "$CODE/$(gof $A)/$(logn $GA left)"
check "partir ne rend pas le metal (aucune ecriture de remboursement)" "1/$((200 - COST))" "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$A AND reason <> 'initial_grant' AND reason <> 'adjustment'")/$(metal $A)"

# ===================================================== 6. Limite de membres sous acces simultanes (limite reelle : $MAXM)
login zz_test_gc
post /api/guild/mode '{"mode":"open"}'
N0=$(nmem $GA)
WANT=$((MAXM - N0 + 5))
for i in $(seq 1 $WANT); do sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('zz_test_l$i', 'zz_test_l$i@example.com', 'x', 'active', UTC_TIMESTAMP())"; done
IDS=$(sql "SELECT GROUP_CONCAT(id) FROM users WHERE username LIKE 'zz\_test\_l%'" | tr ',' ' ')
for u in $IDS; do ( $GCLI join $u $GA > $T/l$u ) & done
wait
check "$WANT entrees simultanees dans une guilde de $N0 membres : exactement $MAXM membres au final" "$MAXM" "$(nmem $GA)"
check "... et exactement 5 refus « guild_full »" 5 "$(cat $T/l* | grep -c 'guild_full')"
check "aucune erreur technique pendant la rafale (interblocages rejoues)" 0 "$(cat $T/l* | grep -c -v -E '^OK|guild_full')"
check "historique : une entree « joined » par membre entre" "$((MAXM - N0))" "$(sql "SELECT COUNT(*) FROM guild_log WHERE guild_id=$GA AND action='joined' AND detail='open' AND actor_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_l%')")"
login zz_test_gg
INVG=$(sql "SELECT id FROM guild_requests WHERE user_id=$G AND kind='invite' AND is_pending=1")
post /api/guild/answer "{\"request_id\":$INVG,\"accept\":true}"
check "guilde pleine : accepter une invitation refuse (409 guild_full)" "409/guild_full/0" "$CODE/$(err)/$(gof $G)"

# ===================================================== 7. Recherche, dissolution, liberation du nom
req GET '/api/guilds?q=zz%20ord'
check "recherche par debut de nom (sans casse) : la guilde est trouvee avec son nombre de membres" "Zz Ordre/$MAXM" "$(jv guilds.0.name)/$(jv guilds.0.members)"
req GET '/api/guilds?q=%25'
check "recherche : « % » est un caractere, pas un joker" 0 "$(jv guilds.#)"
login zz_test_gb
post /api/guild/leave '{}'
check "fondateur seul : quitter dissout la guilde (nom libere, historique « dissolved »)" "200/dissolved/NULL/1" \
  "$CODE/$(sql "SELECT status FROM guilds WHERE id=$GB")/$(sql "SELECT IFNULL(name_key,'NULL') FROM guilds WHERE id=$GB")/$(logn $GB dissolved)"
check "la vue du joueur ne montre plus de guilde" null "$(jv guild)"

# ===================================================== 8. Invariants
BAD=$(sql "SELECT COUNT(*) FROM wallets w WHERE w.user_id IN ($TEST_USERS)
           AND (w.metal < 0 OR w.metal <> (SELECT COALESCE(SUM(delta),0) FROM ledger_entries l WHERE l.user_id=w.user_id))")
check "aucun solde negatif ; portefeuille = somme du registre (comptes de test)" 0 "$BAD"
VB=0; for x in $A $B $C $D $E; do [ "$($LCLI verify $x)" = CLEAN ] || VB=$((VB+1)); done
check "registre signe integre pour les 5 joueurs qui ont paye ou tente de payer" 0 "$VB"
check "une guilde = exactement un debit de son cout ; aucun debit sans guilde (comptes de test)" "0/0" \
  "$(sql "SELECT COUNT(*) FROM guilds g WHERE g.created_by IN ($TEST_USERS) AND (SELECT COUNT(*) FROM ledger_entries l WHERE l.reason='guild_create' AND l.ref_id=g.id AND l.delta=-g.create_cost) <> 1")/$(sql "SELECT COUNT(*) FROM ledger_entries l LEFT JOIN guilds g ON g.id=l.ref_id WHERE l.reason='guild_create' AND l.user_id IN ($TEST_USERS) AND g.id IS NULL")"
check "un seul fondateur par guilde active, aucune guilde active vide (comptes de test)" "0/0" \
  "$(sql "SELECT COUNT(*) FROM guilds g WHERE g.created_by IN ($TEST_USERS) AND g.status='active' AND (SELECT COUNT(*) FROM guild_members m WHERE m.guild_id=g.id AND m.role='founder') <> 1")/$(sql "SELECT COUNT(*) FROM guilds g WHERE g.created_by IN ($TEST_USERS) AND g.status='active' AND NOT EXISTS (SELECT 1 FROM guild_members m WHERE m.guild_id=g.id)")"
OUT=$($JCLI verify 2>&1); RC=$?
check "cli_journal.php verify (toute la base, guildes comprises) : conforme" "0/oui" "$RC/$(yn grep -q '^OK ' <<<"$OUT")"
