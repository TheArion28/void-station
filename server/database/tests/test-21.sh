#!/bin/bash
# Lot 0.2-4 : HQ des guildes et des reglages. Moderation (renommer, geler, degeler : classe B, ressaisie et motif), effets du gel
# dans le jeu, garde-fous en base (declencheur guilds_guard_update), reglages en classe C (demande, approbation par un AUTRE
# compte, valeur perimee), droits par grade, audit signe.
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -"), APRES la migration 020 et ses droits :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-21.sh)
# Comptes de test : zz_test_* (joueurs, guildes et personnel du HQ, supprimes a la fin). Les entrees du journal d'audit RESTENT
# (ajout seul) : elles portent des noms zz_test_*.
# Reglages : le test change guild_reactor_retry_hours et guild_reactor_storage_bonus (effet seulement sur de futurs evenements)
# puis REMET leurs valeurs de depart, meme en cas d'arret (trap).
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
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='020_hq_guilds'")" = 1 ] || { echo "migration 020_hq_guilds non appliquee - STOP"; exit 1; }
[ "$(sql "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='voidstation' AND TRIGGER_NAME='guilds_guard_update'")" = 1 ] || { echo "declencheur guilds_guard_update absent (droits 020 non appliques) - STOP"; exit 1; }
[ -s $V/hq/Controllers/GuildsController.php ] && [ -s $V/hq/Security/TunableRequests.php ] && grep -q "guild_frozen" $V/app/Game/Guild.php \
  || { echo "le code n'est pas la version 0.2-4 - STOP"; exit 1; }
R0=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_retry_hours'")
B0=$(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_storage_bonus'")
[ -n "$R0" ] && [ -n "$B0" ] || { echo "reglages du reacteur absents - STOP"; exit 1; }

TEST_USERS="SELECT id FROM users WHERE username LIKE 'zz\_test\_%'"
TEST_STAFF="SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%'"
purge() {
  sql "DELETE FROM hq_tunable_requests WHERE requested_by IN ($TEST_STAFF);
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
  sql "UPDATE game_tunables SET int_value = $R0 WHERE name = 'guild_reactor_retry_hours'; UPDATE game_tunables SET int_value = $B0 WHERE name = 'guild_reactor_storage_bonus'"
  purge
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- reglages remis : retry_hours $(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_retry_hours'") (depart $R0), storage_bonus $(sql "SELECT int_value FROM game_tunables WHERE name='guild_reactor_storage_bonus'") (depart $B0)"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), HQ $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'")"
  echo "--- chaine d'audit apres nettoyage : $(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
}
trap cleanup EXIT

CODE=""; HDR=$T/h; BODY=$T/b
UA='Mozilla/5.0 (TestHQ21)'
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

echo "=== Lot 0.2-4 : HQ des guildes et des reglages ($(hostname))"
S0=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")
H1=$(mkstaff zz_test_h1 admin "$PWA"); H2=$(mkstaff zz_test_h2 founder "$PWF"); H3=$(mkstaff zz_test_h3 auditor "$PWM"); H4=$(mkstaff zz_test_h4 moderator "$PWO")
check "personnel de test cree (administrateur, fondateur, auditeur, moderateur)" oui "$(yn test -n "$H1" -a -n "$H2" -a -n "$H3" -a -n "$H4")"
# Les 5 permissions de 020 par leur nom (0.2-5 ajoute hq.guild.dissolve.*, controlees par test-grants-021 et test-22)
perm() { sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='$1' AND p.slug IN ('hq.guild.view', 'hq.guild.moderate', 'hq.settings.view', 'hq.settings.request', 'hq.settings.approve')"; }
check "droits par grade : fondateur 5, administrateur 5, moderateur 3, auditeur 2" "5/5/3/2" "$(perm founder)/$(perm admin)/$(perm moderator)/$(perm auditor)"

# --- Une guilde de test (fondateur, membre), une autre pour la collision de nom
A=$(gmaker zz_test_ma); B=$(gmaker zz_test_mb); C=$(gmaker zz_test_mc); X=$(gmaker zz_test_mx)
$GCLI create $A "Zz Moderee" open >/dev/null; GA=$(gof $A)
$GCLI join $B $GA >/dev/null
$GCLI create $C "Zz Autre" open >/dev/null; GC=$(gof $C)
check "deux guildes de test" "oui/oui" "$(yn test "$GA" -gt 0)/$(yn test "$GC" -gt 0)"

# ===================================================== 1. Consultation et droits par grade
tlogin zz_test_h3 "$PWM"; CMK=$CK
req GET /guildes "$CMK"
check "auditeur : liste des guildes accessible, la guilde de test y figure" "200/oui" "$CODE/$(yn has 'Zz Moderee')"
req GET "/guildes/$GA" "$CMK"
check "auditeur : fiche accessible (membres, historique), sans bloc de moderation" "200/oui/0" "$CODE/$(yn has 'zz_test_mb')/$(grep -c 'action="/guildes/' $BODY)"
page "/guildes/$GA" "$CMK"
mapfile -t SU < <(stepup zz_test_h3 "$PWM")
req POST "/guildes/$GA/geler" "$CMK" "_csrf=$CS" "reason=zz-test-auditeur" "${SU[0]}" "${SU[1]}"
check "auditeur : geler refuse (403), guilde intacte" "403/active" "$CODE/$(gstatus $GA)"
req GET /reglages "$CMK"
check "auditeur : reglages visibles, aucun formulaire de demande" "200/oui/0" "$CODE/$(yn has 'guild_create_cost')/$(grep -c 'Demander un changement' $BODY)"
req GET /guildes "$CMK"
check "pages HQ : aucun script ni style en ligne" 0 "$(grep -c -E '<script|<style|[[:space:]]style=' $BODY)"

# ===================================================== 2. Renommer (moderateur, classe B)
tlogin zz_test_h4 "$PWO"; COK=$CK
req GET "/guildes/$GA?action=rename" "$COK"
check "moderateur : formulaire de renommage" "200/oui" "$CODE/$(yn has 'name="name"')"
page "/guildes/$GA" "$COK"
mapfile -t SU < <(stepup zz_test_h4 "mauvais-mot-de-passe-xx")
req POST "/guildes/$GA/renommer" "$COK" "_csrf=$CS" "name=Zz Propre" "reason=zz-test-nom" "${SU[0]}" "${SU[1]}"
check "mauvais mot de passe a la ressaisie : 403, nom inchange" "403/Zz Moderee" "$CODE/$(gname $GA)"
modpost "$COK" zz_test_h4 "$PWO" "/guildes/$GA/renommer" "name=Zz Propre" "reason=ok"
check "motif trop court : 422, nom inchange" "422/Zz Moderee" "$CODE/$(gname $GA)"
modpost "$COK" zz_test_h4 "$PWO" "/guildes/$GA/renommer" "name=Les Admins" "reason=zz-test-nom"
check "nom reserve : 422" "422/Zz Moderee" "$CODE/$(gname $GA)"
modpost "$COK" zz_test_h4 "$PWO" "/guildes/$GA/renommer" "name=zz autre" "reason=zz-test-nom"
check "nom deja pris par une autre guilde (casse differente) : 422, message clair" "422/oui/Zz Moderee" "$CODE/$(yn has 'déjà pris')/$(gname $GA)"
modpost "$COK" zz_test_h4 "$PWO" "/guildes/$GA/renommer" "name=Zz Propre" "reason=zz-test-nom-offensant"
check "renommage : redirection vers la fiche, nouveau nom et forme normalisee" "302//guildes/$GA/Zz Propre/zz propre" "$CODE/$(loc)/$(gname $GA)/$(sql "SELECT name_key FROM guilds WHERE id=$GA")"
check "historique de la guilde : « renamed » sans acteur (la moderation reste anonyme)" "1/NULL/hq" \
  "$(sql "SELECT COUNT(*) FROM guild_log WHERE guild_id=$GA AND action='renamed'")/$(sql "SELECT IFNULL(actor_id,'NULL') FROM guild_log WHERE guild_id=$GA AND action='renamed'")/$(sql "SELECT detail FROM guild_log WHERE guild_id=$GA AND action='renamed'")"
check "audit : guild.rename ok, ancien et nouveau nom, motif" "1/oui" "$(audit_n guild.rename "result='ok'")/$(yn test -n "$(sql "SELECT 1 FROM hq_audit_log WHERE seq > $S0 AND action='guild.rename' AND result='ok' AND details LIKE '%Zz Moderee%' AND details LIKE '%Zz Propre%' AND details LIKE '%zz-test-nom-offensant%'")")"
check "audit : les refus (motif, nom reserve, nom pris) sont journalises" 3 "$(audit_n guild.rename "result='denied'")"
check "le joueur voit le nouveau nom" "Zz Propre" "$($GCLI view $B | grep -o '"name":"Zz Propre"' | head -1 | cut -d'"' -f4)"

# ===================================================== 3. Geler : effets dans le jeu
modpost "$COK" zz_test_h4 "$PWO" "/guildes/$GA/geler" "reason=zz-test-gel"
check "gel : redirection, guilde gelee, historique « frozen », audit guild.freeze" "302/frozen/1/1" "$CODE/$(gstatus $GA)/$(sql "SELECT COUNT(*) FROM guild_log WHERE guild_id=$GA AND action='frozen'")/$(audit_n guild.freeze "result='ok'")"
modpost "$COK" zz_test_h4 "$PWO" "/guildes/$GA/geler" "reason=zz-test-gel"
check "geler une guilde deja gelee : 422" 422 "$CODE"
check "gelee : un don est refuse (guild_frozen), rien ne bouge" "guild_frozen/0" "$(donate $B 10 zz-mb-00000001-test)/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$B AND reason='guild_donation'")"
check "gelee : inviter est refuse (guild_frozen)" "ERR guild_frozen" "$($GCLI invite $A zz_test_mx)"
check "gelee : entrer (mode libre) est refuse (guild_frozen)" "ERR guild_frozen" "$($GCLI join $X $GA)"
check "gelee : changer le mode est refuse (guild_frozen)" "ERR guild_frozen" "$($GCLI mode $A invite)"
check "gelee : la vue dit « gelee » et ne propose aucune action" "oui/oui" "$(yn grep -q '"frozen":true' <<<"$($GCLI view $A)")/$(yn grep -q '"can":\[\]' <<<"$($GCLI view $A)")"
check "gelee : absente de la recherche des joueurs" 0 "$(gphp 'echo count(App\Game\Guild::search("zz propre")["guilds"]);')"
sql "UPDATE guilds SET created_at = created_at - INTERVAL 30 DAY WHERE id=$GA"
check "gelee : aucun evenement ne s'ouvre (meme ancienne et active)" "null" "$(gphp 'echo App\Game\GuildEvents::openOne('$GA', "auto") ?? "null";')"
check "gelee : un membre peut toujours la quitter" "OK null" "$($GCLI leave $B)"
check "declencheur : le jeu ne peut pas degeler la guilde (1644)" 1644 "$(gphp 'try{App\Core\Db::exec("UPDATE guilds SET status = '"'"'active'"'"' WHERE id = '$GA'");echo "ACCEPTE";}catch(PDOException $e){echo $e->errorInfo[1];}')"

# ===================================================== 4. Degeler
modpost "$COK" zz_test_h4 "$PWO" "/guildes/$GA/degeler" "reason=zz-test-degel"
check "degel : guilde active, historique « unfrozen », audit guild.unfreeze" "302/active/1/1" "$CODE/$(gstatus $GA)/$(sql "SELECT COUNT(*) FROM guild_log WHERE guild_id=$GA AND action='unfrozen'")/$(audit_n guild.unfreeze "result='ok'")"
$GCLI join $B $GA >/dev/null
check "degelee : les dons fonctionnent de nouveau" OK "$(donate $B 10 zz-mb-00000002-test)"

# ===================================================== 5. Guilde dissoute : le HQ n'y touche pas
$GCLI leave $C >/dev/null
check "la seconde guilde est dissoute (fondateur seul parti)" dissolved "$(gstatus $GC)"
modpost "$COK" zz_test_h4 "$PWO" "/guildes/$GC/geler" "reason=zz-test-dissoute"
check "HQ : geler une guilde dissoute est refuse (422), rien ne change" "422/dissolved" "$CODE/$(gstatus $GC)"
check "declencheur : meme en SQL direct, le HQ ne modifie pas une guilde dissoute (1644)" 1644 "$(hphp 'try{App\Core\Db::exec("UPDATE guilds SET status = '"'"'frozen'"'"' WHERE id = '$GC'");echo "ACCEPTE";}catch(PDOException $e){echo $e->errorInfo[1];}')"
check "declencheur : le HQ ne dissout pas une guilde (1644)" 1644 "$(hphp 'try{App\Core\Db::exec("UPDATE guilds SET status = '"'"'dissolved'"'"', name_key = NULL WHERE id = '$GA'");echo "ACCEPTE";}catch(PDOException $e){echo $e->errorInfo[1];}')"

# ===================================================== 6. Reglages : classe C
tlogin zz_test_h1 "$PWA"; CAK=$CK
tlogin zz_test_h2 "$PWF"; CFK=$CK
req GET /reglages "$CAK"
check "administrateur : page des reglages, valeurs et bornes affichees" "200/oui/oui" "$CODE/$(yn has 'guild_reactor_retry_hours')/$(yn has 'Demander un changement')"
setpost "$COK" zz_test_h4 "$PWO" guild_reactor_retry_hours 30 "zz-test-moderateur"
check "moderateur : demander un changement refuse (403)" 403 "$CODE"
RES=""
for bad in "abc" "" "1.5" "0" "721" "$R0"; do setpost "$CAK" zz_test_h1 "$PWA" guild_reactor_retry_hours "$bad" "zz-test-valeur"; RES="$RES$CODE,"; done
check "valeurs refusees (texte, vide, decimal, sous la borne, au-dessus, identique) : toutes en 422" "422,422,422,422,422,422," "$RES"
check "aucune demande creee par ces refus" 0 "$(sql "SELECT COUNT(*) FROM hq_tunable_requests WHERE requested_by=$H1")"
setpost "$CAK" zz_test_h1 "$PWA" guild_reactor_retry_hours $((R0 + 1)) "zz-test-changement"
RQ=$(sql "SELECT MAX(id) FROM hq_tunable_requests WHERE requested_by=$H1")
check "demande deposee : en attente, ancienne valeur gardee, le reglage n'a PAS encore change" "302/pending/$R0/$R0" "$CODE/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ")/$(sql "SELECT old_value FROM hq_tunable_requests WHERE id=$RQ")/$(tun guild_reactor_retry_hours)"
setpost "$CAK" zz_test_h1 "$PWA" guild_reactor_retry_hours $((R0 + 2)) "zz-test-doublon"
check "seconde demande pour le meme reglage : 422 (une seule en attente)" 422 "$CODE"
req GET "/reglages/demande/$RQ/decision" "$CAK"
check "le demandeur ne peut pas examiner sa propre demande (redirection)" "302//reglages" "$CODE/$(loc)"
decpost "$CAK" zz_test_h1 "$PWA" "$RQ" approve
check "le demandeur ne peut pas l'approuver : rien ne change" "$R0/pending" "$(tun guild_reactor_retry_hours)/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ")"
check "service (seconde barriere, sans passer par le controleur) : le demandeur ne peut pas approuver" "same_person/$R0/pending" \
  "$(hphp 'try{Hq\Security\TunableRequests::decide(["id"=>'$H1',"username"=>"zz_test_h1","role_slug"=>"admin"],'$RQ',"approve");echo "ACCEPTE";}catch(Throwable $e){echo $e->getMessage();}')/$(tun guild_reactor_retry_hours)/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ")"
decpost "$CFK" zz_test_h2 "$PWF" "$RQ" approve
check "approuvee par un AUTRE compte : le reglage change, auteur enregistre" "302/$((R0 + 1))/approved/hq:zz_test_h2" "$CODE/$(tun guild_reactor_retry_hours)/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ")/$(sql "SELECT updated_by FROM game_tunables WHERE name='guild_reactor_retry_hours'")"
check "le jeu lit tout de suite la nouvelle valeur" "$((R0 + 1))" "$(gphp 'echo App\Game\Guild::settings()["guild_reactor_retry_hours"];')"
check "audit : settings.request puis settings.approve" "1/1" "$(audit_n settings.request "result='ok' AND target_id='guild_reactor_retry_hours'")/$(audit_n settings.approve "result='ok'")"
# Perimee : la valeur change entre la demande et l'approbation
setpost "$CAK" zz_test_h1 "$PWA" guild_reactor_storage_bonus $((B0 + 100)) "zz-test-perime"
RQ2=$(sql "SELECT MAX(id) FROM hq_tunable_requests WHERE requested_by=$H1")
sql "UPDATE game_tunables SET int_value = $((B0 + 50)) WHERE name = 'guild_reactor_storage_bonus'"
req GET "/reglages/demande/$RQ2/decision" "$CFK"
check "examen : le HQ previent que la valeur a change depuis la demande" "200/oui" "$CODE/$(yn has 'a changé depuis la demande')"
check "examen : aucune decision cochee par defaut" 0 "$(grep -c 'checked' $BODY)"
decpost "$CFK" zz_test_h2 "$PWF" "$RQ2" ""
check "decision absente : refusee (422), rien n'est ecrit" "422/$((B0 + 50))/pending" "$CODE/$(tun guild_reactor_storage_bonus)/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ2")"
decpost "$CFK" zz_test_h2 "$PWF" "$RQ2" approve
check "approbation d'une demande perimee : rien n'est ecrit, demande « stale », audit settings.stale" "$((B0 + 50))/stale/1" "$(tun guild_reactor_storage_bonus)/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ2")/$(audit_n settings.stale "result='ok'")"
setpost "$CAK" zz_test_h1 "$PWA" guild_reactor_storage_bonus $((B0 + 200)) "zz-test-refus"
RQ3=$(sql "SELECT MAX(id) FROM hq_tunable_requests WHERE requested_by=$H1")
decpost "$CFK" zz_test_h2 "$PWF" "$RQ3" reject
check "refus : rien n'est ecrit, demande « rejected »" "$((B0 + 50))/rejected" "$(tun guild_reactor_storage_bonus)/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ3")"
setpost "$CAK" zz_test_h1 "$PWA" guild_reactor_storage_bonus $((B0 + 300)) "zz-test-retrait"
RQ4=$(sql "SELECT MAX(id) FROM hq_tunable_requests WHERE requested_by=$H1")
page /reglages "$CAK"
req POST "/reglages/demande/$RQ4/retirer" "$CAK" "_csrf=$CS"
check "retrait par le demandeur : « cancelled », rien n'est ecrit" "cancelled/$((B0 + 50))" "$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ4")/$(tun guild_reactor_storage_bonus)"
sql "UPDATE hq_tunable_requests SET created_at = UTC_TIMESTAMP() - INTERVAL 2 DAY, expires_at = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE id=$RQ4" 2>/dev/null
setpost "$CAK" zz_test_h1 "$PWA" guild_reactor_storage_bonus $((B0 + 400)) "zz-test-expire"
RQ5=$(sql "SELECT MAX(id) FROM hq_tunable_requests WHERE requested_by=$H1")
sql "UPDATE hq_tunable_requests SET created_at = UTC_TIMESTAMP() - INTERVAL 2 DAY, expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$RQ5"
decpost "$CFK" zz_test_h2 "$PWF" "$RQ5" approve
check "demande echue (24 h) : l'approbation ne change rien" "$((B0 + 50))/pending" "$(tun guild_reactor_storage_bonus)/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ5")"
setpost "$CAK" zz_test_h1 "$PWA" guild_reactor_storage_bonus $((B0 + 500)) "zz-test-apres-echeance"
check "une demande echue ne bloque pas une nouvelle demande" "302/cancelled" "$CODE/$(sql "SELECT status FROM hq_tunable_requests WHERE id=$RQ5")"
check "contrainte en base : une valeur hors bornes est refusee meme en SQL direct par le HQ (4025)" 4025 "$(hphp 'try{App\Core\Db::exec("UPDATE game_tunables SET int_value = 999999999 WHERE name = '"'"'guild_reactor_retry_hours'"'"'");echo "ACCEPTE";}catch(PDOException $e){echo $e->errorInfo[1];}')"

# ===================================================== 7. Integrite
check "HQ : aucun controleur ne traite une decision absente comme une approbation" 0 "$(grep -rc "=== 'reject' ? 'reject' : 'approve'" $V/hq/Controllers | awk -F: '{n+=$2} END {print n+0}')"
NDEC=$(grep -l 'name="decision"' $V/hq/Views/*.php | wc -l) # 5 en 0.2-4, 6 depuis 0.2-5 (dissolution)
check "HQ : chaque page de decision ($NDEC) exige un choix explicite (rien de coche par defaut)" "oui/0/$NDEC" "$(yn test "$NDEC" -ge 5)/$(grep -l 'name="decision" value="approve" checked' $V/hq/Views/*.php | wc -l)/$(grep -l 'name="decision" value="approve" required' $V/hq/Views/*.php | wc -l)"
check "chaine d'audit du HQ intacte" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
OUT=$(runuser -u vs-game -- php $V/app/cli_journal.php verify 2>&1); RC=$?
check "cli_journal.php verify (registres des joueurs et des guildes) : conforme" "0" "$RC"
