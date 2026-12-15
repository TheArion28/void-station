#!/bin/bash
# Etape 10B - gestion du personnel du HQ (invitations, desactivation, changement de grade a double validation).
# A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-10b.sh)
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
PWF='Fondateur-Phrase-Test-Alpha-71'; PWA='Admin-Phrase-Test-Beta-92'; PWB='Moderateur-Phrase-Test-Gamma-33'
PWN='Nouveau-Membre-Phrase-Test-44'; PWM='Auditeur-Phrase-Test-Delta-55'

grep -q '^HQ_ENC_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env && grep -q '^HQ_AUDIT_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env || { echo "HQ_ENC_KEY ou HQ_AUDIT_KEY absente - STOP"; exit 1; }
[ "$(mariadb --defaults-extra-file=/root/.void-migrate.cnf -N -e "SELECT COUNT(*) FROM schema_migrations WHERE version='008_hq_staff'")" = 1 ] || { echo "migration 008 non appliquee - STOP"; exit 1; }

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM hq_change_requests WHERE target_id IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_invitations WHERE username LIKE 'zz\_test\_%' OR invited_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%'; DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1');"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "--- nettoyage fait ; comptes zz_test restants : $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'") (attendu : 0) ; invitations : $(sql "SELECT COUNT(*) FROM hq_invitations WHERE username LIKE 'zz\_test\_%'") (attendu : 0)"
  echo "--- chaine d'audit apres nettoyage : $(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
}
trap cleanup EXIT

CODE=""; HDR=$T/h; BODY=$T/b
UA='Mozilla/5.0 (TestHQ10B)'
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
audit_n() { sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='$1' AND $2"; }
loc() { grep -i '^location:' "$HDR" | head -n1 | tr -d '\r' | sed -E 's/^[^:]+: *//; s#^https?://[^/]+##'; }

# Connexion d'un compte de test (TOTP valide). Le dernier pas est remis a zero (operation de test).
CK=""
tlogin() { # pseudo mot_de_passe  -> CK
  sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"
  sql "DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'"
  req GET /connexion ""; local c0 cs; c0=$(cookie_of); cs=$(csrf_of)
  req POST /connexion "$c0" "_csrf=$cs" "identifier=$1" "password=$2" "code=$($HELP code "$1" 0)"
  CK=$(cookie_of)
}
# Page avec formulaire : GET puis recupere le jeton CSRF.  usage : page chemin cookie -> CS
page() { req GET "$1" "$2"; CS=$(csrf_of); }
# Ressaisie valide (mot de passe + code frais) : pas de rejeu, le dernier pas est remis a zero avant chaque action.
stepup() { # pseudo mot_de_passe -> arguments de formulaire sur stdout (2 lignes)
  sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"
  printf 'password=%s\ncode=%s\n' "$2" "$($HELP code "$1" 0)"
}
mkstaff() { $HELP create "$1" "$2" "$3" 1 | sed -n 's/^ID=//p'; }

echo "=== Etape 10B : personnel du HQ ($(hostname))"
S0=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")

IDF=$(mkstaff zz_test_f founder "$PWF")
IDA=$(mkstaff zz_test_a admin "$PWA")
IDB=$(mkstaff zz_test_b moderator "$PWB")
IDM=$(mkstaff zz_test_m auditor "$PWM")
check "comptes de test crees (fondateur, administrateur, moderateur, auditeur)" oui "$(yn test -n "$IDF" -a -n "$IDA" -a -n "$IDB" -a -n "$IDM")"
check "permissions hq.staff.* : 5 (migration 008) + 2 (migration 012)" "7/7" "$(sql "SELECT COUNT(*) FROM hq_permissions WHERE slug LIKE 'hq.staff.%'")/$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='founder' AND p.slug LIKE 'hq.staff.%'")"
check "administrateur : 7 permissions de gestion, sans le journal" "7/0" "$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='admin' AND p.slug LIKE 'hq.staff.%'")/$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id JOIN hq_permissions p ON p.id=rp.permission_id WHERE r.slug='admin' AND p.slug LIKE 'hq.audit.%'")"

# --- Routes a parametre : on verifie d'abord que le routeur les comprend (sinon tout le reste est sans objet)
tlogin zz_test_f "$PWF"; CF=$CK
req GET "/personnel/$IDB/desactiver" "$CF"
check "routeur : une adresse a parametre {id} est reconnue (pas de 404)" oui "$(yn test "$CODE" != 404 -a "$CODE" != 405 -a "$CODE" != 500)"
req GET /personnel "$CF"
check "fondateur : page du personnel" "200/oui" "$CODE/$(yn has 'zz_test_b')"
check "page du personnel : aucun script ni style en ligne" 0 "$(grep -c -E '<script|<style|[[:space:]]style=' $BODY)"
check "page du personnel : libelle de statut en francais" oui "$(yn has 'Actif')"

# --- Acces selon le grade
tlogin zz_test_b "$PWB"; CBK=$CK
req GET /personnel "$CBK"
check "moderateur : liste du personnel refusee (403)" 403 "$CODE"
req GET /personnel/inviter "$CBK"
check "moderateur : formulaire d'invitation refuse (403)" 403 "$CODE"
tlogin zz_test_m "$PWM"; CMK=$CK
req GET /personnel "$CMK"
check "auditeur : liste du personnel accessible" 200 "$CODE"
check "auditeur : aucun bouton d'action (pas de lien d'invitation ni de desactivation)" 0 "$(grep -c -E 'personnel/inviter|/desactiver|/grade' $BODY)"
req GET /personnel/inviter "$CMK"
check "auditeur : invitation refusee (403)" 403 "$CODE"
req GET "/personnel/$IDB/desactiver" "$CMK"
check "auditeur : desactivation refusee (403)" 403 "$CODE"

# --- Invitation (classe B) par l'administrateur
tlogin zz_test_a "$PWA"; CAK=$CK
page /personnel/inviter "$CAK"
check "administrateur : formulaire d'invitation" 200 "$CODE"
check "formulaire : seuls les grades inferieurs sont proposes (pas Fondateur, pas Administrateur)" "0/0" "$(grep -c '>Fondateur<' $BODY)/$(grep -c '>Administrateur<' $BODY)"
ROLE_MOD=$(sql "SELECT id FROM hq_roles WHERE slug='moderator'")
ROLE_ADM=$(sql "SELECT id FROM hq_roles WHERE slug='admin'")
ROLE_FOU=$(sql "SELECT id FROM hq_roles WHERE slug='founder'")

mapfile -t SU < <(stepup zz_test_a "mauvais-mot-de-passe-xx")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_n" "email=zz_test_n@example.com" "role_id=$ROLE_MOD" "${SU[0]}" "${SU[1]}"
check "ressaisie : mauvais mot de passe refuse (403)" 403 "$CODE"
check "ressaisie refusee : aucune invitation creee" 0 "$(sql "SELECT COUNT(*) FROM hq_invitations WHERE username='zz_test_n'")"
check "ressaisie refusee : echec journalise" oui "$(yn test "$(audit_n staff.stepup "actor='zz_test_a' AND result='denied'")" -ge 1)"

page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
SU[1]="code=000000"
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_n" "email=zz_test_n@example.com" "role_id=$ROLE_MOD" "${SU[0]}" "${SU[1]}"
check "ressaisie : mauvais code refuse (403)" 403 "$CODE"

page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_n" "email=zz_test_n@example.com" "role_id=$ROLE_FOU" "${SU[0]}" "${SU[1]}"
check "anti-escalade : inviter un fondateur est refuse" 422 "$CODE"
page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_n" "email=zz_test_n@example.com" "role_id=$ROLE_ADM" "${SU[0]}" "${SU[1]}"
check "anti-escalade : inviter un administrateur (grade egal) est refuse" 422 "$CODE"
check "anti-escalade : aucune invitation creee" 0 "$(sql "SELECT COUNT(*) FROM hq_invitations WHERE username='zz_test_n'")"

page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_n" "email=zz_test_n@example.com" "role_id=$ROLE_MOD" "${SU[0]}" "${SU[1]}"
check "invitation d'un moderateur par l'administrateur : creee" 200 "$CODE"
INVCODE=$(sed -n 's/.*<code>\([A-Z2-7]\{4\}\(-[A-Z2-7]\{4\}\)\{7\}\)<\/code>.*/\1/p' $BODY | head -n1)
check "le code d'invitation est affiche (8 groupes de 4)" 39 "${#INVCODE}"
check "invitation : une ligne en base, valable 24 h" "1/1" "$(sql "SELECT COUNT(*) FROM hq_invitations WHERE username='zz_test_n' AND used_at IS NULL")/$(sql "SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), expires_at) BETWEEN 1438 AND 1440 FROM hq_invitations WHERE username='zz_test_n'")"
RAW=$(echo "$INVCODE" | tr -d '-')
check "le code en clair n'est jamais stocke (ni empreinte brute)" 0 "$(sql "SELECT COUNT(*) FROM hq_invitations WHERE code_hash='$RAW' OR code_hash LIKE '%$RAW%'")"
check "audit : invitation journalisee, sans le code" "1/0" "$(audit_n staff.invite.create "actor='zz_test_a' AND result='ok'")/$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND details LIKE '%$RAW%'")"
page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_n" "email=autre@example.com" "role_id=$ROLE_MOD" "${SU[0]}" "${SU[1]}"
check "doublon d'invitation en cours : refuse" 422 "$CODE"
page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_a" "email=nouveau@example.com" "role_id=$ROLE_MOD" "${SU[0]}" "${SU[1]}"
check "identifiant deja pris : refuse" 422 "$CODE"
page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=a" "email=pas-une-adresse" "role_id=$ROLE_MOD" "${SU[0]}" "${SU[1]}"
check "donnees invalides : refuse (422)" 422 "$CODE"

# --- Acceptation de l'invitation (page publique)
reset_limits
req GET /invitation ""; C0=$(cookie_of); CS=$(csrf_of)
check "page de saisie du code : 200, sans compte" "200/oui" "$CODE/$(yn has 'name="code"')"
req POST /invitation "$C0" "_csrf=$CS" "code=AAAA-BBBB-CCCC-DDDD-EEEE-FFFF-GGGG-HHHH"
check "code inconnu : refuse" 422 "$CODE"
norm_bad=$(sed -E 's/(name="_csrf" value=")[^"]*/\1X/' $BODY | md5sum | cut -d' ' -f1)
req POST /invitation "$C0" "_csrf=$CS" "code=pas-un-code"
check "code mal forme : meme reponse que code inconnu" "$norm_bad" "$(sed -E 's/(name="_csrf" value=")[^"]*/\1X/' $BODY | md5sum | cut -d' ' -f1)"
req GET /invitation/mot-de-passe "$C0"
check "mot de passe sans code valide : renvoye a la saisie du code" "302//invitation" "$CODE/$(loc)"

req GET /invitation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /invitation "$C0" "_csrf=$CS" "code=$(echo "$RAW" | tr 'A-Z' 'a-z')"
check "code valide (en minuscules, sans tirets) : accepte" "302/oui" "$CODE/$(yn grep -qi '^location: /invitation/mot-de-passe' $HDR)"
CI=$(cookie_of); [ -z "$CI" ] && CI=$C0
req GET /invitation/mot-de-passe "$CI"; CS=$(csrf_of)
check "page du mot de passe : identifiant et grade affiches" "200/oui" "$CODE/$(yn has 'zz_test_n')"
req POST /invitation/mot-de-passe "$CI" "_csrf=$CS" "password=court" "confirm=court"
check "mot de passe trop court : refuse" 422 "$CODE"
req POST /invitation/mot-de-passe "$CI" "_csrf=$CS" "password=$PWN" "confirm=$PWN-different"
check "confirmation differente : refuse" 422 "$CODE"
req POST /invitation/mot-de-passe "$CI" "_csrf=$CS" "password=zz_test_n-phrase-longue-1234" "confirm=zz_test_n-phrase-longue-1234"
check "mot de passe contenant l'identifiant : refuse" 422 "$CODE"
check "refus : l'invitation n'est pas consommee" 1 "$(sql "SELECT COUNT(*) FROM hq_invitations WHERE username='zz_test_n' AND used_at IS NULL")"
req POST /invitation/mot-de-passe "$CI" "_csrf=$CS" "password=$PWN" "confirm=$PWN"
check "mot de passe valide : compte cree, enrolement du 2FA" "302/oui" "$CODE/$(yn grep -qi '^location: /mfa/enrolement' $HDR)"
CN=$(cookie_of)
check "compte cree : en attente du second facteur, grade moderateur, cree par l'administrateur" "pending_mfa/moderator/zz_test_a" "$(sql "SELECT s.status, r.slug, c.username FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id JOIN hq_staff c ON c.id=s.created_by WHERE s.username='zz_test_n'" | tr '\t' '/')"
check "invitation consommee (usage unique)" 0 "$(sql "SELECT COUNT(*) FROM hq_invitations WHERE username='zz_test_n' AND used_at IS NULL")"
req GET / "$CN"
check "avant le 2FA : aucun acces au tableau de bord" "302//connexion" "$CODE/$(loc)"
req GET /personnel "$CN"
check "avant le 2FA : aucun acces au personnel" "302//connexion" "$CODE/$(loc)"
req GET /mfa/enrolement "$CN"
check "page d'enrolement du 2FA accessible" 200 "$CODE"
reset_limits
req GET /invitation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /invitation "$C0" "_csrf=$CS" "code=$RAW"
check "code deja utilise : refuse" 422 "$CODE"
check "audit : acceptation journalisee" 1 "$(audit_n staff.invite.accept "actor='zz_test_n'")"
check "le mot de passe du compte est hache Argon2id" 1 "$(sql "SELECT COUNT(*) FROM hq_staff WHERE username='zz_test_n' AND password_hash LIKE '\$argon2id\$%'")"

# --- Invitation : expiration, revocation, invitant desactive
sql "INSERT INTO hq_invitations (username, email, role_id, code_hash, invited_by, expires_at)
     VALUES ('zz_test_e', 'zz_test_e@example.com', $ROLE_MOD, SHA2('hq-invite-v1|EXPIREDEXPIREDEXPIREDEXPIREDXX22',256), $IDA, UTC_TIMESTAMP() - INTERVAL 1 MINUTE)"
reset_limits
req GET /invitation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /invitation "$C0" "_csrf=$CS" "code=EXPIREDEXPIREDEXPIREDEXPIREDXX22"
check "invitation expiree : refusee" 422 "$CODE"

page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_r" "email=zz_test_r@example.com" "role_id=$ROLE_MOD" "${SU[0]}" "${SU[1]}"
RAWR=$(sed -n 's/.*<code>\([A-Z2-7]\{4\}\(-[A-Z2-7]\{4\}\)\{7\}\)<\/code>.*/\1/p' $BODY | head -n1 | tr -d '-')
IDI=$(sql "SELECT id FROM hq_invitations WHERE username='zz_test_r'")
page /personnel "$CAK"
req POST "/personnel/invitation/$IDI/revoquer" "$CAK" "_csrf=$CS"
check "revocation de l'invitation par l'invitant" "302/1" "$CODE/$(sql "SELECT COUNT(*) FROM hq_invitations WHERE username='zz_test_r' AND revoked_at IS NOT NULL")"
reset_limits
req GET /invitation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /invitation "$C0" "_csrf=$CS" "code=$RAWR"
check "invitation revoquee : refusee" 422 "$CODE"
check "audit : revocation journalisee" 1 "$(audit_n staff.invite.revoke "actor='zz_test_a'")"

page /personnel/inviter "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST /personnel/inviter "$CAK" "_csrf=$CS" "username=zz_test_q" "email=zz_test_q@example.com" "role_id=$ROLE_MOD" "${SU[0]}" "${SU[1]}"
RAWQ=$(sed -n 's/.*<code>\([A-Z2-7]\{4\}\(-[A-Z2-7]\{4\}\)\{7\}\)<\/code>.*/\1/p' $BODY | head -n1 | tr -d '-')
sql "UPDATE hq_staff SET status='disabled' WHERE id=$IDA"
reset_limits
req GET /invitation ""; C0=$(cookie_of); CS=$(csrf_of)
req POST /invitation "$C0" "_csrf=$CS" "code=$RAWQ"
check "invitant desactive : son invitation n'est plus acceptable" 422 "$CODE"
sql "UPDATE hq_staff SET status='active' WHERE id=$IDA"

# --- Desactivation (classe B)
tlogin zz_test_f "$PWF"; CF=$CK
req GET "/personnel/$IDF/desactiver" "$CF"
check "on ne peut pas se desactiver soi-meme (formulaire)" "302//personnel" "$CODE/$(loc)"
tlogin zz_test_a "$PWA"; CAK=$CK
req GET "/personnel/$IDF/desactiver" "$CAK"
check "administrateur : desactiver le fondateur refuse (formulaire)" "302//personnel" "$CODE/$(loc)"
page /personnel "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDF/desactiver" "$CAK" "_csrf=$CS" "${SU[0]}" "${SU[1]}"
check "administrateur : desactiver le fondateur refuse (envoi direct)" "302/active" "$CODE/$(sql "SELECT status FROM hq_staff WHERE id=$IDF")"
page /personnel "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDA/desactiver" "$CAK" "_csrf=$CS" "${SU[0]}" "${SU[1]}"
check "administrateur : se desactiver lui-meme refuse" "302/active" "$CODE/$(sql "SELECT status FROM hq_staff WHERE id=$IDA")"
check "audit : refus de desactivation journalises" oui "$(yn test "$(audit_n staff.disable "result='denied'")" -ge 2)"

tlogin zz_test_b "$PWB"; CBK=$CK
req GET / "$CBK"; BEFORE=$CODE
tlogin zz_test_a "$PWA"; CAK=$CK
req GET "/personnel/$IDB/desactiver" "$CAK"
check "formulaire de desactivation d'un moderateur" "200/oui" "$CODE/$(yn has 'sessions se fermeront')"
CS=$(csrf_of)
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDB/desactiver" "$CAK" "_csrf=$CS" "password=mauvais-mot-de-passe-yy" "code=000000"
check "desactivation avec une mauvaise ressaisie : refusee" "403/active" "$CODE/$(sql "SELECT status FROM hq_staff WHERE id=$IDB")"
page "/personnel/$IDB/desactiver" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDB/desactiver" "$CAK" "_csrf=$CS" "${SU[0]}" "${SU[1]}"
check "desactivation avec une bonne ressaisie : acceptee" "302/disabled" "$CODE/$(sql "SELECT status FROM hq_staff WHERE id=$IDB")"
req GET / "$CBK"
check "la session du compte desactive meurt immediatement" "200/302" "$BEFORE/$CODE"
check "audit : desactivation journalisee" 1 "$(audit_n staff.disable "actor='zz_test_a' AND result='ok'")"
sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id=$IDB"
tlogin zz_test_b "$PWB"
req GET / "$CK"
check "le compte desactive ne peut plus se reconnecter" "302//connexion" "$CODE/$(loc)"
page /personnel "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDB/desactiver" "$CAK" "_csrf=$CS" "${SU[0]}" "${SU[1]}"
check "desactiver deux fois : refuse proprement" "302//personnel" "$CODE/$(loc)"

# --- Changement de grade (classe C) : deux comptes distincts
sql "UPDATE hq_staff SET status='active' WHERE id=$IDB"
ROLE_AUD=$(sql "SELECT id FROM hq_roles WHERE slug='auditor'")
tlogin zz_test_a "$PWA"; CAK=$CK
req GET "/personnel/$IDF/grade" "$CAK"
check "administrateur : changer le grade du fondateur refuse" "302//personnel" "$CODE/$(loc)"
req GET "/personnel/$IDA/grade" "$CAK"
check "on ne peut pas changer son propre grade" "302//personnel" "$CODE/$(loc)"
page "/personnel/$IDB/grade" "$CAK"
check "formulaire de changement de grade" "200/oui" "$CODE/$(yn has 'name="reason"')"
check "formulaire : le grade actuel n'est pas propose, les autres grades inferieurs le sont" "0/1" "$(grep -c "<option value=\"$ROLE_MOD\"" $BODY)/$(grep -c "<option value=\"$ROLE_AUD\"" $BODY)"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDB/grade" "$CAK" "_csrf=$CS" "role_id=$ROLE_ADM" "reason=Promotion de test" "${SU[0]}" "${SU[1]}"
check "anti-escalade : promouvoir au grade de l'administrateur refuse" 422 "$CODE"
page "/personnel/$IDB/grade" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDB/grade" "$CAK" "_csrf=$CS" "role_id=$ROLE_AUD" "reason=ok" "${SU[0]}" "${SU[1]}"
check "motif trop court : refuse" 422 "$CODE"
page "/personnel/$IDB/grade" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDB/grade" "$CAK" "_csrf=$CS" "role_id=$ROLE_AUD" "reason=Passage en lecture seule, test 10B" "${SU[0]}" "${SU[1]}"
check "demande de changement de grade deposee" "302/1" "$CODE/$(sql "SELECT COUNT(*) FROM hq_change_requests WHERE target_id=$IDB AND status='pending'")"
check "le grade ne change PAS a la demande" moderator "$(sql "SELECT r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.id=$IDB")"
IDQ=$(sql "SELECT id FROM hq_change_requests WHERE target_id=$IDB AND status='pending' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1")
page "/personnel/$IDB/grade" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDB/grade" "$CAK" "_csrf=$CS" "role_id=$ROLE_AUD" "reason=Deuxieme demande identique" "${SU[0]}" "${SU[1]}"
check "une seule demande en attente par compte" 422 "$CODE"

# Le demandeur ne peut pas approuver sa propre demande
req GET "/personnel/demande/$IDQ/decision" "$CAK"
check "le demandeur n'a pas de formulaire de decision sur sa demande" "302//personnel" "$CODE/$(loc)"
page /personnel "$CAK"
check "le demandeur voit un bouton pour retirer sa demande, pas pour l'examiner" "1/0" "$(grep -c "demande/$IDQ/retirer" $BODY)/$(grep -c "demande/$IDQ/decision" $BODY)"
tlogin zz_test_a "$PWA"; CAK=$CK
page /personnel "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/demande/$IDQ/decision" "$CAK" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
check "approbation par le demandeur lui-meme : refusee" "302/moderator" "$CODE/$(sql "SELECT r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.id=$IDB")"
check "audit : tentative d'auto-approbation journalisee" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='staff.role.approve' AND result='denied' AND details LIKE '%same_person%'")" -ge 1)"

# L'auditeur (sans permission d'approbation) ne peut pas decider
tlogin zz_test_m "$PWM"; CMK=$CK
req GET "/personnel/demande/$IDQ/decision" "$CMK"
check "auditeur : pas de permission d'approuver (403)" 403 "$CODE"

# Le fondateur approuve (autre compte)
tlogin zz_test_b "$PWB"; CBK=$CK
req GET / "$CBK"; BEFORE=$CODE
tlogin zz_test_f "$PWF"; CF=$CK
req GET "/personnel/demande/$IDQ/decision" "$CF"
check "fondateur : formulaire de decision" "200/oui" "$CODE/$(yn has 'Passage en lecture seule')"
CS=$(csrf_of)
req POST "/personnel/demande/$IDQ/decision" "$CF" "_csrf=$CS" "decision=approve" "password=mauvais-mot-de-passe-zz" "code=000000"
check "decision avec une mauvaise ressaisie : refusee" "403/moderator" "$CODE/$(sql "SELECT r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.id=$IDB")"
page "/personnel/demande/$IDQ/decision" "$CF"
mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/demande/$IDQ/decision" "$CF" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
check "approbation par un autre compte : acceptee" "302/auditor" "$CODE/$(sql "SELECT r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.id=$IDB")"
check "demande marquee approuvee" approved "$(sql "SELECT status FROM hq_change_requests WHERE id=$IDQ")"
req GET / "$CBK"
check "les sessions du compte dont le grade change sont fermees" "200/302" "$BEFORE/$CODE"
check "audit : demande et approbation journalisees, avec le nom du demandeur" "1/1" "$(audit_n staff.role.request "actor='zz_test_a' AND result='ok'")/$(audit_n staff.role.approve "actor='zz_test_f' AND result='ok' AND details LIKE '%requested_by%'")"

# Rejet, retrait, expiration, demande perimee
page "/personnel/$IDB/grade" "$CF"
mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDB/grade" "$CF" "_csrf=$CS" "role_id=$ROLE_MOD" "reason=Retour au grade moderateur" "${SU[0]}" "${SU[1]}"
IDQ2=$(sql "SELECT id FROM hq_change_requests WHERE target_id=$IDB AND status='pending' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1")
tlogin zz_test_a "$PWA"; CAK=$CK
page "/personnel/demande/$IDQ2/decision" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/demande/$IDQ2/decision" "$CAK" "_csrf=$CS" "decision=reject" "${SU[0]}" "${SU[1]}"
check "refus d'une demande par un autre compte" "302/rejected/auditor" "$CODE/$(sql "SELECT status FROM hq_change_requests WHERE id=$IDQ2")/$(sql "SELECT r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.id=$IDB")"
page "/personnel/demande/$IDQ2/decision" "$CAK"
check "demande deja traitee : plus de formulaire" "302//personnel" "$CODE/$(loc)"

tlogin zz_test_f "$PWF"; CF=$CK
page "/personnel/$IDB/grade" "$CF"
mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDB/grade" "$CF" "_csrf=$CS" "role_id=$ROLE_MOD" "reason=Demande a retirer" "${SU[0]}" "${SU[1]}"
IDQ3=$(sql "SELECT id FROM hq_change_requests WHERE target_id=$IDB AND status='pending' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1")
page /personnel "$CF"
req POST "/personnel/demande/$IDQ3/retirer" "$CF" "_csrf=$CS"
check "le demandeur retire sa demande" "302/cancelled" "$CODE/$(sql "SELECT status FROM hq_change_requests WHERE id=$IDQ3")"
page "/personnel/$IDB/grade" "$CF"
mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDB/grade" "$CF" "_csrf=$CS" "role_id=$ROLE_MOD" "reason=Demande qui va expirer" "${SU[0]}" "${SU[1]}"
IDQ4=$(sql "SELECT id FROM hq_change_requests WHERE target_id=$IDB AND status='pending' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1")
sql "UPDATE hq_change_requests SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id=$IDQ4"
tlogin zz_test_a "$PWA"; CAK=$CK
req GET "/personnel/demande/$IDQ4/decision" "$CAK"
check "demande expiree : plus de formulaire" "302//personnel" "$CODE/$(loc)"
page /personnel "$CAK"
check "demande expiree : non affichee dans la liste" 0 "$(grep -c "demande/$IDQ4/" $BODY)"

tlogin zz_test_f "$PWF"; CF=$CK
page "/personnel/$IDB/grade" "$CF"
mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDB/grade" "$CF" "_csrf=$CS" "role_id=$ROLE_MOD" "reason=Demande qui deviendra perimee" "${SU[0]}" "${SU[1]}"
IDQ5=$(sql "SELECT id FROM hq_change_requests WHERE target_id=$IDB AND status='pending' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1")
sql "UPDATE hq_staff SET role_id=$ROLE_AUD WHERE id=$IDB"
sql "UPDATE hq_change_requests SET from_role_id=$ROLE_MOD WHERE id=$IDQ5"
tlogin zz_test_a "$PWA"; CAK=$CK
page "/personnel/demande/$IDQ5/decision" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/demande/$IDQ5/decision" "$CAK" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
check "demande perimee (le grade a change entre-temps) : approbation refusee" "302/pending" "$CODE/$(sql "SELECT status FROM hq_change_requests WHERE id=$IDQ5")"
check "audit : approbation d'une demande perimee refusee et journalisee" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='staff.role.approve' AND result='denied' AND details LIKE '%stale%'")" -ge 1)"

# Demandeur desactive : la demande ne peut plus etre approuvee
sql "UPDATE hq_change_requests SET status='cancelled' WHERE id=$IDQ5"
sql "UPDATE hq_staff SET role_id=$ROLE_MOD WHERE id=$IDB"
tlogin zz_test_f "$PWF"; CF=$CK
page "/personnel/$IDB/grade" "$CF"
mapfile -t SU < <(stepup zz_test_f "$PWF")
req POST "/personnel/$IDB/grade" "$CF" "_csrf=$CS" "role_id=$ROLE_AUD" "reason=Demande du fondateur de test" "${SU[0]}" "${SU[1]}"
IDQ6=$(sql "SELECT id FROM hq_change_requests WHERE target_id=$IDB AND status='pending' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1")
sql "UPDATE hq_staff SET status='disabled' WHERE id=$IDF"
tlogin zz_test_a "$PWA"; CAK=$CK
page "/personnel/demande/$IDQ6/decision" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/demande/$IDQ6/decision" "$CAK" "_csrf=$CS" "decision=approve" "${SU[0]}" "${SU[1]}"
check "demandeur desactive : approbation refusee" "302/pending" "$CODE/$(sql "SELECT status FROM hq_change_requests WHERE id=$IDQ6")"
sql "UPDATE hq_staff SET status='active' WHERE id=$IDF"

# --- Force brute sur la ressaisie
tlogin zz_test_a "$PWA"; CAK=$CK
sql "DELETE FROM rate_limits WHERE bucket LIKE 'hq:stepup:%'"
for i in 1 2 3 4 5; do
  page "/personnel/$IDB/desactiver" "$CAK"
  req POST "/personnel/$IDB/desactiver" "$CAK" "_csrf=$CS" "password=mauvais-mot-de-passe-$i" "code=00000$i"
done
page "/personnel/$IDB/desactiver" "$CAK"
mapfile -t SU < <(stepup zz_test_a "$PWA")
req POST "/personnel/$IDB/desactiver" "$CAK" "_csrf=$CS" "${SU[0]}" "${SU[1]}"
check "apres 5 echecs de ressaisie : meme la bonne est refusee (verrou)" "403/active" "$CODE/$(sql "SELECT status FROM hq_staff WHERE id=$IDB")"
check "verrou de ressaisie journalise" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0 AND action='staff.stepup' AND details LIKE '%blocked%'")" -ge 1)"

# --- Pas de CSRF, pas d'action
page /personnel "$CAK"
req POST "/personnel/demande/$IDQ6/retirer" "$CAK"
check "sans jeton CSRF : refuse (419)" 419 "$CODE"

# --- Contenu hostile dans les pages du personnel (blind XSS)
sql "UPDATE hq_staff SET username='zz_test_<b>x</b>' WHERE id=$IDM" 2>/dev/null || true
tlogin zz_test_f "$PWF"; CF=$CK
req GET /personnel "$CF"
check "liste : balises dans un identifiant echappees" 0 "$(grep -c '<b>x</b>' $BODY)"
sql "UPDATE hq_staff SET username='zz_test_m' WHERE id=$IDM"

# --- Integrite du journal apres tout cela
check "journal : chaine intacte apres toutes les actions" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"

# --- VM2
IPSRC=192.0.2.10
req GET /invitation ""
check "VM2 : page d'invitation" "200/oui" "$CODE/$(yn has 'name="code"')"
req GET /personnel ""
check "VM2 : personnel protege (redirection)" "302//connexion" "$CODE/$(loc)"
IPSRC=127.0.0.1

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
