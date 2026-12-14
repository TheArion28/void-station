#!/bin/bash
# Etape 0.1b-2 - energie de la station et pannes de reacteur : modele branche sur la station, activation par le jeu,
# metal produit pendant un delestage, demandes et decisions au HQ (classe C).
# A lancer en root sur web-vm-01, APRES la migration 010 et ses droits :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-12.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin avec leur registre, leur station et leurs pannes).
# Aucun e-mail n'est envoye. Le temps est avance en modifiant les dates en base, jamais l'horloge du serveur.
# Les entrees du journal d'audit produites par ce test RESTENT (journal en ajout seul) : elles portent des noms zz_test_*.
set -u
V=/var/www/voidstation.shendow.fr
HOSTHQ=hq-voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0
PWF='Fondateur-Phrase-Test-Alpha-71'; PWA='Admin-Phrase-Test-Beta-92'; PWM='Auditeur-Phrase-Test-Delta-55'
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')

# Garde-fous : le code doit compiler ET se charger, la migration et les nouveaux fichiers etre en place
LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
if [ -n "$LINT" ]; then echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP (aucun test n'a ete lance) :"; echo "$LINT"; exit 1; fi
LOAD=$(php $V/database/tests/check-load.php 2>&1)
if [ "$LOAD" != "OK" ]; then echo "UNE CLASSE NE SE CHARGE PAS - STOP (aucun test n'a ete lance) : $LOAD"; exit 1; fi
grep -q '^LEDGER_KEY=[a-f0-9]\{64\}$' $V/config/game/.env && grep -q '^HQ_AUDIT_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env || { echo "LEDGER_KEY ou HQ_AUDIT_KEY absente - STOP"; exit 1; }
[ "$($M -N -e "SELECT COUNT(*) FROM schema_migrations WHERE version='010_energy'")" = 1 ] || { echo "migration 010 non appliquee - STOP"; exit 1; }
grep -q 'settleEnergy' $V/app/Game/Station.php || { echo "Station.php n'est pas la version 0.1b - STOP"; exit 1; }
grep -q 'FaultActivator' $V/app/cron.php || { echo "cron.php n'est pas la version 0.1b - STOP"; exit 1; }
grep -q "'fault_active'" $V/app/Http/StationController.php || echo "AVERTISSEMENT : StationController.php n'a pas ete corrige ('fault_active' => 409) : l'API repondrait 500 au lieu de 409 (non teste ici)"

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM station_faults WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_adjustments WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%';
       DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM stations WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM users WHERE username LIKE 'zz\_test\_%';
       DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "--- rapprochement final (derniere ligne visible dans le HQ) : $(runuser -u vs-game -- php $V/app/cli_reconcile.php 2>&1 | head -n1 | cut -c1-120)"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), HQ $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'"), pannes $(sql "SELECT COUNT(*) FROM station_faults WHERE reason LIKE 'zz-test%'"), stations $(sql "SELECT COUNT(*) FROM stations WHERE user_id NOT IN (SELECT id FROM users)") (attendu : 0, 0, 0, 0)"
  echo "--- chaine d'audit apres nettoyage : $(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
}
trap cleanup EXIT

CODE=""; HDR=$T/h; BODY=$T/b
UA='Mozilla/5.0 (TestHQ12)'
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
# Valeurs de la reponse JSON de la station (les cles sont UNIQUES dans la reponse)
fld() { grep -o "\"$2\":-\\?[0-9]*" <<<"$1" | head -n1 | cut -d: -f2; }
flg() { grep -o "\"$2\":\\(true\\|false\\)" <<<"$1" | head -n1 | cut -d: -f2; }
wal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
ent() { sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1"; }
fstatus() { sql "SELECT status FROM station_faults WHERE id=$1"; }
wait_quiet() { while [ "$(date +%S | sed 's/^0//')" -ge 52 ] || [ "$(date +%S | sed 's/^0//')" -lt 3 ]; do sleep 1; done; }
cron_raw() { runuser -u vs-game -- php $V/app/cron.php 2>&1; }
cron_run() { local o i; for i in 1 2 3 4 5 6; do o=$(cron_raw); case "$o" in *"VERROU OCCUPE"*) sleep 4;; *) break;; esac; done; echo "$o"; }
# Etat de depart d'une station de test : relais repare, extracteur en marche depuis maintenant, batterie de 10 UE
setup_ext() { sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR, extractor_active=1, last_extracted_at=UTC_TIMESTAMP(), battery=600, battery_at=UTC_TIMESTAMP() WHERE user_id=$1"; }
# Panne approuvee, en attente d'activation par le jeu (comme si le HQ venait de l'approuver)
approve_fault() { # joueur duree demandeur approbateur  -> id
  sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at)
       VALUES ($1, $2, 'zz-test-panne', $3, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $4, UTC_TIMESTAMP())"
  sql "SELECT MAX(id) FROM station_faults WHERE user_id=$1"
}

echo "=== Etape 0.1b-2 : energie et pannes ($(hostname))"
S0=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")
HQ1=$(mkstaff zz_test_hq1 admin "$PWA")
HQ2=$(mkstaff zz_test_hq2 founder "$PWF")
HQ3=$(mkstaff zz_test_hq3 auditor "$PWM")
check "membres du HQ de test crees (administrateur, fondateur, auditeur)" oui "$(yn test -n "$HQ1" -a -n "$HQ2" -a -n "$HQ3")"
check "migration 010 : 3 permissions de pannes" 3 "$(sql "SELECT COUNT(*) FROM hq_permissions WHERE slug LIKE 'hq.station.fault.%'")"
check "droits par grade : fondateur 3, administrateur 3, auditeur 1 (consultation)" "3/3/1" "$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='founder' AND p.slug LIKE 'hq.station.fault.%'")/$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='admin' AND p.slug LIKE 'hq.station.fault.%'")/$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='auditor' AND p.slug LIKE 'hq.station.fault.%'")"
check "aucune batterie ne depasse 30 UE (1800 UP.minute)" oui "$(yn test "$(sql "SELECT COUNT(*) FROM stations WHERE battery > 1800")" = 0)"

# --- A. Energie sans panne
U1=$(mkuser zz_test_a1)
setup_ext $U1
R=$($SCLI state $U1)
check "sans panne, extracteur en marche : production 30, demande 28 (8+5+12+3), marge 2" "30/28/2" "$(fld "$R" production)/$(fld "$R" demand)/$(fld "$R" margin)"
check "sans panne : eclairage alimente, extracteur non deleste, pas de panne" "true/false/false" "$(flg "$R" lighting)/$(flg "$R" shed)/$(flg "$R" ongoing)"
check "batterie de depart d'une nouvelle station : 10 UE (600), 33 %" "600/1800/33" "$(fld "$R" stored)/$(fld "$R" max)/$(fld "$R" percent)"
check "panne : aucune, 0 seconde restante" "false/0" "$(flg "$R" ongoing)/$(fld "$R" ends_in)"
check "champs historiques inchanges : capacite du stock 200, taux 2 par minute" "200/2" "$(fld "$R" capacity)/$(fld "$R" rate_per_min)"
U2=$(mkuser zz_test_a2)
R=$($SCLI state $U2)
check "sans panne, extracteur non lance : demande 16 (8+5+3), marge 14, eclairage alimente" "16/14/true" "$(fld "$R" demand)/$(fld "$R" margin)/$(flg "$R" lighting)"

# --- B. Recharge de la batterie hors panne (minutes entieres, extracteur voulu constant)
sql "UPDATE stations SET battery=600, battery_at=UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE user_id=$U1"
R=$($SCLI state $U1)
check "recharge, extracteur en marche, 5 minutes : +10 (2 UP.min par minute)" 610 "$(fld "$R" stored)"
check "recharge : le point de reglage avance de 300 s (aucune minute perdue)" oui "$(yn test "$(sql "SELECT TIMESTAMPDIFF(SECOND, battery_at, UTC_TIMESTAMP()) BETWEEN 0 AND 10 FROM stations WHERE user_id=$U1")" = 1)"
R=$($SCLI state $U1)
check "recharge : une seconde lecture ne recharge pas deux fois" 610 "$(fld "$R" stored)"
sql "UPDATE stations SET battery=600, battery_at=UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE user_id=$U2"
R=$($SCLI state $U2)
check "recharge, extracteur arrete, 5 minutes : +50 (10 UP.min par minute)" 650 "$(fld "$R" stored)"
sql "UPDATE stations SET battery=1790, battery_at=UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE user_id=$U2"
R=$($SCLI state $U2)
check "recharge : plafonnee a 30 UE (1800)" "1800/100" "$(fld "$R" stored)/$(fld "$R" percent)"

# --- C. Activation d'une panne approuvee par le jeu
wait_quiet
U3=$(mkuser zz_test_c3)
setup_ext $U3
F3=$(approve_fault $U3 90 $HQ1 $HQ2)
check "avant la lecture : la panne approuvee n'est pas encore activee" "approved/NULL" "$(fstatus $F3)/$(sql "SELECT IFNULL(fault_from,'NULL') FROM station_faults WHERE id=$F3")"
R=$($SCLI state $U3)
check "activation a la premiere lecture : panne en cours, reacteur a 15 UP" "true/15" "$(flg "$R" ongoing)/$(fld "$R" production)"
check "panne en cours, batterie de 10 UE : extracteur maintenu, eclairage deleste, demande 25, marge -10" "false/false/25/-10" "$(flg "$R" shed)/$(flg "$R" lighting)/$(fld "$R" demand)/$(fld "$R" margin)"
check "panne : 90 minutes de duree, fin dans environ 1 h 30" oui "$(yn test "$(sql "SELECT TIMESTAMPDIFF(SECOND, fault_from, fault_until) FROM station_faults WHERE id=$F3")" = 5400 -a "$(fld "$R" ends_in)" -le 5400 -a "$(fld "$R" ends_in)" -ge 5380)"
check "activation : batterie de depart memorisee (600), statut inchange" "600/approved" "$(sql "SELECT start_battery FROM station_faults WHERE id=$F3")/$(fstatus $F3)"
FROM1=$(sql "SELECT fault_from FROM station_faults WHERE id=$F3")
R2=$($SCLI state $U3)
check "seconde lecture : meme panne, meme debut, pas de seconde activation" "$FROM1/1" "$(sql "SELECT fault_from FROM station_faults WHERE id=$F3")/$(sql "SELECT COUNT(*) FROM station_faults WHERE user_id=$U3")"
U4=$(mkuser zz_test_c4)
sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE user_id=$U4"
F4=$(approve_fault $U4 30 $HQ1 $HQ2)
$SCLI state $U4 >/dev/null
check "panne active sur une station dont l'extracteur n'est pas lance : demarrage refuse (fault_active)" "ERR fault_active" "$($SCLI extract $U4)"
check "demarrage refuse : l'extracteur reste arrete" 0 "$(sql "SELECT extractor_active FROM stations WHERE user_id=$U4")"

# --- D. Metal produit pendant un delestage (aucun rattrapage) : scenario de la feuille, panne de 90 min
U5=$(mkuser zz_test_d5)
setup_ext $U5
T=$(sql "SELECT UTC_TIMESTAMP() - INTERVAL 65 MINUTE")
sql "UPDATE stations SET last_extracted_at='$T' WHERE user_id=$U5"
sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at, fault_from, fault_until, start_battery)
     VALUES ($U5, 90, 'zz-test-scenario', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP(), '$T', DATE_ADD('$T', INTERVAL 90 MINUTE), 600)"
FS=$(sql "SELECT MAX(id) FROM station_faults WHERE user_id=$U5")
R=$($SCLI state $U5)
check "65 min apres le debut de la panne : 60 min alimentees = 120 unites, inscrites (40 + 120)" "160/0" "$(fld "$R" metal)/$(fld "$R" pending)"
check "65 min : batterie vide, extracteur deleste, demande 13, marge 2" "true/0/13/2" "$(flg "$R" shed)/$(fld "$R" stored)/$(fld "$R" demand)/$(fld "$R" margin)"
check "65 min : la fenetre d'extraction s'arrete exactement au debut du delestage (+3600 s)" 3600 "$(sql "SELECT TIMESTAMPDIFF(SECOND, '$T', last_extracted_at) FROM stations WHERE user_id=$U5")"
check "65 min : une seule ecriture d'extraction de +120 au registre" "2/120" "$(ent $U5)/$(sql "SELECT delta FROM ledger_entries WHERE user_id=$U5 AND reason='extraction'")"
check "65 min : registre du joueur intact" CLEAN "$($LCLI verify $U5)"
R=$($SCLI state $U5)
check "lecture suivante pendant le delestage : rien n'est produit ni ecrit" "160/0/2" "$(fld "$R" metal)/$(fld "$R" pending)/$(ent $U5)"
# Panne terminee depuis 5 minutes : 30 min de delestage (pas 6, 7, 8), puis l'extracteur reprend a la fin de la panne
T2=$(sql "SELECT UTC_TIMESTAMP() - INTERVAL 5715 SECOND")   # 95 min + 15 s : marge des deux cotes de la minute entiere
sql "UPDATE station_faults SET fault_from='$T2', fault_until=DATE_ADD('$T2', INTERVAL 90 MINUTE) WHERE id=$FS"
sql "UPDATE stations SET last_extracted_at=DATE_ADD('$T2', INTERVAL 60 MINUTE) WHERE user_id=$U5"
R=$($SCLI state $U5)
PEND=$(fld "$R" pending)
check "5 min apres la fin de la panne : 300 s alimentees = 10 unites en attente (pas de rattrapage des 30 min delestees)" oui "$(yn test "$PEND" -ge 10 -a "$PEND" -le 11)"
check "5 min apres la fin : metal visible = inscrit (160) + en attente, rien de nouveau au registre" "$((160 + PEND))/2" "$(fld "$R" metal)/$(ent $U5)"
check "panne terminee : repliee en 'done', batterie recomposee (60 a la fin + 5 min x 2 = 70), reacteur nominal" "done/70/30/false" "$(fstatus $FS)/$(fld "$R" stored)/$(fld "$R" production)/$(flg "$R" ongoing)"
check "apres la panne : extracteur de nouveau alimente, eclairage alimente, demande 28" "false/true/28" "$(flg "$R" shed)/$(flg "$R" lighting)/$(fld "$R" demand)"
check "batterie persistee apres la panne : 70, point de reglage en place" "70/1" "$(sql "SELECT battery FROM stations WHERE user_id=$U5")/$(sql "SELECT battery_at >= DATE_ADD('$T2', INTERVAL 90 MINUTE) FROM stations WHERE user_id=$U5")"
R=$($SCLI state $U5)
check "lecture suivante : etat identique (pas de double repli, pas de double recharge)" "70/done" "$(fld "$R" stored)/$(fstatus $FS)"
check "registre du joueur intact apres la panne" CLEAN "$($LCLI verify $U5)"

# --- E. Ce que le jeu refuse d'activer (il ne fait pas confiance au HQ)
U6=$(mkuser zz_test_e6); FE1=$(approve_fault $U6 60 $HQ1 $HQ1)
$SCLI state $U6 >/dev/null
check "meme personne demandeur et approbateur : refusee par le jeu" "failed/same_person/NULL" "$(fstatus $FE1)/$(sql "SELECT result_code FROM station_faults WHERE id=$FE1")/$(sql "SELECT IFNULL(fault_from,'NULL') FROM station_faults WHERE id=$FE1")"
U7=$(mkuser zz_test_e7); FE2=$(approve_fault $U7 95 $HQ1 $HQ2)
$SCLI state $U7 >/dev/null
check "duree hors limites (95) : refusee par le jeu" "failed/duration" "$(fstatus $FE2)/$(sql "SELECT result_code FROM station_faults WHERE id=$FE2")"
U8=$(mkuser zz_test_e8); FE3=$(approve_fault $U8 60 $HQ1 $HQ2)
sql "UPDATE station_faults SET decided_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE id=$FE3"
$SCLI state $U8 >/dev/null
check "approbation vieille de plus de 24 h : refusee (perimee)" "failed/stale" "$(fstatus $FE3)/$(sql "SELECT result_code FROM station_faults WHERE id=$FE3")"
check "panne refusee : la station reste en production nominale" "false/30" "$(flg "$($SCLI state $U8)" ongoing)/$(fld "$($SCLI state $U8)" production)"
U9=$(mkuser zz_test_e9); FE4=$(approve_fault $U9 60 $HQ1 $HQ2)
sql "UPDATE station_faults SET status='approved', fault_from=NULL WHERE id=$FE4"
sql "UPDATE users SET status='suspended' WHERE id=$U9"
check "joueur suspendu : la station est inaccessible, la panne reste en attente (le cron la declarera perimee)" "ERR no_user/approved" "$($SCLI state $U9)/$(fstatus $FE4)"
sql "UPDATE users SET status='active' WHERE id=$U9"
sql "UPDATE station_faults SET status='cancelled' WHERE id=$FE4"

# --- F. Cote HQ : demande, approbation par un autre compte, activation par le cron
UP=$(mkuser zz_test_f1)
sql "INSERT INTO users (username, email, password_hash, status) VALUES ('zz_test_pend', 'zz_test_pend@example.com', '$HASH', 'pending')"
UPEND=$(sql "SELECT id FROM users WHERE username='zz_test_pend'")
tlogin zz_test_hq3 "$PWM"; CMK=$CK
req GET /pannes "$CMK"
check "auditeur : page Pannes accessible (consultation)" 200 "$CODE"
check "auditeur : aucun lien ni formulaire d'action sur les pannes" 0 "$(grep -c -E 'href="/pannes/[0-9]+/decision|action="/pannes/' $BODY)"
req GET "/pannes/joueur/$UP" "$CMK"
check "auditeur : formulaire de demande de panne refuse (403)" 403 "$CODE"
req GET "/economie/joueur/$UP" "$CMK"
check "auditeur : fiche joueur sans lien pour declencher une panne" 0 "$(grep -c '/pannes/joueur/' $BODY)"

tlogin zz_test_hq1 "$PWA"; CAK=$CK
req GET /pannes "$CAK"
check "page Pannes : aucun script ni style en ligne" 0 "$(grep -c -E '<script|<style|[[:space:]]style=' $BODY)"
req GET "/economie/joueur/$UP" "$CAK"
check "administrateur : la fiche joueur propose de declencher une panne" 1 "$(grep -c 'href="/pannes/joueur/' $BODY)"
page "/pannes/joueur/$UP" "$CAK"
check "administrateur : formulaire de demande de panne" "200/oui" "$CODE/$(yn has 'name="minutes"')"
req GET "/pannes/joueur/$UPEND" "$CAK"
check "joueur non actif ou sans station : formulaire refuse (redirection)" "302//pannes" "$CODE/$(loc)"
req GET "/pannes/joueur/999999999" "$CAK"
check "joueur inexistant : formulaire refuse (redirection)" "302//pannes" "$CODE/$(loc)"

RES=""
for bad in "0" "5" "15" "185" "190" "abc" "" " " "9e1" "-10" "+90" "09 0"; do
  page "/pannes/joueur/$UP" "$CAK"
  mapfile -t SU < <(stepup zz_test_hq1 "$PWA")
  req POST "/pannes/joueur/$UP" "$CAK" "_csrf=$CS" "minutes=$bad" "reason=zz-test-duree-invalide" "${SU[0]}" "${SU[1]}"
  RES="$RES$CODE,"
done
check "durees invalides refusees (0, 5, 15, 185, 190, abc, vide, espace, 9e1, -10, +90, 09 0) : toutes en 422" "422,422,422,422,422,422,422,422,422,422,422,422," "$RES"
check "durees invalides : aucune demande creee" 0 "$(sql "SELECT COUNT(*) FROM station_faults WHERE user_id=$UP")"
page "/pannes/joueur/$UP" "$CAK"
mapfile -t SU < <(stepup zz_test_hq1 "mauvais-mot-de-passe-xx")
req POST "/pannes/joueur/$UP" "$CAK" "_csrf=$CS" "minutes=90" "reason=zz-test-ressaisie" "${SU[0]}" "${SU[1]}"
check "mauvais mot de passe a la ressaisie : refuse, aucune demande" "403/0" "$CODE/$(sql "SELECT COUNT(*) FROM station_faults WHERE user_id=$UP")"
page "/pannes/joueur/$UP" "$CAK"
mapfile -t SU < <(stepup zz_test_hq1 "$PWA")
req POST "/pannes/joueur/$UP" "$CAK" "_csrf=$CS" "minutes=90" "reason=ok" "${SU[0]}" "${SU[1]}"
check "motif trop court : refuse" 422 "$CODE"

page "/pannes/joueur/$UP" "$CAK"
mapfile -t SU < <(stepup zz_test_hq1 "$PWA")
req POST "/pannes/joueur/$UP" "$CAK" "_csrf=$CS" "minutes=90" "reason=zz-test-panne de test" "${SU[0]}" "${SU[1]}"
check "demande valide deposee" "302//pannes" "$CODE/$(loc)"
FH=$(sql "SELECT id FROM station_faults WHERE user_id=$UP ORDER BY id DESC LIMIT 1")
check "demande : en attente, 90 minutes, valable 24 h" "pending/90/1" "$(fstatus $FH)/$(sql "SELECT duration_min FROM station_faults WHERE id=$FH")/$(sql "SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), expires_at) BETWEEN 1438 AND 1440 FROM station_faults WHERE id=$FH")"
check "la demande n'a aucun effet sur la station tant qu'elle n'est pas approuvee" "false/30" "$(flg "$($SCLI state $UP)" ongoing)/$(fld "$($SCLI state $UP)" production)"
check "audit : demande journalisee avec la duree et le motif" 1 "$(audit_n station.fault.request "actor='zz_test_hq1' AND result='ok' AND details LIKE '%\"minutes\":90%'")"
page "/pannes/joueur/$UP" "$CAK"
check "une seule panne ouverte par joueur : formulaire indisponible" "302//pannes" "$CODE/$(loc)"
page /pannes "$CAK"
mapfile -t SU < <(stepup zz_test_hq1 "$PWA")
req POST "/pannes/joueur/$UP" "$CAK" "_csrf=$CS" "minutes=30" "reason=zz-test-second-envoi" "${SU[0]}" "${SU[1]}"
check "une seule panne ouverte : un second envoi direct est refuse (422), aucune ligne en plus" "422/1" "$CODE/$(sql "SELECT COUNT(*) FROM station_faults WHERE user_id=$UP")"
check "second envoi refuse : le motif est journalise (fault_open)" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='station.fault.request' AND result='denied' AND details LIKE '%fault_open%'")" -ge 1)"

req GET "/pannes/$FH/decision" "$CAK"
check "le demandeur n'a pas de formulaire de decision sur sa demande" "302//pannes" "$CODE/$(loc)"
page /pannes "$CAK"
check "le demandeur voit 'Retirer', pas 'Examiner'" "1/0" "$(grep -c "pannes/$FH/retirer" $BODY)/$(grep -c "pannes/$FH/decision" $BODY)"
mapfile -t SU < <(stepup zz_test_hq1 "$PWA")
req POST "/pannes/$FH/decision" "$CAK" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
check "auto-approbation refusee, demande inchangee" "302/pending" "$CODE/$(fstatus $FH)"
check "audit : tentative d'auto-approbation journalisee" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='station.fault.approve' AND result='denied' AND details LIKE '%same_person%'")" -ge 1)"
req GET "/pannes/$FH/decision" "$CMK"
check "auditeur : pas de permission d'approuver (403)" 403 "$CODE"

tlogin zz_test_hq2 "$PWF"; CF=$CK
wait_quiet
req GET "/pannes/$FH/decision" "$CF"
check "fondateur : formulaire de decision" "200/oui" "$CODE/$(yn has 'zz-test-panne de test')"
CS=$(csrf_of)
req POST "/pannes/$FH/decision" "$CF" "_csrf=$CS" "decision=approve" "password=mauvais-mot-de-passe-zz" "code=000000"
check "decision avec une mauvaise ressaisie : refusee" "403/pending" "$CODE/$(fstatus $FH)"
page "/pannes/$FH/decision" "$CF"
mapfile -t SU < <(stepup zz_test_hq2 "$PWF")
req POST "/pannes/$FH/decision" "$CF" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
check "approbation par un autre compte : acceptee" "302/approved" "$CODE/$(fstatus $FH)"
check "approbation : la panne n'est PAS encore activee (c'est le jeu qui l'active)" "NULL" "$(sql "SELECT IFNULL(fault_from,'NULL') FROM station_faults WHERE id=$FH")"
check "approbation : approbateur et date enregistres" "1/1" "$(sql "SELECT decided_by=$HQ2 FROM station_faults WHERE id=$FH")/$(sql "SELECT decided_at IS NOT NULL FROM station_faults WHERE id=$FH")"
check "audit : approbation journalisee avec le demandeur" 1 "$(audit_n station.fault.approve "actor='zz_test_hq2' AND result='ok' AND details LIKE '%requested_by%'")"
page /pannes "$CF"
check "liste : approuvee, activation par le jeu en attente" oui "$(yn has 'activation par le jeu')"

wait_quiet
OUT=$(cron_run)
check "cron : la panne approuvee est activee sans attendre le joueur" "1/5400" "$(sql "SELECT fault_from IS NOT NULL FROM station_faults WHERE id=$FH")/$(sql "SELECT TIMESTAMPDIFF(SECOND, fault_from, fault_until) FROM station_faults WHERE id=$FH")"
check "cron : le resume mentionne les pannes traitees" oui "$(yn grep -q -E 'pannes=[1-9]' <<<"$OUT")"
check "la station du joueur est en panne" "true/15" "$(flg "$($SCLI state $UP)" ongoing)/$(fld "$($SCLI state $UP)" production)"
page /pannes "$CF"
check "liste : panne en cours" oui "$(yn has 'En cours')"

# Retrait, refus, expiration
UQ=$(mkuser zz_test_f2)
tlogin zz_test_hq1 "$PWA"; CAK=$CK
page "/pannes/joueur/$UQ" "$CAK"
mapfile -t SU < <(stepup zz_test_hq1 "$PWA")
req POST "/pannes/joueur/$UQ" "$CAK" "_csrf=$CS" "minutes=10" "reason=zz-test-a-retirer" "${SU[0]}" "${SU[1]}"
FQ=$(sql "SELECT id FROM station_faults WHERE user_id=$UQ ORDER BY id DESC LIMIT 1")
page /pannes "$CAK"
req POST "/pannes/$FQ/retirer" "$CAK" "_csrf=$CS"
check "le demandeur retire sa demande" "302/cancelled" "$CODE/$(fstatus $FQ)"
check "audit : retrait journalise" 1 "$(audit_n station.fault.cancel "actor='zz_test_hq1' AND result='ok'")"
page "/pannes/joueur/$UQ" "$CAK"
mapfile -t SU < <(stepup zz_test_hq1 "$PWA")
req POST "/pannes/joueur/$UQ" "$CAK" "_csrf=$CS" "minutes=20" "reason=zz-test-a-refuser" "${SU[0]}" "${SU[1]}"
FR=$(sql "SELECT id FROM station_faults WHERE user_id=$UQ AND status='pending' ORDER BY id DESC LIMIT 1")
tlogin zz_test_hq2 "$PWF"; CF=$CK
page "/pannes/$FR/decision" "$CF"
mapfile -t SU < <(stepup zz_test_hq2 "$PWF")
req POST "/pannes/$FR/decision" "$CF" "_csrf=$CS" "decision=reject" "${SU[0]}" "${SU[1]}"
check "refus d'une demande par un autre compte" "302/rejected" "$CODE/$(fstatus $FR)"
wait_quiet; OUT=$(cron_run)
check "cron : une demande refusee n'est jamais activee" "rejected/false" "$(fstatus $FR)/$(flg "$($SCLI state $UQ)" ongoing)"
tlogin zz_test_hq1 "$PWA"; CAK=$CK
page "/pannes/joueur/$UQ" "$CAK"
mapfile -t SU < <(stepup zz_test_hq1 "$PWA")
req POST "/pannes/joueur/$UQ" "$CAK" "_csrf=$CS" "minutes=20" "reason=zz-test-expiree" "${SU[0]}" "${SU[1]}"
FX=$(sql "SELECT id FROM station_faults WHERE user_id=$UQ AND status='pending' ORDER BY id DESC LIMIT 1")
sql "UPDATE station_faults SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$FX"
tlogin zz_test_hq2 "$PWF"; CF=$CK
req GET "/pannes/$FX/decision" "$CF"
check "demande expiree : plus de formulaire de decision" "302//pannes" "$CODE/$(loc)"
wait_quiet; OUT=$(cron_run)
check "cron : une demande jamais traitee passe a 'expired'" expired "$(fstatus $FX)"
sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at)
     VALUES ($UQ, 30, 'zz-test-perimee', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP() - INTERVAL 2 DAY)"
FP=$(sql "SELECT MAX(id) FROM station_faults WHERE user_id=$UQ")
wait_quiet; OUT=$(cron_run)
check "cron : une approbation non activee depuis plus de 24 h est declaree perimee" "failed/stale" "$(fstatus $FP)/$(sql "SELECT result_code FROM station_faults WHERE id=$FP")"

# --- G. Plafond de pannes simultanees (reverifie par le jeu)
N=$(sql "SELECT COUNT(*) FROM station_faults WHERE status='approved' AND fault_from IS NOT NULL AND fault_until > UTC_TIMESTAMP()")
NEED=$((10 - N))
if [ "$NEED" -ge 0 ]; then
  for i in $(seq 1 $NEED); do
    UC=$(mkuser "zz_test_cap$i")
    sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at, fault_from, fault_until, start_battery)
         VALUES ($UC, 60, 'zz-test-filler', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 HOUR, 600)"
  done
fi
check "10 pannes actives en meme temps (le plafond du jeu)" 10 "$(sql "SELECT COUNT(*) FROM station_faults WHERE status='approved' AND fault_from IS NOT NULL AND fault_until > UTC_TIMESTAMP()")"
UL=$(mkuser zz_test_capx); FL=$(approve_fault $UL 30 $HQ1 $HQ2)
$SCLI state $UL >/dev/null
check "une 11e panne est refusee par le jeu (trop de pannes simultanees)" "failed/cap" "$(fstatus $FL)/$(sql "SELECT result_code FROM station_faults WHERE id=$FL")"
sql "DELETE FROM station_faults WHERE reason='zz-test-filler'"

# --- H. Integrite et regression
check "journal du HQ : chaine intacte apres toutes les actions" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php 2>&1 | head -n1)
check "rapprochement du registre : aucune anomalie (les pannes ne touchent pas au registre)" oui "$(yn grep -q '^OK anomalies=0' <<<"$OUT")"
IPSRC=192.0.2.10
req GET /pannes ""
check "VM2 : pannes protegees (redirection)" "302//connexion" "$CODE/$(loc)"
IPSRC=127.0.0.1
OUT=$(ssh -o BatchMode=yes root@192.0.2.10 "runuser -u vs-game -- php $V/app/cron.php" 2>&1 | tail -n 1)
check "VM2 : le cron s'execute avec le nouveau code" oui "$(yn grep -q -E '^(OK|VERROU) ' <<<"$OUT")"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
