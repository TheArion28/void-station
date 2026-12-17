#!/bin/bash
# Lot 0.1b-8A - DEC-055 : compte de secours du HQ et alertes envoyees par le cron du jeu.
# A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-14.sh)
#
# ATTENTION : la ligne de scelle est UNIQUE. Ce test joue le cycle complet sur le VRAI compte de secours
# (creation si absent, ouvertures de 5 a 10 min, fermetures, rotations), puis le laisse SCELLE avec une enveloppe
# que personne ne connait (elle n'est jamais affichee). Apres le test, lancez vous-meme "rotate" pour obtenir
# l'enveloppe reelle. Le test refuse de demarrer si une fenetre est ouverte.
# Les alertes deposees (environ 15) RESTENT dans hq_alerts (ni modifiables ni supprimables) et partent par e-mail
# si ALERT_EMAIL est renseigne. Les comptes zz_test_* sont supprimes a la fin ; le journal d'audit garde leurs traces.
set -u
V=/var/www/voidstation.shendow.fr
HOSTHQ=hq-voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
BGC="runuser -u vs-hq -- php $V/hq/cli_hq_breakglass.php"
CRON="runuser -u vs-game -- php $V/app/cron.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0
PWF='Fondateur-Phrase-Test-Alpha-71'; PWA='Admin-Phrase-Test-Beta-92'; PWN='SansTotp-Phrase-Test-Zeta-48'

# --- Arret net si le code deploye ne se charge pas ou si la base n'est pas prete
php $V/database/tests/check-load.php | grep -qx OK || { echo "check-load.php : une classe ne se charge pas - STOP"; exit 1; }
for f in hq/Security/Breakglass.php hq/cli_hq_breakglass.php app/Services/AlertMailer.php database/tests/hq-test-helper.php; do
  php -l "$V/$f" >/dev/null 2>&1 || { echo "$f ne compile pas - STOP"; exit 1; }
done
grep -q '^HQ_ENC_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env && grep -q '^HQ_AUDIT_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env || { echo "HQ_ENC_KEY ou HQ_AUDIT_KEY absente - STOP"; exit 1; }
sql() { $M -N -e "$1"; }
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='013_hq_breakglass'")" = 1 ] || { echo "migration 013_hq_breakglass non appliquee - STOP"; exit 1; }
[ "$(sql "SELECT COUNT(*) FROM hq_breakglass WHERE state='open'")" = 0 ] || { echo "une fenetre de secours est OUVERTE : le test ne la touche pas - STOP"; exit 1; }
[ -n "$($HELP bgshift 1 2>/dev/null | grep -x 'ERR RuntimeException: aucune_fenetre_ouverte')" ] || { echo "hq-test-helper.php sans la commande bgshift - STOP"; exit 1; }

purge() {
  sql "DELETE FROM hq_change_requests WHERE target_id IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_resets WHERE target_id IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_invitations WHERE username LIKE 'zz\_test\_%' OR invited_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%'; DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
FINAL=""
cleanup() {
  # Jamais laisser une fenetre ouverte, et toujours re-sceller avec une enveloppe que personne ne voit
  [ "$(sql "SELECT COUNT(*) FROM hq_breakglass WHERE state='open'")" = 1 ] && $BGC close >/dev/null 2>&1
  [ "$(sql "SELECT COUNT(*) FROM hq_breakglass")" = 1 ] && $BGC rotate >/dev/null 2>&1
  FINAL=$($BGC status 2>&1 | sed -n 's/^etat *: //p; s/^anomalies *: //p' | tr '\n' ' ')
  purge
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- compte de secours en fin de test : $FINAL(attendu : sealed aucune) -> lancez maintenant \"rotate\" pour obtenir VOTRE enveloppe"
  echo "--- nettoyage fait ; restes : comptes zz_test $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'") (attendu : 0)"
  echo "--- chaine d'audit apres nettoyage : $(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
}
trap cleanup EXIT

CODE=""; HDR=$T/h; BODY=$T/b
UA='Mozilla/5.0 (TestHQ14)'
req() { # methode chemin cookie [champs...]
  local method=$1 path=$2 cookie=$3; shift 3
  local a=(-s -m 25 -D "$HDR" -o "$BODY" -w '%{http_code}' --resolve $HOSTHQ:80:127.0.0.1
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
audit_n() { sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='$1' AND $2"; }
alerts_n() { sql "SELECT COUNT(*) FROM hq_alerts WHERE id > $A0 AND kind='$1' AND level='$2'"; }
loc() { grep -i '^location:' "$HDR" | head -n1 | tr -d '\r' | sed -E 's/^[^:]+: *//; s#^https?://[^/]+##'; }
CK=""
login_raw() { # pseudo mot_de_passe code -> CODE, CK
  reset_limits
  req GET /connexion ""; local c0 cs; c0=$(cookie_of); cs=$(csrf_of)
  req POST /connexion "$c0" "_csrf=$cs" "identifier=$1" "password=$2" "code=$3"
  CK=$(cookie_of)
}
tlogin() { sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"; login_raw "$1" "$2" "$($HELP code "$1" 0)"; }
page() { req GET "$1" "$2"; CS=$(csrf_of); }
stepup() { # pseudo mot_de_passe -> password=... / code=...
  sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"
  reset_limits
  printf 'password=%s\ncode=%s\n' "$2" "$($HELP code "$1" 0)"
}
mkstaff() { $HELP create "$1" "$2" "$3" 1 | sed -n 's/^ID=//p'; }
bgstate() { sql "SELECT CONCAT(b.state, '/', s.status) FROM hq_breakglass b JOIN hq_staff s ON s.id=b.staff_id WHERE b.id=1"; }
codes_left() { sql "SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE staff_id=$IDS AND used_at IS NULL"; }
st() { $BGC status > $T/st 2>&1; STC=$?; sed -n "s/^$1 *: //p" $T/st; }
# Enveloppe : $1 = fichier de sortie de create/rotate -> PW, CODES[] ; chaque secret est garde pour le controle final
envelope() {
  PW=$(sed -n 's/^Mot de passe : //p' "$1"); mapfile -t CODES < <(sed -n 's/^  [0-9][0-9]\. //p' "$1")
  printf '%s\n' "$PW" "${CODES[@]}" >> $T/secrets
}

echo "=== Lot 0.1b-8A : compte de secours du HQ ($(hostname))"
S0=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")
A0=$(sql "SELECT COALESCE(MAX(id), 0) FROM hq_alerts")
J0=$(sql "SELECT COALESCE(MAX(id), 0) FROM jobs")
T0=$(sql "SELECT UTC_TIMESTAMP()")
IDF=$(mkstaff zz_test_f founder "$PWF")
IDA=$(mkstaff zz_test_a admin "$PWA")
IDN=$(mkstaff zz_test_n admin "$PWN")
check "comptes de test crees (fondateur, administrateur, administrateur sans TOTP)" oui "$(yn test -n "$IDF" -a -n "$IDA" -a -n "$IDN")"
RIDE=$(sql "SELECT id FROM hq_roles WHERE slug='emergency'"); RIDM=$(sql "SELECT id FROM hq_roles WHERE slug='moderator'"); RIDA=$(sql "SELECT id FROM hq_roles WHERE slug='admin'")

# ===================================================== 1. Creation (ou rotation) et scelle
if [ "$(sql "SELECT COUNT(*) FROM hq_breakglass")" = 0 ]; then
  check "status avant creation : absent" "absent (lancer \"create\")" "$(st etat)"
  $BGC create > $T/env 2>&1; RC=$?; MODE=create
else
  $BGC rotate > $T/env 2>&1; RC=$?; MODE=rotate
fi
envelope $T/env
check "$MODE : sortie OK, mot de passe de 6 groupes, 10 codes distincts" "0/oui/10/10" \
  "$RC/$(yn grep -qE '^([A-Z2-7]{4}-){5}[A-Z2-7]{4}$' <<<"$PW")/${#CODES[@]}/$(printf '%s\n' "${CODES[@]}" | sort -u | grep -cE '^([A-Z2-7]{4}-){3}[A-Z2-7]{4}$')"
IDS=$(sql "SELECT staff_id FROM hq_breakglass WHERE id=1")
check "compte secours : grade emergency, desactive, aucun TOTP confirme" "emergency/disabled/0" \
  "$(sql "SELECT r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.id=$IDS")/$(sql "SELECT status FROM hq_staff WHERE id=$IDS")/$(sql "SELECT COUNT(*) FROM hq_mfa_totp WHERE staff_id=$IDS AND confirmed_at IS NOT NULL")"
$BGC create > $T/o 2>&1; RC=$?
check "create une seconde fois : refuse (bg_exists)" "1/oui" "$RC/$(yn grep -q 'REFUSE bg_exists' $T/o)"
st etat >/dev/null
check "status : scelle, compte desactive, 10 codes, aucune anomalie, code 0" "sealed/disabled/10/aucune/0" "$(sed -n 's/^etat *: //p' $T/st)/$(sed -n 's/^compte *: //p' $T/st)/$(sed -n 's/^codes restants : //p' $T/st)/$(sed -n 's/^anomalies *: //p' $T/st)/$STC"
GEN0=$(sql "SELECT generation FROM hq_breakglass WHERE id=1")

# ===================================================== 2. Un compte ordinaire sans TOTP reste refuse (no_mfa)
sql "UPDATE hq_mfa_totp SET confirmed_at = NULL WHERE staff_id = $IDN"
sql "INSERT INTO hq_mfa_backup_codes (staff_id, code_hash) VALUES ($IDN, SHA2(CONCAT('hq-backup-v1|', $IDN, '|ZZTESTSANSTOTPAA'), 256))"
login_raw zz_test_n "$PWN" "ZZTE-STSA-NSTO-TPAA"
check "compte ordinaire sans TOTP + code de secours valide : refuse (401), raison no_mfa, code intact" "401/1/1" \
  "$CODE/$(audit_n staff.login "staff_id=$IDN AND result='denied' AND details LIKE '%no_mfa%'")/$(sql "SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE staff_id=$IDN AND used_at IS NULL")"
login_raw zz_test_n "$PWN" "123456"
check "compte ordinaire sans TOTP + code a 6 chiffres : refuse (401, no_mfa)" "401/2" "$CODE/$(audit_n staff.login "staff_id=$IDN AND result='denied' AND details LIKE '%no_mfa%'")"

# ===================================================== 3. Scelle : aucune connexion possible
login_raw secours "$PW" "${CODES[0]}"
check "scelle : connexion avec un code valide refusee (401, bg_closed), code intact" "401/1/10" \
  "$CODE/$(audit_n staff.login "staff_id=$IDS AND result='denied' AND details LIKE '%bg_closed%'")/$(codes_left)"

# ===================================================== 4. Ouverture : bornes et motif
for a in "4|Motif suffisamment long" "121|Motif suffisamment long" "abc|Motif suffisamment long" "0|Motif suffisamment long"; do
  $BGC open "${a%%|*}" ${a#*|} > $T/o 2>&1; RC=$?
  check "open ${a%%|*} min : refuse (bg_minutes)" "1/oui" "$RC/$(yn grep -q 'REFUSE bg_minutes' $T/o)"
done
$BGC open 30 pas assez > $T/o 2>&1; RC=$?
check "open avec un motif de moins de 10 caracteres : refuse (bg_reason)" "1/oui" "$RC/$(yn grep -q 'REFUSE bg_reason' $T/o)"
check "apres les refus : toujours scelle et desactive" "sealed/disabled" "$(bgstate)"
$BGC open 5 zz_test 14 : verification du compte de secours > $T/o 2>&1; RC=$?
check "open 5 min : accepte" "0/oui" "$RC/$(yn grep -q "^OK ouvert jusqu'a" $T/o)"
check "ouvert : etat open, compte actif" "open/active" "$(bgstate)"
check "duree exacte 300 s, heure de la base (ecart <= 5 s)" "300/1" \
  "$(sql "SELECT TIMESTAMPDIFF(SECOND, opened_at, expires_at) FROM hq_breakglass WHERE id=1")/$(sql "SELECT ABS(TIMESTAMPDIFF(SECOND, opened_at, UTC_TIMESTAMP())) <= 5 FROM hq_breakglass WHERE id=1")"
$BGC open 10 Deuxieme ouverture du test 14 > $T/o 2>&1; RC=$?
check "seconde ouverture pendant la fenetre : refusee (bg_already_open)" "1/oui" "$RC/$(yn grep -q 'REFUSE bg_already_open' $T/o)"
check "status : open, aucune anomalie" "oui/aucune" "$(yn grep -q '^etat *: open (encore' <<<"$($BGC status)")/$(st anomalies)"
check "alerte critique d'ouverture, avec le motif" "1/1" "$(alerts_n bg_open critical)/$(sql "SELECT COUNT(*) FROM hq_alerts WHERE id > $A0 AND kind='bg_open' AND message LIKE '%zz_test 14%'")"
check "audit : ouverture par la console avec motif et duree" 1 "$(audit_n breakglass.open "result='ok' AND actor='console' AND details LIKE '%\"minutes\":5%'")"

# ===================================================== 5. Connexion du compte de secours
login_raw secours "$PW" "$($HELP code zz_test_a 0)"
check "secours : code TOTP a 6 chiffres refuse (401)" 401 "$CODE"
login_raw secours "$PW" "AAAA-AAAA-AAAA-AAAA"
check "secours : code de secours inconnu refuse (401)" 401 "$CODE"
login_raw secours "mauvais-mot-de-passe-du-test" "${CODES[0]}"
check "secours : mauvais mot de passe refuse (401), code intact" "401/10" "$CODE/$(codes_left)"
login_raw secours "$PW" "${CODES[0]}"; CSK=$CK
check "secours : mot de passe + code de secours : connexion (302 vers /)" "302//" "$CODE/$(loc)"
check "un seul code consomme, scelle toujours conforme (re-scelle a la consommation)" "9/aucune" "$(codes_left)/$(st anomalies)"
check "alerte de connexion (attention) et audit (code de secours)" "1/1" "$(alerts_n bg_login warning)/$(audit_n staff.login "staff_id=$IDS AND result='ok' AND details LIKE '%\"backup_code\":true%'")"
login_raw secours "$PW" "${CODES[0]}"
check "secours : meme code reutilise : refuse (401)" "401/9" "$CODE/$(codes_left)"
req GET / "$CSK"
check "secours : tableau de bord avec bandeau et carte OUVERT" "200/oui/oui" "$CODE/$(yn has 'COMPTE DE SECOURS OUVERT')/$(yn has '<dd>OUVERT</dd>')"
req GET /personnel "$CSK"; P1=$CODE
req GET /economie "$CSK"; P2=$CODE
req GET /pannes "$CSK"; P3=$CODE
req GET /journal "$CSK"; P4=$CODE
check "secours : lecture du personnel, de l'economie, des pannes, du journal (200)" "200/200/200/200" "$P1/$P2/$P3/$P4"
req GET /personnel/inviter "$CSK"; P1=$CODE
req GET "/personnel/$IDA/desactiver" "$CSK"; P2=$CODE
req GET "/economie/joueur/1/ajustement" "$CSK"; P3=$CODE
req GET "/pannes/joueur/1" "$CSK"; P4=$CODE
check "secours : aucune demande (invitation, desactivation, ajustement, panne : 403)" "403/403/403/403" "$P1/$P2/$P3/$P4"
check "page du tableau de bord : aucun script ni style en ligne" 0 "$(req GET / "$CSK"; grep -c -E '<script|<style|[[:space:]]style=' $BODY)"

# ===================================================== 6. Le compte ne se gere que par SSH (bg_protected)
tlogin zz_test_f "$PWF"; CFK=$CK
req GET / "$CFK"
check "fondateur : bandeau visible" "200/oui" "$CODE/$(yn has 'COMPTE DE SECOURS OUVERT')"
req GET /personnel "$CFK"
check "liste : aucun lien d'action sur le compte de secours, mention SSH" "0/oui" "$(grep -c "/personnel/$IDS/" $BODY)/$(yn has 'géré uniquement par la commande SSH')"
for p in desactiver grade reinitialiser; do
  req GET "/personnel/$IDS/$p" "$CFK"; R=$CODE/$(loc)
  req GET /personnel "$CFK"
  check "formulaire $p sur le compte de secours : redirige avec le message bg_protected" "302//personnel/oui" "$R/$(yn has 'ne se gère que par la commande SSH')"
done
page /personnel "$CFK"; mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDS/desactiver" "$CFK" "_csrf=$CS" "${SU[0]}" "${SU[1]}"
check "desactivation envoyee directement : refusee, compte toujours actif, audit bg_protected" "302/active/1" \
  "$CODE/$(sql "SELECT status FROM hq_staff WHERE id=$IDS")/$(audit_n staff.disable "result='denied' AND target_id='$IDS' AND details LIKE '%bg_protected%'")"
page /personnel "$CFK"; mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDS/grade" "$CFK" "_csrf=$CS" "role_id=$RIDA" "reason=Test 14 depuis le secours" "${SU[0]}" "${SU[1]}"
check "changement de grade DEPUIS le secours : refuse (422), aucune demande" "422/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_change_requests WHERE target_id=$IDS")"
page /personnel "$CFK"; mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDA/grade" "$CFK" "_csrf=$CS" "role_id=$RIDE" "reason=Test 14 vers le secours" "${SU[0]}" "${SU[1]}"
check "changement de grade VERS le secours : refuse (422), aucune demande" "422/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_change_requests WHERE target_id=$IDA")"
page /personnel "$CFK"; mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDS/reinitialiser" "$CFK" "_csrf=$CS" "reason=Test 14 reinitialisation" "${SU[0]}" "${SU[1]}"
check "reinitialisation du secours (fenetre ouverte) : refusee (422), aucune demande" "422/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_resets WHERE target_id=$IDS")"
req GET /personnel/inviter "$CFK"
check "invitation : le grade Secours n'est pas propose" "200/0" "$CODE/$(grep -c '>Secours<' $BODY)"
req GET "/personnel/$IDA/grade" "$CFK"
check "changement de grade : le grade Secours n'est pas propose" "200/0" "$CODE/$(grep -c '>Secours<' $BODY)"
page /personnel/inviter "$CFK"; mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST /personnel/inviter "$CFK" "_csrf=$CS" "username=zz_test_inv" "email=zz_test_inv@example.com" "role_id=$RIDE" "${SU[0]}" "${SU[1]}"
check "invitation avec le grade Secours envoyee directement : refusee (422), aucune invitation" "422/0/1" \
  "$CODE/$(sql "SELECT COUNT(*) FROM hq_invitations WHERE username='zz_test_inv'")/$(audit_n staff.invite.create "result='denied' AND details LIKE '%bg_protected%'")"

# ===================================================== 7. Classe C : le secours approuve une demande du fondateur seul
page "/personnel/$IDA/grade" "$CFK"; mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDA/grade" "$CFK" "_csrf=$CS" "role_id=$RIDM" "reason=Test 14 approbation par le secours" "${SU[0]}" "${SU[1]}"
RID=$(sql "SELECT id FROM hq_change_requests WHERE target_id=$IDA AND status='pending' ORDER BY id DESC LIMIT 1")
check "fondateur : demande de changement de grade deposee" "302/oui" "$CODE/$(yn test -n "$RID")"
page /personnel "$CSK"; reset_limits
req POST "/personnel/demande/$RID/decision" "$CSK" "_csrf=$CS" "decision=approve" "password=$PW" "code=${CODES[1]}"
check "secours : approbation (ressaisie avec un 2e code) : appliquee" "302/approved/$IDS/moderator" \
  "$CODE/$(sql "SELECT status FROM hq_change_requests WHERE id=$RID")/$(sql "SELECT decided_by FROM hq_change_requests WHERE id=$RID")/$(sql "SELECT r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.id=$IDA")"
check "la ressaisie consomme un code (documente) ; scelle toujours conforme" "8/aucune" "$(codes_left)/$(st anomalies)"

# ===================================================== 8. Expiration : heure de la base, fermeture a la requete suivante
check "decalage de la fenetre (outil de test)" OK "$($HELP bgshift 6)"
S8=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")
req GET / "$CSK"
check "secours apres expiration : session fermee (302 vers /connexion)" "302//connexion" "$CODE/$(loc)"
check "fermeture par expiration : consomme, compte desactive, cause expired" "used/disabled/expired" "$(bgstate)/$(sql "SELECT close_cause FROM hq_breakglass WHERE id=1")"
check "alerte de fermeture et audit (systeme, cause expired)" "1/1" "$(alerts_n bg_close warning)/$(audit_n breakglass.close "actor='system' AND details LIKE '%\"cause\":\"expired\"%'")"
req GET / "$CFK"
check "fondateur : plus de bandeau, carte Consomme (delai ecoule)" "200/non/oui/oui" "$CODE/$(yn has 'COMPTE DE SECOURS OUVERT')/$(yn has 'Consommé : rotation nécessaire')/$(yn has 'délai écoulé')"
login_raw secours "$PW" "${CODES[2]}"
check "apres fermeture : connexion refusee (401), code intact" "401/8" "$CODE/$(codes_left)"
req GET "/personnel/$IDS/reinitialiser" "$CFK"; R=$CODE/$(loc); req GET /personnel "$CFK"
check "compte scelle (desactive) : bg_protected et non 'compte inactif'" "302//personnel/oui/non" "$R/$(yn has 'ne se gère que par la commande SSH')/$(yn has 'Compte introuvable ou inactif')"
page /personnel "$CFK"; mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDS/reinitialiser" "$CFK" "_csrf=$CS" "reason=Test 14 compte scelle" "${SU[0]}" "${SU[1]}"
check "reinitialisation du compte scelle envoyee directement : bg_protected (piege 5)" "422/1" \
  "$CODE/$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S8 AND action='staff.reset.request' AND result='denied' AND target_id='$IDS' AND details LIKE '%bg_protected%'")"
page "/personnel/$IDS/grade" "$CFK"; page /personnel "$CFK"; mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDS/grade" "$CFK" "_csrf=$CS" "role_id=$RIDA" "reason=Test 14 compte scelle" "${SU[0]}" "${SU[1]}"
check "changement de grade du compte scelle : bg_protected (piege 5)" "422/1" \
  "$CODE/$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S8 AND action='staff.role.request' AND result='denied' AND target_id='$IDS' AND details LIKE '%bg_protected%'")"

# ===================================================== 9. Le scelle consomme impose une rotation
$BGC open 5 Ouverture sans rotation du test 14 > $T/o 2>&1; RC=$?
check "open apres usage sans rotation : refuse (bg_rotation_required)" "1/oui/used" "$RC/$(yn grep -q 'REFUSE bg_rotation_required' $T/o)/$(sql "SELECT state FROM hq_breakglass WHERE id=1")"
OLDC=${CODES[2]}; OLDPW=$PW
$BGC rotate > $T/env 2>&1; RC=$?; envelope $T/env
check "rotate : nouvelle enveloppe, generation suivante, scelle, 10 codes, aucune anomalie" "0/$((GEN0+1))/sealed/disabled/10/aucune" \
  "$RC/$(sql "SELECT generation FROM hq_breakglass WHERE id=1")/$(bgstate)/$(codes_left)/$(st anomalies)"
# Le fondateur consulte le tableau de bord EN PREMIER apres l'expiration (piege 4 : fermer avant de repondre)
$BGC open 5 zz_test 14 : expiration vue par le fondateur > /dev/null 2>&1
req GET / "$CFK"; B1=$(yn has 'COMPTE DE SECOURS OUVERT')
$HELP bgshift 6 >/dev/null
req GET / "$CFK"
check "fondateur premier apres expiration : bandeau avant, puis ni bandeau ni etat ouvert" "oui/non/non/oui" "$B1/$(yn has 'COMPTE DE SECOURS OUVERT')/$(yn has '<dd>OUVERT</dd>')/$(yn has 'Consommé : rotation nécessaire')"
check "fermee par la requete du fondateur (cause expired)" "used/expired" "$(sql "SELECT CONCAT(state, '/', close_cause) FROM hq_breakglass WHERE id=1")"

# ===================================================== 10. Fermeture manuelle, anciens secrets
$BGC rotate > $T/env 2>&1; envelope $T/env
$BGC open 10 zz_test 14 : fermeture manuelle > /dev/null 2>&1
login_raw secours "$OLDPW" "$OLDC"
check "ancien mot de passe et ancien code apres rotation : refuses (401)" 401 "$CODE"
login_raw secours "$PW" "${CODES[3]}"; CSK=$CK
check "nouvelle enveloppe : connexion (302)" 302 "$CODE"
$BGC close > $T/o 2>&1; RC=$?
check "close : ferme (manual), compte desactive" "0/used/disabled/manual" "$RC/$(bgstate)/$(sql "SELECT close_cause FROM hq_breakglass WHERE id=1")"
req GET / "$CSK"
check "session du secours fermee immediatement (302 vers /connexion)" "302//connexion" "$CODE/$(loc)"
$BGC close > $T/o 2>&1; RC=$?
check "close sans fenetre ouverte : refuse (bg_not_open)" "1/oui" "$RC/$(yn grep -q 'REFUSE bg_not_open' $T/o)"
$BGC rotate > $T/env 2>&1; envelope $T/env

# ===================================================== 11. Modifications de la base hors procedure (scelle)
sql "UPDATE hq_breakglass SET sealed_at = sealed_at - INTERVAL 1 DAY WHERE id=1"
st anomalies >/dev/null
check "date du scelle modifiee en base : anomalie seal_mac, status code 1" "seal_mac/1" "$(sed -n 's/^anomalies *: //p' $T/st)/$STC"
NA=$(alerts_n bg_seal_invalid critical)
$BGC open 5 zz_test 14 : scelle altere > $T/o 2>&1; RC=$?
check "open sur scelle altere : refuse (bg_tampered), reste scelle, alerte critique, audit du refus" "1/oui/sealed/disabled/$((NA+1))/1" \
  "$RC/$(yn grep -q 'REFUSE bg_tampered' $T/o)/$(bgstate)/$(alerts_n bg_seal_invalid critical)/$(audit_n breakglass.open "result='denied' AND details LIKE '%seal_mac%'")"
req GET / "$CFK"
check "fondateur : carte Scelle altere" oui "$(yn has 'Scellé altéré')"
$BGC rotate > $T/env 2>&1; envelope $T/env
check "rotation : signale l'anomalie et retablit un scelle conforme" "oui/aucune" "$(yn grep -q 'ATTENTION : anomalies constatees avant rotation : seal_mac' $T/env)/$(st anomalies)"
ZC=$(tr -dc 'A-Z2-7' </dev/urandom | head -c 16)   # aleatoire : le compte de secours persiste d'un passage a l'autre
sql "INSERT INTO hq_mfa_backup_codes (staff_id, code_hash) VALUES ($IDS, SHA2(CONCAT('hq-backup-v1|', $IDS, '|$ZC'), 256))"
check "code de secours ajoute en base : seal_mac" seal_mac "$(st anomalies)"
$BGC rotate > $T/env 2>&1; envelope $T/env
sql "UPDATE hq_mfa_backup_codes SET used_at = NULL WHERE staff_id=$IDS AND used_at IS NOT NULL LIMIT 1"
check "ancien code re-active en base : seal_mac" seal_mac "$(st anomalies)"
$BGC rotate > $T/env 2>&1; envelope $T/env
sql "UPDATE hq_staff SET status='active' WHERE id=$IDS"
check "compte active en base hors fenetre : staff_active_unexpected" staff_active_unexpected "$(st anomalies)"
login_raw secours "$PW" "${CODES[4]}"
check "compte active en base mais scelle : connexion refusee (401), code intact" "401/10" "$CODE/$(codes_left)"
sql "INSERT INTO hq_mfa_totp (staff_id, secret_enc, last_step, confirmed_at) VALUES ($IDS, 'zz-test-faux', 0, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE secret_enc='zz-test-faux', confirmed_at=UTC_TIMESTAMP()"
check "TOTP ajoute en base : totp_present signale" oui "$(yn grep -q 'totp_present' <<<"$(st anomalies)")"
$BGC rotate > $T/env 2>&1; envelope $T/env
check "rotation : compte desactive, TOTP invalide, scelle conforme" "sealed/disabled/0/aucune" \
  "$(bgstate)/$(sql "SELECT COUNT(*) FROM hq_mfa_totp WHERE staff_id=$IDS AND confirmed_at IS NOT NULL")/$(st anomalies)"

# ===================================================== 12. Aucun secret en clair (base complete et journaux)
mariadb-dump --defaults-extra-file=/root/.void-migrate.cnf --single-transaction --skip-extended-insert voidstation > $T/dump.sql 2>/dev/null
NS=$(sort -u $T/secrets | grep -c .); LEAK=0
while IFS= read -r s; do
  [ -z "$s" ] && continue
  for v in "$s" "${s//-/}"; do
    if grep -q -F -- "$v" $T/dump.sql || grep -r -q -F -- "$v" $V/storage/logs 2>/dev/null; then LEAK=$((LEAK+1)); fi
  done
done < <(sort -u $T/secrets)
check "aucun mot de passe ni code des $NS secrets d'enveloppe dans la base ni dans les journaux" "oui/0" "$(yn test "$NS" -ge 77)/$LEAK"
rm -f $T/dump.sql

# ===================================================== 13. Alertes : envoi par le cron du jeu
NEW=$(sql "SELECT COUNT(*) FROM hq_alerts WHERE id > $A0")
check "alertes deposees : creation/rotation (info), ouverture et scelle altere (critique), connexion et fermeture (attention)" "oui/oui/oui/oui" \
  "$(yn test "$(alerts_n bg_rotate info)" -ge 1)/$(yn test "$(alerts_n bg_open critical)" -ge 2)/$(yn test "$(alerts_n bg_login warning)" -ge 2)/$(yn test "$(alerts_n bg_close warning)" -ge 3)"
for i in 1 2 3 4 5 6; do
  [ "$(sql "SELECT COUNT(*) FROM hq_alerts WHERE id > $A0 AND mail_state='pending'")" = 0 ] && break
  $CRON >/dev/null 2>&1; sleep 3
done
NR=$(runuser -u vs-game -- php -r 'define("BASE_PATH","'$V'");define("APP_PROFILE","game");require BASE_PATH."/app/bootstrap.php";App\Core\Config::load(BASE_PATH."/config/game/.env");echo count(App\Services\AlertMailer::recipients(cfg("ALERT_EMAIL","")));')
if [ "$NR" -gt 0 ]; then
  check "cron : toutes les alertes du test mises en file pour $NR destinataire(s)" "0/$NEW" \
    "$(sql "SELECT COUNT(*) FROM hq_alerts WHERE id > $A0 AND mail_state='pending'")/$(sql "SELECT COUNT(*) FROM hq_alerts WHERE id > $A0 AND mail_state='queued' AND mailed_at IS NOT NULL")"
  # Toutes les alertes mises en file pendant le test (y compris d'anciennes alertes en attente) : un e-mail par alerte et par
  # destinataire, jamais deux fois la meme. Un e-mail de joueur envoye pendant le test fausserait ce compte (rare).
  NQ=$(sql "SELECT COUNT(*) FROM hq_alerts WHERE mail_state='queued' AND mailed_at >= '$T0'")
  check "cron : $((NQ*NR)) e-mails crees ($NQ alerte(s) x $NR destinataire(s)), aucun en double" "$((NQ*NR))" "$(sql "SELECT COUNT(*) FROM jobs WHERE id > $J0 AND type='mail' AND (payload IS NULL OR payload LIKE '%hq_alert%')")"
else
  check "cron sans ALERT_EMAIL : alertes marquees sans destinataire, visibles dans le HQ" "0/$NEW" \
    "$(sql "SELECT COUNT(*) FROM hq_alerts WHERE id > $A0 AND mail_state='pending'")/$(sql "SELECT COUNT(*) FROM hq_alerts WHERE id > $A0 AND mail_state='skipped'")"
fi
req GET / "$CFK"
check "tableau de bord : tableau des alertes" "oui/oui/oui" "$(yn has 'Alertes du HQ')/$(yn has 'Compte de secours re-scellé')/$(yn has 'Critique')"
