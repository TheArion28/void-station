#!/bin/bash
# Etape 0.1b-7 - DEC-056 : reinitialisation d'un membre du HQ (classe C : demande, puis approbation par un autre compte).
# A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-13.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin). Aucun e-mail n'est envoye.
# Les entrees du journal d'audit produites par ce test RESTENT (journal en ajout seul) : elles portent des noms zz_test_*.
set -u
V=/var/www/voidstation.shendow.fr
HOSTHQ=hq-voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0
PWF='Fondateur-Phrase-Test-Alpha-71'; PWA='Admin-Phrase-Test-Beta-92'; PWC='Admin2-Phrase-Test-Kappa-18'
PWB='Moderateur-Phrase-Test-Gamma-33'; PWM='Auditeur-Phrase-Test-Delta-55'; PWN='Retour-Apres-Reinit-Omega-64'

grep -q '^HQ_ENC_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env && grep -q '^HQ_AUDIT_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env || { echo "HQ_ENC_KEY ou HQ_AUDIT_KEY absente - STOP"; exit 1; }
[ "$($M -N -e "SELECT COUNT(*) FROM schema_migrations WHERE version='012_hq_resets'")" = 1 ] || { echo "migration 012_hq_resets non appliquee - STOP"; exit 1; }

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM hq_resets WHERE target_id IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_change_requests WHERE target_id IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_invitations WHERE username LIKE 'zz\_test\_%' OR invited_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%'; DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- nettoyage fait ; restes : comptes zz_test $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'"), reinitialisations $(sql "SELECT COUNT(*) FROM hq_resets x LEFT JOIN hq_staff s ON s.id=x.target_id WHERE s.id IS NULL OR s.username LIKE 'zz\_test\_%'") (attendu : 0, 0)"
  echo "--- chaine d'audit apres nettoyage : $(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
}
trap cleanup EXIT

CODE=""; HDR=$T/h; BODY=$T/b
UA='Mozilla/5.0 (TestHQ13)'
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
loc() { grep -i '^location:' "$HDR" | head -n1 | tr -d '\r' | sed -E 's/^[^:]+: *//; s#^https?://[^/]+##'; }
CK=""
tlogin() { # pseudo mot_de_passe -> CK
  sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"
  reset_limits
  req GET /connexion ""; local c0 cs; c0=$(cookie_of); cs=$(csrf_of)
  req POST /connexion "$c0" "_csrf=$cs" "identifier=$1" "password=$2" "code=$($HELP code "$1" 0)"
  CK=$(cookie_of)
}
page() { req GET "$1" "$2"; CS=$(csrf_of); }
stepup() { # pseudo mot_de_passe -> 2 lignes : password=... / code=...
  sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"
  printf 'password=%s\ncode=%s\n' "$2" "$($HELP code "$1" 0)"
}
mkstaff() { $HELP create "$1" "$2" "$3" 1 | sed -n 's/^ID=//p'; }
role_of() { sql "SELECT r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.id=$1"; }
last_reset() { sql "SELECT id FROM hq_resets WHERE target_id=$1 ORDER BY id DESC LIMIT 1"; }
shown_code() { sed -n 's/.*<code>\([A-Z2-7]\{4\}\(-[A-Z2-7]\{4\}\)\{7\}\)<\/code>.*/\1/p' $BODY | head -n1; }
# Demande de reinitialisation par un compte connecte (cookie, pseudo, mot de passe, cible, motif) -> CODE
ask() {
  page "/personnel/$4/reinitialiser" "$1"
  # Formulaire refuse (302) : on prend le jeton CSRF sur /personnel pour tester l'envoi direct, et non le CSRF (419)
  [ -z "$CS" ] && page /personnel "$1"
  mapfile -t SU < <(stepup "$2" "$3")
  req POST "/personnel/$4/reinitialiser" "$1" "_csrf=$CS" "reason=$5" "${SU[0]}" "${SU[1]}"
}
# Decision (cookie, pseudo, mot de passe, demande, approve|reject) -> CODE et BODY
decide() {
  page /personnel "$1"
  mapfile -t SU < <(stepup "$2" "$3")
  req POST "/personnel/reinitialisation/$4/decision" "$1" "_csrf=$CS" "decision=$5" "${SU[0]}" "${SU[1]}"
}

echo "=== Etape 0.1b-7 : DEC-056, reinitialisation d'un membre du HQ ($(hostname))"
S0=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")

IDF=$(mkstaff zz_test_f founder "$PWF")
IDA=$(mkstaff zz_test_a admin "$PWA")
IDC=$(mkstaff zz_test_c admin "$PWC")
IDB=$(mkstaff zz_test_b moderator "$PWB")
IDM=$(mkstaff zz_test_m auditor "$PWM")
check "comptes de test crees (fondateur, 2 administrateurs, moderateur, auditeur)" oui "$(yn test -n "$IDF" -a -n "$IDA" -a -n "$IDC" -a -n "$IDB" -a -n "$IDM")"
perm() { sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='$1' AND p.slug LIKE 'hq.staff.reset.%'"; }
check "migration 012 : 2 permissions ; fondateur 2, administrateur 2, auditeur 0, moderateur 0" "2/2/2/0/0" "$(sql "SELECT COUNT(*) FROM hq_permissions WHERE slug LIKE 'hq.staff.reset.%'")/$(perm founder)/$(perm admin)/$(perm auditor)/$(perm moderator)"
# Deux anciens codes de secours pour le moderateur : ils doivent etre invalides par la reinitialisation
sql "INSERT INTO hq_mfa_backup_codes (staff_id, code_hash) VALUES ($IDB, SHA2('zz-test-13-a',256)), ($IDB, SHA2('zz-test-13-b',256))"

# --- Acces
tlogin zz_test_m "$PWM"; CMK=$CK
req GET "/personnel/$IDB/reinitialiser" "$CMK"
check "auditeur : formulaire de reinitialisation refuse (403)" 403 "$CODE"
req GET /personnel "$CMK"
check "auditeur : aucun lien de reinitialisation dans la liste" 0 "$(grep -c '/reinitialiser' $BODY)"
tlogin zz_test_a "$PWA"; CAK=$CK
req GET "/personnel/$IDF/reinitialiser" "$CAK"
check "administrateur : reinitialiser le fondateur refuse (formulaire)" "302//personnel" "$CODE/$(loc)"
req GET "/personnel/$IDA/reinitialiser" "$CAK"
check "on ne peut pas se reinitialiser soi-meme" "302//personnel" "$CODE/$(loc)"
req GET "/personnel/$IDC/reinitialiser" "$CAK"
check "administrateur : reinitialiser un autre administrateur (grade egal) refuse" "302//personnel" "$CODE/$(loc)"
ask "$CAK" zz_test_a "$PWA" "$IDF" "Tentative sur le fondateur"
check "administrateur : envoi direct sur le fondateur refuse, aucune demande" "422/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_resets WHERE target_id=$IDF")"
req GET /personnel "$CAK"
check "administrateur : lien Reinitialiser present pour le moderateur" 1 "$(grep -c "/personnel/$IDB/reinitialiser" $BODY)"
check "page du personnel : aucun script ni style en ligne" 0 "$(grep -c -E '<script|<style|[[:space:]]style=' $BODY)"

# --- Demande
tlogin zz_test_b "$PWB"; CBK=$CK
req GET / "$CBK"; BEFORE=$CODE
tlogin zz_test_a "$PWA"; CAK=$CK
page "/personnel/$IDB/reinitialiser" "$CAK"
check "formulaire de reinitialisation du moderateur" "200/oui" "$CODE/$(yn has 'name="reason"')"
req POST "/personnel/$IDB/reinitialiser" "$CAK" "_csrf=$CS" "reason=Telephone perdu, test 13" "password=mauvais-mot-de-passe-xx" "code=000000"
check "ressaisie incorrecte : refusee, aucune demande" "403/0" "$CODE/$(sql "SELECT COUNT(*) FROM hq_resets WHERE target_id=$IDB")"
ask "$CAK" zz_test_a "$PWA" "$IDB" "ok"
check "motif trop court : refuse" 422 "$CODE"
ask "$CAK" zz_test_a "$PWA" "$IDB" "Telephone perdu, test 13"
check "demande deposee" "302/1" "$CODE/$(sql "SELECT COUNT(*) FROM hq_resets WHERE target_id=$IDB AND status='pending'")"
IDR=$(last_reset $IDB)
check "rien ne change a la demande : compte actif, mot de passe conserve, 2FA valide" "active/1/1" "$(sql "SELECT status FROM hq_staff WHERE id=$IDB")/$(sql "SELECT password_hash IS NOT NULL FROM hq_staff WHERE id=$IDB")/$(sql "SELECT confirmed_at IS NOT NULL FROM hq_mfa_totp WHERE staff_id=$IDB")"
req GET / "$CBK"
check "la session du moderateur reste ouverte pendant la demande" 200 "$CODE"
ask "$CAK" zz_test_a "$PWA" "$IDB" "Deuxieme demande identique"
check "une seule demande en attente par compte" 422 "$CODE"

# --- Le demandeur ne decide pas
req GET "/personnel/reinitialisation/$IDR/decision" "$CAK"
check "le demandeur n'a pas de formulaire de decision" "302//personnel" "$CODE/$(loc)"
page /personnel "$CAK"
check "le demandeur voit Retirer, pas Examiner" "1/0" "$(grep -c "reinitialisation/$IDR/retirer" $BODY)/$(grep -c "reinitialisation/$IDR/decision" $BODY)"
decide "$CAK" zz_test_a "$PWA" "$IDR" approve
check "auto-approbation par envoi direct : refusee" "302/pending" "$CODE/$(sql "SELECT status FROM hq_resets WHERE id=$IDR")"
check "audit : auto-approbation refusee et journalisee" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='staff.reset.approve' AND result='denied' AND details LIKE '%same_person%'")" -ge 1)"
req GET "/personnel/reinitialisation/$IDR/decision" "$CMK"
check "auditeur : pas de permission d'approuver (403)" 403 "$CODE"

# --- Approbation par le fondateur
tlogin zz_test_f "$PWF"; CF=$CK
page "/personnel/reinitialisation/$IDR/decision" "$CF"
check "fondateur : formulaire de decision avec le motif" "200/oui" "$CODE/$(yn has 'Telephone perdu')"
req POST "/personnel/reinitialisation/$IDR/decision" "$CF" "_csrf=$CS" "decision=approve" "password=mauvais-mot-de-passe-zz" "code=000000"
check "decision avec une mauvaise ressaisie : refusee" "403/pending" "$CODE/$(sql "SELECT status FROM hq_resets WHERE id=$IDR")"
decide "$CF" zz_test_f "$PWF" "$IDR" approve
RCODE=$(shown_code)
check "approbation : page du code (200), code de 8 groupes de 4" "200/39" "$CODE/${#RCODE}"
RAW=$(echo "$RCODE" | tr -d '-')
check "demande approuvee, code valable 24 h" "approved/1" "$(sql "SELECT status FROM hq_resets WHERE id=$IDR")/$(sql "SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), code_expires_at) BETWEEN 1438 AND 1440 FROM hq_resets WHERE id=$IDR")"
check "compte : en attente du 2FA, sans mot de passe, meme grade" "pending_mfa/1/moderator" "$(sql "SELECT status FROM hq_staff WHERE id=$IDB")/$(sql "SELECT password_hash IS NULL FROM hq_staff WHERE id=$IDB")/$(role_of $IDB)"
check "ancien 2FA invalide (ligne conservee), codes de secours tous utilises" "1/0/0" "$(sql "SELECT COUNT(*) FROM hq_mfa_totp WHERE staff_id=$IDB")/$(sql "SELECT COUNT(*) FROM hq_mfa_totp WHERE staff_id=$IDB AND confirmed_at IS NOT NULL")/$(sql "SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE staff_id=$IDB AND used_at IS NULL")"
req GET / "$CBK"
check "la session du compte reinitialise meurt immediatement" "200/302" "$BEFORE/$CODE"
check "le code en clair n'est jamais stocke, ni journalise" "0/0" "$(sql "SELECT COUNT(*) FROM hq_resets WHERE code_hash LIKE '%$RAW%'")/$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND details LIKE '%$RAW%'")"
check "audit : demande et approbation journalisees" "1/1" "$(audit_n staff.reset.request "actor='zz_test_a' AND result='ok'")/$(audit_n staff.reset.approve "actor='zz_test_f' AND result='ok' AND details LIKE '%requested_by%'")"
reset_limits
req GET /connexion ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /connexion "$C0" "_csrf=$CS" "identifier=zz_test_b" "password=$PWB" "code=000000"
check "l'ancien mot de passe ne permet plus de se connecter" 401 "$CODE"
check "audit : refus de connexion du compte reinitialise" oui "$(yn test "$(audit_n staff.login "result='denied' AND staff_id=$IDB")" -ge 1)"

# --- Page publique /reinitialisation
reset_limits
req GET /reinitialisation ""; C0=$(cookie_of); CS=$(csrf_of)
check "page de saisie du code : 200, sans compte" "200/oui" "$CODE/$(yn has 'name="code"')"
req POST /reinitialisation "$C0" "_csrf=$CS" "code=AAAA-BBBB-CCCC-DDDD-EEEE-FFFF-GGGG-HHHH"
check "code inconnu : refuse" 422 "$CODE"
req GET /reinitialisation/mot-de-passe "$C0"
check "mot de passe sans code valide : renvoye a la saisie du code" "302//reinitialisation" "$CODE/$(loc)"
req GET /invitation "" ; C1=$(cookie_of); CS1=$(csrf_of)
req POST /invitation "$C1" "_csrf=$CS1" "code=$RAW"
check "le code de reinitialisation n'est pas un code d'invitation" 422 "$CODE"
reset_limits
req GET /reinitialisation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /reinitialisation "$C0" "_csrf=$CS" "code=$(echo "$RAW" | tr 'A-Z' 'a-z')"
check "code valide (minuscules, sans tirets) : accepte" "302//reinitialisation/mot-de-passe" "$CODE/$(loc)"
CI=$(cookie_of); [ -z "$CI" ] && CI=$C0
page /reinitialisation/mot-de-passe "$CI"
check "page du nouveau mot de passe : identifiant affiche" "200/oui" "$CODE/$(yn has 'zz_test_b')"
req POST /reinitialisation/mot-de-passe "$CI" "_csrf=$CS" "password=court" "confirm=court"
check "mot de passe trop court : refuse" 422 "$CODE"
req POST /reinitialisation/mot-de-passe "$CI" "_csrf=$CS" "password=$PWN" "confirm=$PWN-different"
check "confirmation differente : refusee" 422 "$CODE"
check "refus : le code n'est pas consomme" 1 "$(sql "SELECT COUNT(*) FROM hq_resets WHERE id=$IDR AND used_at IS NULL")"
req POST /reinitialisation/mot-de-passe "$CI" "_csrf=$CS" "password=$PWN" "confirm=$PWN"
check "nouveau mot de passe : accepte, direction l'enrolement du 2FA" "302//mfa/enrolement" "$CODE/$(loc)"
CN=$(cookie_of)
check "code consomme, mot de passe Argon2id, toujours en attente du 2FA" "1/1/pending_mfa" "$(sql "SELECT COUNT(*) FROM hq_resets WHERE id=$IDR AND used_at IS NOT NULL")/$(sql "SELECT COUNT(*) FROM hq_staff WHERE id=$IDB AND password_hash LIKE '\$argon2id\$%'")/$(sql "SELECT status FROM hq_staff WHERE id=$IDB")"
req GET / "$CN"
check "avant le nouveau 2FA : aucun acces" "302//connexion" "$CODE/$(loc)"
reset_limits
req GET /reinitialisation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /reinitialisation "$C0" "_csrf=$CS" "code=$RAW"
check "code deja utilise : refuse" 422 "$CODE"

# --- Reenregistrement du 2FA (la ligne invalidee est remplacee sur place)
page /mfa/enrolement "$CN"
SECRET=$(sed -n 's/.*<code>\([A-Z2-7 ]*\)<\/code>.*/\1/p' $BODY | head -n1 | tr -d ' ')
check "page d'enrolement : nouveau secret de 32 caracteres" "200/32" "$CODE/${#SECRET}"
req POST /mfa/enrolement "$CN" "_csrf=$CS" "code=$($HELP codefor "$SECRET")"
check "nouveau 2FA enregistre : compte actif" "200/active" "$CODE/$(sql "SELECT status FROM hq_staff WHERE id=$IDB")"
check "2FA : une seule ligne, confirmee ; 10 nouveaux codes de secours, les 2 anciens restent utilises" "1/1/10/2" "$(sql "SELECT COUNT(*) FROM hq_mfa_totp WHERE staff_id=$IDB")/$(sql "SELECT COUNT(*) FROM hq_mfa_totp WHERE staff_id=$IDB AND confirmed_at IS NOT NULL AND secret_enc <> 'revoked'")/$(sql "SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE staff_id=$IDB AND used_at IS NULL")/$(sql "SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE staff_id=$IDB AND used_at IS NOT NULL")"
tlogin zz_test_b "$PWN"
req GET / "$CK"
check "connexion avec le nouveau mot de passe et le nouveau 2FA" 200 "$CODE"
check "audit : fin de reinitialisation et nouvel enrolement journalises" "1/1" "$(audit_n staff.reset.complete "actor='zz_test_b'")/$(audit_n staff.enrol.done "actor='zz_test_b'")"

# --- Refus, retrait, expiration
tlogin zz_test_a "$PWA"; CAK=$CK
ask "$CAK" zz_test_a "$PWA" "$IDB" "Demande a refuser, test 13"
IDR2=$(last_reset $IDB)
tlogin zz_test_c "$PWC"; CCK=$CK
decide "$CCK" zz_test_c "$PWC" "$IDR2" reject
check "refus par un autre administrateur : rien n'est touche" "302/rejected/active" "$CODE/$(sql "SELECT status FROM hq_resets WHERE id=$IDR2")/$(sql "SELECT status FROM hq_staff WHERE id=$IDB")"
tlogin zz_test_a "$PWA"; CAK=$CK
ask "$CAK" zz_test_a "$PWA" "$IDB" "Demande a retirer, test 13"
IDR3=$(last_reset $IDB)
page /personnel "$CAK"
req POST "/personnel/reinitialisation/$IDR3/retirer" "$CAK" "_csrf=$CS"
check "le demandeur retire sa demande" "302/cancelled" "$CODE/$(sql "SELECT status FROM hq_resets WHERE id=$IDR3")"
ask "$CAK" zz_test_a "$PWA" "$IDB" "Demande qui va expirer, test 13"
IDR4=$(last_reset $IDB)
sql "UPDATE hq_resets SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$IDR4"
tlogin zz_test_f "$PWF"; CF=$CK
req GET "/personnel/reinitialisation/$IDR4/decision" "$CF"
check "demande expiree : plus de formulaire" "302//personnel" "$CODE/$(loc)"
decide "$CF" zz_test_f "$PWF" "$IDR4" approve
check "demande expiree : approbation directe refusee, compte intact" "302/pending/active" "$CODE/$(sql "SELECT status FROM hq_resets WHERE id=$IDR4")/$(sql "SELECT status FROM hq_staff WHERE id=$IDB")"

# --- Demande perimee (grade change) et demandeur desactive
tlogin zz_test_a "$PWA"; CAK=$CK
ask "$CAK" zz_test_a "$PWA" "$IDB" "Demande qui deviendra perimee"
IDR5=$(last_reset $IDB)
ROLE_AUD=$(sql "SELECT id FROM hq_roles WHERE slug='auditor'"); ROLE_MOD=$(sql "SELECT id FROM hq_roles WHERE slug='moderator'")
sql "UPDATE hq_staff SET role_id=$ROLE_AUD WHERE id=$IDB"
tlogin zz_test_f "$PWF"; CF=$CK
decide "$CF" zz_test_f "$PWF" "$IDR5" approve
check "grade change depuis la demande : approbation refusee (perimee)" "302/pending/active" "$CODE/$(sql "SELECT status FROM hq_resets WHERE id=$IDR5")/$(sql "SELECT status FROM hq_staff WHERE id=$IDB")"
sql "UPDATE hq_staff SET role_id=$ROLE_MOD WHERE id=$IDB; UPDATE hq_resets SET status='cancelled' WHERE id=$IDR5"
tlogin zz_test_a "$PWA"; CAK=$CK
ask "$CAK" zz_test_a "$PWA" "$IDB" "Demandeur bientot desactive"
IDR6=$(last_reset $IDB)
sql "UPDATE hq_staff SET status='disabled' WHERE id=$IDA"
tlogin zz_test_f "$PWF"; CF=$CK
decide "$CF" zz_test_f "$PWF" "$IDR6" approve
check "demandeur desactive : approbation refusee" "302/pending" "$CODE/$(sql "SELECT status FROM hq_resets WHERE id=$IDR6")"
check "audit : refus pour demande perimee et demandeur inactif" "oui/oui" "$(yn test "$(audit_n staff.reset.approve "result='denied' AND details LIKE '%stale%'")" -ge 1)/$(yn test "$(audit_n staff.reset.approve "result='denied' AND details LIKE '%requester_inactive%'")" -ge 1)"
sql "UPDATE hq_staff SET status='active' WHERE id=$IDA; UPDATE hq_resets SET status='cancelled' WHERE id=$IDR6"

# --- Code expire, et compte desactive apres l'approbation
tlogin zz_test_a "$PWA"; CAK=$CK
ask "$CAK" zz_test_a "$PWA" "$IDM" "Auditeur, code qui va expirer"
IDR7=$(last_reset $IDM)
tlogin zz_test_c "$PWC"; CCK=$CK
decide "$CCK" zz_test_c "$PWC" "$IDR7" approve
RAW7=$(shown_code | tr -d '-')
check "approbation par le second administrateur : code affiche" 32 "${#RAW7}"
sql "UPDATE hq_resets SET code_expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$IDR7"
reset_limits
req GET /reinitialisation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /reinitialisation "$C0" "_csrf=$CS" "code=$RAW7"
check "code expire : refuse" 422 "$CODE"
sql "UPDATE hq_resets SET code_expires_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE id=$IDR7; UPDATE hq_staff SET status='disabled' WHERE id=$IDM"
reset_limits
req GET /reinitialisation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /reinitialisation "$C0" "_csrf=$CS" "code=$RAW7"
check "compte desactive apres l'approbation : code refuse" 422 "$CODE"

# --- Force brute sur la page publique
reset_limits
for i in 1 2 3 4 5 6 7 8; do
  req GET /reinitialisation ""; C0=$(cookie_of); CS=$(csrf_of)
  req POST /reinitialisation "$C0" "_csrf=$CS" "code=AAAA-BBBB-CCCC-DDDD-EEEE-FFFF-GGGG-HHH$((i % 8 + 2))"
done
req GET /reinitialisation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /reinitialisation "$C0" "_csrf=$CS" "code=AAAA-BBBB-CCCC-DDDD-EEEE-FFFF-GGGG-HHHH"
check "apres 8 codes faux : plafond par IP (429)" 429 "$CODE"
check "audit : codes faux journalises" oui "$(yn test "$(audit_n staff.reset.code "result='denied'")" -ge 8)"
