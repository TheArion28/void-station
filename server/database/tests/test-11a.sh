#!/bin/bash
# Etape 11A - economie du HQ : ajustements de metal (classe C), application par le jeu, rapprochement du registre.
# A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-11a.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin). Aucun e-mail n'est envoye.
# Les entrees du journal d'audit produites par ce test RESTENT (journal en ajout seul) : elles portent des noms zz_test_*.
# Les ecritures du registre des joueurs de test sont supprimees avec eux (compte DBA, uniquement des comptes zz_test_*).
set -u
V=/var/www/voidstation.shendow.fr
HOSTHQ=hq-voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
LCLI="php $V/database/tests/ledger-cli.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0
PWF='Fondateur-Phrase-Test-Alpha-71'; PWA='Admin-Phrase-Test-Beta-92'; PWM='Auditeur-Phrase-Test-Delta-55'
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')

LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
if [ -n "$LINT" ]; then echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP (aucun test n'a ete lance) :"; echo "$LINT"; exit 1; fi
# Les classes de l'economie doivent se charger (sinon chaque page renvoie un 500 et tout le reste echoue pour une seule raison)
LOAD=$(php $V/database/tests/check-load.php 2>&1)
if [ "$LOAD" != "OK" ]; then echo "UNE CLASSE NE SE CHARGE PAS - STOP (aucun test n'a ete lance) : $LOAD"; exit 1; fi

grep -q '^HQ_AUDIT_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env && grep -q '^LEDGER_KEY=[a-f0-9]\{64\}$' $V/config/game/.env || { echo "HQ_AUDIT_KEY ou LEDGER_KEY absente - STOP"; exit 1; }
[ "$($M -N -e "SELECT COUNT(*) FROM schema_migrations WHERE version='009_economy'")" = 1 ] || { echo "migration 009 non appliquee - STOP"; exit 1; }

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM hq_adjustments WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_change_requests WHERE target_id IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_invitations WHERE invited_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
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
  echo "--- nettoyage fait ; comptes zz_test restants : HQ $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'"), joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), ajustements $(sql "SELECT COUNT(*) FROM hq_adjustments WHERE reason LIKE 'zz-test%'") (attendu : 0, 0, 0)"
  echo "--- chaine d'audit apres nettoyage : $(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
}
trap cleanup EXIT

CODE=""; HDR=$T/h; BODY=$T/b
UA='Mozilla/5.0 (TestHQ11A)'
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
mkplayer() { # pseudo -> id (compte actif, portefeuille ouvert avec 40 metal)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  echo "$id"
}
cron_raw() { runuser -u vs-game -- php $V/app/cron.php 2>&1; }
# Si un autre cron (cron.d des deux VM) tient le verrou a cet instant, on reessaie : le test ne doit pas dependre de la seconde exacte
cron_run() { local o i; for i in 1 2 3 4 5 6; do o=$(cron_raw); case "$o" in *"VERROU OCCUPE"*) sleep 4;; *) break;; esac; done; echo "$o"; }
# Le cron systeme tourne a la seconde 0 de chaque minute ; on lance le notre juste apres pour ne pas se marcher dessus
wait_quiet() { while [ "$(date +%S | sed 's/^0//')" -ge 52 ] || [ "$(date +%S | sed 's/^0//')" -lt 3 ]; do sleep 1; done; }
adj_status() { [ -n "${1:-}" ] && sql "SELECT status FROM hq_adjustments WHERE id=$1" || echo "(aucune-demande)"; }
metal() { [ -n "${1:-}" ] && sql "SELECT metal FROM wallets WHERE user_id=$1" || echo "(aucun-joueur)"; }

echo "=== Etape 11A : economie ($(hostname))"
S0=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")

IDF=$(mkstaff zz_test_f founder "$PWF")
IDA=$(mkstaff zz_test_a admin "$PWA")
IDM=$(mkstaff zz_test_m auditor "$PWM")
P1=$(mkplayer zz_test_p1); P2=$(mkplayer zz_test_p2); P3=$(mkplayer zz_test_p3)
check "comptes de test crees (3 membres du HQ, 3 joueurs de 40 metal)" oui "$(yn test -n "$IDF" -a -n "$IDA" -a -n "$IDM" -a -n "$P1" -a -n "$P2" -a -n "$P3")"
check "migration 009 : 3 permissions economie" 3 "$(sql "SELECT COUNT(*) FROM hq_permissions WHERE slug LIKE 'hq.economy.%'")"
check "droits par grade : fondateur 3, administrateur 3, auditeur 1 (consultation)" "3/3/1" "$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='founder' AND p.slug LIKE 'hq.economy.%'")/$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='admin' AND p.slug LIKE 'hq.economy.%'")/$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='auditor' AND p.slug LIKE 'hq.economy.%'")"
check "le HQ ne peut toujours pas ecrire dans le registre (aucun droit de modification)" "refus" "$(runuser -u vs-hq -- php -r '
define("BASE_PATH","'$V'"); define("APP_PROFILE","hq"); require BASE_PATH."/app/bootstrap.php"; App\Core\Config::load(BASE_PATH."/config/hq/.env");
try { App\Core\Db::exec("UPDATE wallets SET metal = metal + 1 WHERE user_id = 0"); echo "ok"; } catch (Throwable) { echo "refus"; }')"
check "le jeu ne peut pas modifier le montant d'une demande (droit par colonne)" "refus" "$(runuser -u vs-game -- php -r '
define("BASE_PATH","'$V'"); define("APP_PROFILE","game"); require BASE_PATH."/app/bootstrap.php"; App\Core\Config::load(BASE_PATH."/config/game/.env");
try { App\Core\Db::exec("UPDATE hq_adjustments SET delta = delta WHERE id = 0"); echo "ok"; } catch (Throwable) { echo "refus"; }')"
check "le jeu peut modifier le resultat d'une demande (statut)" "ok" "$(runuser -u vs-game -- php -r '
define("BASE_PATH","'$V'"); define("APP_PROFILE","game"); require BASE_PATH."/app/bootstrap.php"; App\Core\Config::load(BASE_PATH."/config/game/.env");
try { App\Core\Db::exec("UPDATE hq_adjustments SET status = status WHERE id = 0"); echo "ok"; } catch (Throwable) { echo "refus"; }')"

# --- Acces selon le grade
tlogin zz_test_m "$PWM"; CMK=$CK
req GET /economie "$CMK"
check "auditeur : page Economie accessible (consultation)" 200 "$CODE"
check "auditeur : aucun lien ni formulaire d'ajustement ou de decision" 0 "$(grep -c -E 'href="/economie/ajustement/|/ajustement"|action="/economie/ajustement/' $BODY)"
req GET "/economie/joueur/$P1" "$CMK"
check "auditeur : fiche d'un joueur accessible" "200/oui" "$CODE/$(yn has 'zz_test_p1')"
check "fiche joueur : pas d'adresse e-mail ni de mot de passe affiches" 0 "$(grep -c -E 'example\.com|argon2|password' $BODY)"
check "fiche joueur : pas de lien de demande pour l'auditeur" 0 "$(grep -c '/ajustement' $BODY)"
req GET "/economie/joueur/$P1/ajustement" "$CMK"
check "auditeur : formulaire d'ajustement refuse (403)" 403 "$CODE"
check "audit : consultation d'une fiche joueur journalisee" oui "$(yn test "$(audit_n economy.player.view "actor='zz_test_m'")" -ge 1)"

tlogin zz_test_a "$PWA"; CAK=$CK
req GET /economie "$CAK"
check "page Economie : aucun script ni style en ligne" 0 "$(grep -c -E '<script|<style|[[:space:]]style=' $BODY)"
req GET "/economie?q=zz_test_p" "$CAK"
check "recherche d'un joueur par debut de pseudo : les 3 joueurs de test" 3 "$(grep -c '/economie/joueur/' $BODY)"
req GET "/economie?q=%25" "$CAK"
check "recherche : un joker % n'est pas interprete (recherche invalide)" "200/oui" "$CODE/$(yn has 'Recherche invalide')"
req GET "/economie?q=zz_test_p%27%20OR%201%3D1--" "$CAK"
check "recherche : tentative d'injection refusee (recherche invalide)" "200/oui" "$CODE/$(yn has 'Recherche invalide')"
req GET "/economie?q=zz_test_p%3Cscript%3E" "$CAK"
check "recherche : balises refusees et non reflechies" "0/oui" "$(grep -c '<script>' $BODY)/$(yn has 'Recherche invalide')"

# --- Demande d'ajustement (classe C)
page "/economie/joueur/$P1/ajustement" "$CAK"
check "administrateur : formulaire d'ajustement" "200/oui" "$CODE/$(yn has 'name="delta"')"
mapfile -t SU < <(stepup zz_test_a "mauvais-mot-de-passe-xx")
req POST "/economie/joueur/$P1/ajustement" "$CAK" "_csrf=$CS" "delta=+30" "reason=zz-test-bonus" "${SU[0]}" "${SU[1]}"
check "ressaisie : mauvais mot de passe refuse (403)" "403/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_adjustments WHERE user_id=$P1")"

RES=""
for bad in "0" "101" "-101" "abc" "1.5" "1e2" "+-5" "99999" "" " "; do
  page "/economie/joueur/$P1/ajustement" "$CAK"
  mapfile -t SU < <(stepup zz_test_a "$PWA")
  req POST "/economie/joueur/$P1/ajustement" "$CAK" "_csrf=$CS" "delta=$bad" "reason=zz-test-montant-invalide" "${SU[0]}" "${SU[1]}"
  RES="$RES$CODE,"
done
check "montants invalides refuses (0, 101, -101, abc, 1.5, 1e2, +-5, 99999, vide, espace) : tous en 422" "422,422,422,422,422,422,422,422,422,422," "$RES"
check "montants invalides : aucune demande creee" 0 "$(sql "SELECT COUNT(*) FROM hq_adjustments WHERE user_id=$P1")"

page "/economie/joueur/$P1/ajustement" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/economie/joueur/$P1/ajustement" "$CAK" "_csrf=$CS" "delta=+30" "reason=ok" "${SU[0]}" "${SU[1]}"
check "motif trop court refuse" 422 "$CODE"
page "/economie/joueur/999999999/ajustement" "$CAK"
check "joueur inexistant : formulaire refuse (redirection vers l'economie)" "302//economie" "$CODE/$(loc)"
sql "INSERT INTO users (username, email, password_hash, status) VALUES ('zz_test_pend', 'zz_test_pend@example.com', '$HASH', 'pending')"
IDPEND=$(sql "SELECT id FROM users WHERE username='zz_test_pend'")
page "/economie/joueur/$IDPEND/ajustement" "$CAK"
check "joueur sans portefeuille ou non actif : formulaire refuse" "302//economie" "$CODE/$(loc)"

page "/economie/joueur/$P1/ajustement" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/economie/joueur/$P1/ajustement" "$CAK" "_csrf=$CS" "delta=+30" "reason=zz-test-bonus de test" "${SU[0]}" "${SU[1]}"
check "demande valide deposee" "302//economie" "$CODE/$(loc)"
ADJ1=$(sql "SELECT id FROM hq_adjustments WHERE user_id=$P1 ORDER BY id DESC LIMIT 1")
check "demande : en attente, +30, valable 24 h" "pending/30/1" "$(adj_status $ADJ1)/$(sql "SELECT delta FROM hq_adjustments WHERE id=$ADJ1")/$(sql "SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), expires_at) BETWEEN 1438 AND 1440 FROM hq_adjustments WHERE id=$ADJ1")"
check "le metal ne change PAS a la demande" 40 "$(metal $P1)"
check "audit : demande journalisee avec montant et motif" 1 "$(audit_n economy.adjust.request "actor='zz_test_a' AND result='ok' AND details LIKE '%\"delta\":30%'")"
page "/economie/joueur/$P1/ajustement" "$CAK"
check "une seule demande ouverte par joueur : formulaire indisponible" "302//economie" "$CODE/$(loc)"
# Le formulaire n'est qu'un confort : la vraie garantie est le refus a l'envoi. On la teste directement (envoi sans passer par le formulaire).
page /economie "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/economie/joueur/$P1/ajustement" "$CAK" "_csrf=$CS" "delta=+5" "reason=zz-test-second-ajustement" "${SU[0]}" "${SU[1]}"
check "une seule demande ouverte par joueur : un second envoi direct est refuse (422), aucune ligne en plus" "422/1" "$CODE/$(sql "SELECT COUNT(*) FROM hq_adjustments WHERE user_id=$P1")"
check "second envoi refuse : le motif du refus est journalise (adjust_open)" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='economy.adjust.request' AND result='denied' AND details LIKE '%adjust_open%'")" -ge 1)"
page "/economie/joueur/$P1" "$CAK"
check "fiche joueur : ajustement en cours signale, pas de nouveau bouton" "oui/0" "$(yn has 'en cours pour ce joueur')/$(grep -c '/ajustement"' $BODY)"

# --- Le demandeur ne peut pas approuver
req GET "/economie/ajustement/$ADJ1/decision" "$CAK"
check "le demandeur n'a pas de formulaire de decision sur sa demande" "302//economie" "$CODE/$(loc)"
page /economie "$CAK"
check "le demandeur voit 'Retirer', pas 'Examiner'" "1/0" "$(grep -c "ajustement/$ADJ1/retirer" $BODY)/$(grep -c "ajustement/$ADJ1/decision" $BODY)"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/economie/ajustement/$ADJ1/decision" "$CAK" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
check "auto-approbation refusee, demande inchangee" "302/pending" "$CODE/$(adj_status $ADJ1)"
check "audit : tentative d'auto-approbation journalisee" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='economy.adjust.approve' AND result='denied' AND details LIKE '%same_person%'")" -ge 1)"
tlogin zz_test_m "$PWM"; CMK=$CK
req GET "/economie/ajustement/$ADJ1/decision" "$CMK"
check "auditeur : pas de permission d'approuver (403)" 403 "$CODE"

# --- Le jeu n'applique JAMAIS une demande non approuvee
wait_quiet
OUT=$(cron_run)
check "cron : une demande seulement en attente n'est pas appliquee" "pending/40" "$(adj_status $ADJ1)/$(metal $P1)"

# --- Approbation par un autre compte, puis application par le jeu
tlogin zz_test_f "$PWF"; CF=$CK
req GET "/economie/ajustement/$ADJ1/decision" "$CF"
check "fondateur : formulaire de decision" "200/oui" "$CODE/$(yn has 'zz-test-bonus de test')"
CS=$(csrf_of)
req POST "/economie/ajustement/$ADJ1/decision" "$CF" "_csrf=$CS" "decision=approve" "password=mauvais-mot-de-passe-zz" "code=000000"
check "decision avec une mauvaise ressaisie : refusee" "403/pending" "$CODE/$(adj_status $ADJ1)"
page "/economie/ajustement/$ADJ1/decision" "$CF"
mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/economie/ajustement/$ADJ1/decision" "$CF" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
check "approbation par un autre compte : acceptee" "302/approved" "$CODE/$(adj_status $ADJ1)"
check "approbation : le metal n'a toujours pas bouge (c'est le jeu qui applique)" 40 "$(metal $P1)"
check "approbation : approbateur et date enregistres" "1/1" "$(sql "SELECT decided_by=$IDF FROM hq_adjustments WHERE id=$ADJ1")/$(sql "SELECT decided_at IS NOT NULL FROM hq_adjustments WHERE id=$ADJ1")"
check "audit : approbation journalisee avec le demandeur" 1 "$(audit_n economy.adjust.approve "actor='zz_test_f' AND result='ok' AND details LIKE '%requested_by%'")"

wait_quiet
OUT=$(cron_run)
check "cron : la demande approuvee est appliquee" "applied/70" "$(adj_status $ADJ1)/$(metal $P1)"
check "cron : resume mentionne 1 ajustement applique" oui "$(yn grep -q 'ajust=1/0' <<<"$OUT")"
check "registre : une ecriture 'adjustment' de +30, acteur personnel, approbateur identifie" "30/adjustment/staff/1" "$(sql "SELECT delta FROM ledger_entries WHERE user_id=$P1 AND reason='adjustment'")/$(sql "SELECT reason FROM ledger_entries WHERE user_id=$P1 AND reason='adjustment'")/$(sql "SELECT actor FROM ledger_entries WHERE user_id=$P1 AND reason='adjustment'")/$(sql "SELECT actor_id=$IDF FROM ledger_entries WHERE user_id=$P1 AND reason='adjustment'")"
check "registre : cle d'idempotence propre a la demande" "adj:req:$ADJ1" "$(sql "SELECT idem_key FROM ledger_entries WHERE user_id=$P1 AND reason='adjustment'")"
check "demande : numero d'ecriture du registre renseigne" 2 "$(sql "SELECT ledger_seq FROM hq_adjustments WHERE id=$ADJ1")"
check "registre du joueur intact (chaine signee)" CLEAN "$($LCLI verify $P1)"
OUT=$(cron_run)
check "cron rejoue : aucun second credit (idempotence)" "applied/70" "$(adj_status $ADJ1)/$(metal $P1)"
check "une seule ecriture d'ajustement" 1 "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$P1 AND reason='adjustment'")"

# --- Rejeu force d'une meme demande : le jeu ne doit jamais inscrire deux fois
sql "UPDATE hq_adjustments SET status='approved', applied_at=NULL WHERE id=$ADJ1"
wait_quiet
OUT=$(cron_run)
check "reapplication forcee de la meme demande : le registre rejoue sans crediter deux fois" "70/1" "$(metal $P1)/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$P1 AND reason='adjustment'")"
sql "UPDATE hq_adjustments SET status='applied' WHERE id=$ADJ1"

# --- Debit, solde insuffisant et capacite (le jeu applique les regles du registre)
tlogin zz_test_a "$PWA"; CAK=$CK
mkadj() { # joueur delta motif -> id (demande par A, approuvee par F)
  page "/economie/joueur/$1/ajustement" "$CAK"
  mapfile -t SU < <(stepup zz_test_a "$PWA")
  req POST "/economie/joueur/$1/ajustement" "$CAK" "_csrf=$CS" "delta=$2" "reason=zz-test-$3" "${SU[0]}" "${SU[1]}"
  local id; id=$(sql "SELECT id FROM hq_adjustments WHERE user_id=$1 AND status='pending' ORDER BY id DESC LIMIT 1")
  tlogin zz_test_f "$PWF"; CF=$CK
  page "/economie/ajustement/$id/decision" "$CF"
  mapfile -t SU < <(stepup zz_test_f "$PWF")
  req POST "/economie/ajustement/$id/decision" "$CF" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
  echo "$id"
}
ADJ2=$(mkadj $P2 -50 debit-trop-grand)
wait_quiet; OUT=$(cron_run)
check "debit superieur au solde : refuse par le jeu (solde insuffisant), metal inchange" "failed/insufficient_funds/40" "$(adj_status $ADJ2)/$(sql "SELECT result_code FROM hq_adjustments WHERE id=$ADJ2")/$(metal $P2)"
check "debit refuse : aucune ecriture d'ajustement dans le registre" 0 "$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$P2 AND reason='adjustment'")"
ADJ3=$(mkadj $P2 +100 depassement-capacite)
wait_quiet; OUT=$(cron_run)
check "credit de +100 (40 -> 140), sous la capacite : applique" "applied/140" "$(adj_status $ADJ3)/$(metal $P2)"
ADJ4=$(mkadj $P2 +100 depassement-capacite-2)
wait_quiet; OUT=$(cron_run)
check "credit depassant la capacite de 200 (140+100) : refuse par le jeu" "failed/over_capacity/140" "$(adj_status $ADJ4)/$(sql "SELECT result_code FROM hq_adjustments WHERE id=$ADJ4")/$(metal $P2)"
ADJ5=$(mkadj $P2 -20 debit-valide)
wait_quiet; OUT=$(cron_run)
check "debit valide applique" "applied/120" "$(adj_status $ADJ5)/$(metal $P2)"

# --- Refus, retrait, expiration
tlogin zz_test_a "$PWA"; CAK=$CK
page "/economie/joueur/$P3/ajustement" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/economie/joueur/$P3/ajustement" "$CAK" "_csrf=$CS" "delta=+10" "reason=zz-test-a-retirer" "${SU[0]}" "${SU[1]}"
ADJ6=$(sql "SELECT id FROM hq_adjustments WHERE user_id=$P3 AND status='pending' ORDER BY id DESC LIMIT 1")
page /economie "$CAK"
req POST "/economie/ajustement/$ADJ6/retirer" "$CAK" "_csrf=$CS"
check "le demandeur retire sa demande" "302/cancelled" "$CODE/$(adj_status $ADJ6)"
check "audit : retrait journalise" 1 "$(audit_n economy.adjust.cancel "actor='zz_test_a'")"
tlogin zz_test_f "$PWF"; CF=$CK
page /economie "$CF"
req POST "/economie/ajustement/$ADJ6/retirer" "$CF" "_csrf=$CS"
check "un autre compte ne peut pas retirer la demande d'autrui (deja retiree : refus propre)" "302/cancelled" "$CODE/$(adj_status $ADJ6)"

tlogin zz_test_a "$PWA"; CAK=$CK
page "/economie/joueur/$P3/ajustement" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/economie/joueur/$P3/ajustement" "$CAK" "_csrf=$CS" "delta=+10" "reason=zz-test-a-refuser" "${SU[0]}" "${SU[1]}"
ADJ7=$(sql "SELECT id FROM hq_adjustments WHERE user_id=$P3 AND status='pending' ORDER BY id DESC LIMIT 1")
tlogin zz_test_f "$PWF"; CF=$CK
page "/economie/ajustement/$ADJ7/decision" "$CF"
mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/economie/ajustement/$ADJ7/decision" "$CF" "_csrf=$CS" "decision=reject" "${SU[0]}" "${SU[1]}"
check "refus d'une demande par un autre compte" "302/rejected/40" "$CODE/$(adj_status $ADJ7)/$(metal $P3)"
wait_quiet; OUT=$(cron_run)
check "cron : une demande refusee n'est jamais appliquee" "rejected/40" "$(adj_status $ADJ7)/$(metal $P3)"

tlogin zz_test_a "$PWA"; CAK=$CK
page "/economie/joueur/$P3/ajustement" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/economie/joueur/$P3/ajustement" "$CAK" "_csrf=$CS" "delta=+10" "reason=zz-test-expiree" "${SU[0]}" "${SU[1]}"
ADJ8=$(sql "SELECT id FROM hq_adjustments WHERE user_id=$P3 AND status='pending' ORDER BY id DESC LIMIT 1")
sql "UPDATE hq_adjustments SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$ADJ8"
tlogin zz_test_f "$PWF"; CF=$CK
req GET "/economie/ajustement/$ADJ8/decision" "$CF"
check "demande expiree : plus de formulaire de decision" "302//economie" "$CODE/$(loc)"
wait_quiet; OUT=$(cron_run)
check "cron : une demande expiree passe a 'expire', sans effet sur le metal" "expired/40" "$(adj_status $ADJ8)/$(metal $P3)"

# --- Le jeu reverifie tout ce que le HQ lui transmet (le HQ n'est pas digne de confiance)
FAKE() { # delta decided_by requested_by -> id ; insere directement une demande approuvee (comme le ferait un HQ compromis)
  sql "INSERT INTO hq_adjustments (user_id, delta, reason, requested_by, status, expires_at, decided_by, decided_at)
       VALUES ($P3, $1, 'zz-test-forge', $3, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $2, UTC_TIMESTAMP())"
  sql "SELECT MAX(id) FROM hq_adjustments WHERE reason='zz-test-forge'"
}
F1=$(FAKE 10 $IDA $IDA)
wait_quiet; OUT=$(cron_run)
check "demande forgee : meme demandeur et approbateur : refusee par le jeu" "failed/same_person/40" "$(adj_status $F1)/$(sql "SELECT result_code FROM hq_adjustments WHERE id=$F1")/$(metal $P3)"
F2=$(FAKE 5000 $IDF $IDA)
wait_quiet; OUT=$(cron_run)
check "demande forgee : montant hors limites : refusee par le jeu" "failed/amount/40" "$(adj_status $F2)/$(sql "SELECT result_code FROM hq_adjustments WHERE id=$F2")/$(metal $P3)"
F3=$(FAKE 10 $IDF $IDA)
sql "UPDATE hq_adjustments SET decided_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE id=$F3"
wait_quiet; OUT=$(cron_run)
check "demande forgee : approbation vieille de plus de 24 h : refusee (perimee)" "failed/stale/40" "$(adj_status $F3)/$(sql "SELECT result_code FROM hq_adjustments WHERE id=$F3")/$(metal $P3)"
sql "UPDATE users SET status='suspended' WHERE id=$P3"
F4=$(FAKE 10 $IDF $IDA)
wait_quiet; OUT=$(cron_run)
check "demande forgee : joueur suspendu : refusee par le jeu" "failed/player_inactive/40" "$(adj_status $F4)/$(sql "SELECT result_code FROM hq_adjustments WHERE id=$F4")/$(metal $P3)"
sql "UPDATE users SET status='active' WHERE id=$P3"

# --- Plafond quotidien global (500 en valeur absolue)
USED=$(sql "SELECT COALESCE(SUM(ABS(delta)),0) FROM hq_adjustments WHERE status='applied' AND applied_at > UTC_TIMESTAMP() - INTERVAL 1 DAY")
sql "INSERT INTO hq_adjustments (user_id, delta, reason, requested_by, status, expires_at, decided_by, decided_at, applied_at)
     VALUES ($P3, 1, 'zz-test-plafond-conso', $IDA, 'applied', UTC_TIMESTAMP() + INTERVAL 1 DAY, $IDF, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
sql "UPDATE hq_adjustments SET delta = $((500 - USED - 5)) WHERE reason='zz-test-plafond-conso'"
F5=$(FAKE 10 $IDF $IDA)
wait_quiet; OUT=$(cron_run)
check "plafond quotidien (500) : une demande qui le depasserait est refusee" "failed/daily_cap/40" "$(adj_status $F5)/$(sql "SELECT result_code FROM hq_adjustments WHERE id=$F5")/$(metal $P3)"
sql "UPDATE hq_adjustments SET applied_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE reason='zz-test-plafond-conso'"
F6=$(FAKE 10 $IDF $IDA)
wait_quiet; OUT=$(cron_run)
check "plafond quotidien : fenetre glissante, la consommation de plus de 24 h ne compte plus" "applied/50" "$(adj_status $F6)/$(metal $P3)"
sql "DELETE FROM hq_adjustments WHERE reason='zz-test-plafond-conso'"

# --- Reapplication concurrente : deux cron en meme temps ne doivent crediter qu'une fois
F7=$(FAKE 10 $IDF $IDA)
wait_quiet
for i in 1 2 3 4; do ( cron_raw > "$T/c$i" ) & done; wait
check "4 cron simultanes : un seul credit, le verrou nomme laisse passer un seul executant" "applied/60/1" "$(adj_status $F7)/$(metal $P3)/$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$P3 AND idem_key='adj:req:$F7'")"
check "4 cron simultanes : au moins 3 ont constate le verrou occupe ou rien a faire" oui "$(yn test "$(cat $T/c* | grep -c -E 'VERROU OCCUPE|ajust=0/0')" -ge 3)"

# --- Rapprochement du registre
OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php); RC=$?
check "rapprochement sur la base de test : conforme ou anomalies connues, jamais d'erreur d'execution" oui "$(yn grep -q -E '^(OK|ANOMALIES)' <<<"$OUT")"
check "rapprochement : resultat enregistre" oui "$(yn test "$(sql "SELECT COUNT(*) FROM reconciliation_runs WHERE started_at > UTC_TIMESTAMP() - INTERVAL 2 MINUTE")" -ge 1)"
LASTRUN=$(sql "SELECT id FROM reconciliation_runs ORDER BY id DESC LIMIT 1")
check "rapprochement : les ajustements de test sont rapproches (aucune anomalie due aux demandes appliquees de ce test)" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_adjustments a LEFT JOIN ledger_entries e ON e.user_id=a.user_id AND e.idem_key=CONCAT('adj:req:',a.id) WHERE a.status='applied' AND a.reason LIKE 'zz-test%' AND a.reason NOT IN ('zz-test-plafond-conso') AND e.id IS NULL")" -eq 0)"

# Falsification d'un solde : le rapprochement doit la detecter
sql "UPDATE wallets SET metal = metal + 50 WHERE user_id=$P1"
OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php)
check "rapprochement : un solde gonfle en SQL est detecte, avec le joueur et la nature de l'ecart" oui "$(yn grep -q "u$P1:wallet_balance" <<<"$OUT")"
sql "UPDATE wallets SET metal = metal - 50 WHERE user_id=$P1"
# Ajustement fabrique dans le registre sans demande : detecte
sql "UPDATE ledger_entries SET reason='adjustment' WHERE user_id=$P1 AND seq=1"
OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php)
check "rapprochement : une ecriture 'adjustment' sans demande correspondante est detectee" oui "$(yn grep -q 'ajustements_sans_demande' <<<"$OUT")"
sql "UPDATE ledger_entries SET reason='initial_grant' WHERE user_id=$P1 AND seq=1"
# Demande appliquee sans ecriture : detectee
sql "INSERT INTO hq_adjustments (user_id, delta, reason, requested_by, status, expires_at, decided_by, decided_at, applied_at)
     VALUES ($P1, 7, 'zz-test-sans-ecriture', $IDA, 'applied', UTC_TIMESTAMP() + INTERVAL 1 DAY, $IDF, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php)
check "rapprochement : une demande 'appliquee' sans ecriture dans le registre est detectee" oui "$(yn grep -q 'ajustements_non_inscrits' <<<"$OUT")"
sql "DELETE FROM hq_adjustments WHERE reason='zz-test-sans-ecriture'"
check "registre de P1 de nouveau intact apres restauration" CLEAN "$($LCLI verify $P1)"

# --- Tableau de bord et alertes visibles du HQ
tlogin zz_test_f "$PWF"; CF=$CK
req GET / "$CF"
check "tableau de bord : carte du registre avec le dernier rapprochement" "200/oui" "$CODE/$(yn has 'id="c5"')"
req GET /economie "$CF"
check "economie : rapprochements listes, resultat en francais" oui "$(yn grep -q -E 'Conforme|Anomalies' $BODY)"
check "economie : historique des ajustements affiche les motifs de refus du jeu en francais" oui "$(yn grep -q -E 'Solde insuffisant|capacit' $BODY)"
unb() { sed -n 's/.*Anomalie : \([0-9]*\) ajustement.*/\1/p' $BODY | head -n1; }
N0=$(unb); N0=${N0:-0}
check "recoupement HQ : les demandes forgees puis appliquees par le jeu (F6, F7) n'ont pas d'approbation journalisee : signalees" oui "$(yn test "$N0" -ge 2)"
sql "INSERT INTO hq_adjustments (user_id, delta, reason, requested_by, status, expires_at, decided_by, decided_at, applied_at)
     VALUES ($P1, 3, 'zz-test-sans-audit', $IDA, 'applied', UTC_TIMESTAMP() + INTERVAL 1 DAY, $IDF, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
req GET /economie "$CF"
N1=$(unb); N1=${N1:-0}
check "recoupement HQ : une ligne appliquee ecrite en base sans passer par le HQ ajoute exactement 1 au compte" "$((N0 + 1))" "$N1"
req GET / "$CF"
check "tableau de bord : la meme alerte est visible des l'accueil" oui "$(yn grep -q 'sans approbation journalis' $BODY)"
sql "DELETE FROM hq_adjustments WHERE reason='zz-test-sans-audit'"
check "tableau de bord : le journal reste intact" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"

# --- Pas de CSRF, pas d'action ; permission refusee a un compte sans droit
page /economie "$CF"
req POST "/economie/ajustement/$ADJ1/retirer" "$CF"
check "sans jeton CSRF : refuse (419)" 419 "$CODE"
tlogin zz_test_m "$PWM"; CMK=$CK
page /economie "$CMK"
req POST "/economie/joueur/$P1/ajustement" "$CMK" "_csrf=$CS" "delta=+10" "reason=zz-test-sans-droit" "password=x" "code=000000"
check "auditeur : demande d'ajustement en envoi direct refusee (403)" "403/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_adjustments WHERE reason='zz-test-sans-droit'")"

# --- Integrite des journaux apres tout cela
check "journal du HQ : chaine intacte apres toutes les actions" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"

# --- VM2
IPSRC=192.0.2.10
req GET /economie ""
check "VM2 : economie protegee (redirection)" "302//connexion" "$CODE/$(loc)"
IPSRC=127.0.0.1
OUT=$(ssh -o BatchMode=yes root@192.0.2.10 "runuser -u vs-game -- php $V/app/cron.php" 2>&1 | tail -n 1)
check "VM2 : le cron s'execute avec le nouveau code" oui "$(yn grep -q -E '^(OK|VERROU) ' <<<"$OUT")"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
