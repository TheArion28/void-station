#!/bin/bash
# Etape 10A - HQ minimal. A lancer en root sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-10.sh)
# Les comptes de test (zz_test_*) sont crees directement en base ; aucun e-mail n'est envoye.
# Les entrees du journal d'audit produites par le test RESTENT (journal en ajout seul) : elles portent des noms zz_test_*.
set -u
V=/var/www/voidstation.shendow.fr
HOSTHQ=hq-voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0
PWA='Pass-Phrase-De-Test-Alpha-7'; PWB='Autre-Phrase-De-Test-Beta-9'; PWC='Troisieme-Phrase-Test-Gamma-3'; PWD='Quatrieme-Phrase-Test-Delta-5'

grep -q '^HQ_ENC_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env && grep -q '^HQ_AUDIT_KEY=[a-f0-9]\{64\}$' $V/config/hq/.env || { echo "HQ_ENC_KEY ou HQ_AUDIT_KEY absente - STOP"; exit 1; }
php -m | grep -qi '^sodium$' || { echo "extension sodium absente - STOP"; exit 1; }

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%'; DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'; DELETE FROM security_events WHERE ip = INET6_ATON('127.0.0.1'); DELETE FROM hq_sessions WHERE last_activity < UNIX_TIMESTAMP() - 3600;"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "--- nettoyage fait ; comptes zz_test restants : $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'") (attendu : 0)"
  echo "--- chaine d'audit apres nettoyage : $(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
}
trap cleanup EXIT

CODE=""; HDR=$T/h; BODY=$T/b
UA='Mozilla/5.0 (TestHQ)'
req() { # methode chemin cookie [donnees_formulaire...]  (variable UA, IPSRC)
  local method=$1 path=$2 cookie=$3; shift 3
  local a=(-s -m 20 -D "$HDR" -o "$BODY" -w '%{http_code}' --resolve $HOSTHQ:80:${IPSRC:-127.0.0.1}
           -H 'X-Forwarded-Proto: https' -H "User-Agent: $UA" -H "Origin: https://$HOSTHQ" -H 'Sec-Fetch-Site: same-origin' -X "$method")
  [ -n "$cookie" ] && a+=(-H "Cookie: $cookie")
  local f; for f in "$@"; do a+=(--data-urlencode "$f"); done
  CODE=$(curl "${a[@]}" "http://$HOSTHQ$path")
}
cookie_of() { grep -i '^set-cookie: __Host-vshq_sess=' "$HDR" | head -n1 | sed -E 's/^[^:]+: ([^;]*).*/\1/' | tr -d '\r'; }
csrf_of() { sed -n 's/.*name="_csrf" value="\([^"]*\)".*/\1/p' "$BODY" | head -n1; }
hdr() { grep -i "^$1:" "$HDR" | head -n1 | tr -d '\r' | sed -E 's/^[^:]+: *//'; }
has() { grep -q -- "$1" "$BODY"; }
yn() { if "$@"; then echo oui; else echo non; fi; }
norm() { sed -E 's/(name="_csrf" value=")[^"]*/\1X/' "$BODY"; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
reset_limits() { sql "DELETE FROM rate_limits WHERE bucket LIKE 'hq:%'"; }
# Les limites par IP (pages, connexions) sont remises a zero a chaque formulaire : le test enchaine plus de requetes que la limite.
# Les limites PAR COMPTE (force brute) ne sont jamais touchees ici : elles sont testees telles quelles.
login_form() { sql "DELETE FROM rate_limits WHERE bucket LIKE 'hq:page:%' OR bucket LIKE 'hq:login:%'"; C0=""; req GET /connexion ""; C0=$(cookie_of); CS=$(csrf_of); }
post_login() { # identifiant mot_de_passe code
  login_form
  req POST /connexion "$C0" "_csrf=$CS" "identifier=$1" "password=$2" "code=$3"
  C1=$(cookie_of)
}
# 0.1b-7 : compte limite aux entrees creees par CE lancement (le journal garde celles des lancements precedents)
audit_n() { sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $SBASE AND action='$1' AND $2"; }
# Connexion avec un code TOTP valide. Le dernier pas utilise est remis a zero (operation de test) : deux connexions
# dans la meme fenetre de 30 s seraient sinon refusees comme un rejeu, ce qui est justement le comportement teste ailleurs.
tlogin() { sql "UPDATE hq_mfa_totp SET last_step = 0 WHERE staff_id = (SELECT id FROM hq_staff WHERE username='$1')"; reset_limits; post_login "$1" "$2" "$($HELP code "$1" 0)"; }

echo "=== Etape 10A : HQ ($(hostname))"
SBASE=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")

# --- Pages anonymes et en-tetes
req GET / ""
check "accueil sans connexion : redirige vers /connexion" "302/oui" "$CODE/$(yn grep -qi '^location: /connexion' $HDR)"
req GET /journal ""
check "journal sans connexion : redirige vers /connexion" 302 "$CODE"
req POST /deconnexion ""
check "deconnexion sans session : refusee (CSRF)" 419 "$CODE"
req GET /connexion ""
check "formulaire de connexion : 200" 200 "$CODE"
check "formulaire : cookie de session __Host- cree" oui "$(yn test -n "$(cookie_of)")"
check "formulaire : cookie Secure, HttpOnly, SameSite=Strict" 1 "$(grep -i '^set-cookie: __Host-vshq_sess=' $HDR | grep -ci 'secure.*httponly.*samesite=strict')"
check "formulaire : jeton CSRF present" oui "$(yn test -n "$(csrf_of)")"
check "CSP du HQ : default-src 'none'" oui "$(yn grep -q "default-src 'none'" <<<"$(hdr content-security-policy)")"
check "CSP du HQ : sans unsafe-inline ni unsafe-eval" 0 "$(hdr content-security-policy | grep -c -E 'unsafe-(inline|eval)')"
check "en-tete X-Robots-Tag noindex" oui "$(yn grep -qi noindex <<<"$(hdr x-robots-tag)")"
check "Cache-Control no-store" oui "$(yn grep -qi no-store <<<"$(hdr cache-control)")"
check "identifiant de correlation X-Request-Id (16 hex)" 1 "$(hdr x-request-id | grep -cE '^[a-f0-9]{16}$')"
check "page : aucun script ni style en ligne" 0 "$(grep -c -E '<script|<style|[[:space:]]style=' $BODY)"
check "page : feuille de style locale uniquement" 1 "$(grep -c 'href="/assets/hq.css?v=' $BODY)"
req GET /assets/hq.css ""
check "feuille de style servie" 200 "$CODE"

# --- Comptes de test
IDA=$($HELP create zz_test_a founder "$PWA" 0 | sed -n 's/^ID=//p')
IDB=$($HELP create zz_test_b moderator "$PWB" 0 | sed -n 's/^ID=//p')
IDC=$($HELP create zz_test_c founder "$PWC" 1 | sed -n 's/^ID=//p')
IDD=$($HELP create zz_test_d founder "$PWD" 1 | sed -n 's/^ID=//p')
sql "UPDATE hq_staff SET status='disabled' WHERE id=$IDD"
check "comptes de test crees" oui "$(yn test -n "$IDA" -a -n "$IDB" -a -n "$IDC" -a -n "$IDD")"

# --- Refus : aucune indication de ce qui a echoue
reset_limits
post_login zz_test_a "mauvais-mot-de-passe" ""
check "mauvais mot de passe : 401" 401 "$CODE"
norm > $T/n_bad
post_login zz_test_inconnu "$PWA" "123456"
check "compte inconnu : 401" 401 "$CODE"
norm > $T/n_unknown
post_login zz_test_d "$PWD" "123456"
check "compte desactive (bon mot de passe) : 401" 401 "$CODE"
norm > $T/n_disabled
post_login zz_test_c "$PWC" "000000"
check "bon mot de passe, mauvais code : 401" 401 "$CODE"
norm > $T/n_code
check "memes reponses pour mot de passe faux, compte inconnu, compte desactive et code faux" 1 "$(md5sum $T/n_bad $T/n_unknown $T/n_disabled $T/n_code | cut -d' ' -f1 | sort -u | wc -l)"
check "message generique sans detail" oui "$(yn grep -q 'Connexion impossible' $T/n_bad)"
check "audit : refus journalises (staff.login denied)" oui "$(yn test "$(audit_n staff.login "result='denied'")" -ge 4)"
check "audit : le mot de passe saisi n'apparait nulle part" 0 "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE details LIKE '%mauvais-mot-de-passe%' OR details LIKE '%$PWA%'")"
check "evenements de securite enregistres" oui "$(yn test "$(sql "SELECT COUNT(*) FROM security_events WHERE ip=INET6_ATON('127.0.0.1') AND type IN ('login_fail','2fa_fail')")" -ge 3)"

# --- Enrolement obligatoire du 2FA (compte A, premier acces)
reset_limits
post_login zz_test_a "$PWA" ""
check "premier acces : mot de passe seul mene a l'enrolement" "302/oui" "$CODE/$(yn grep -qi '^location: /mfa/enrolement' $HDR)"
check "premier acces : nouvel identifiant de session (anti-fixation)" oui "$(yn test -n "$C1" -a "$C1" != "$C0")"
CE=$C1
req GET / "$CE"
check "avant enrolement : aucun acces au tableau de bord" 302 "$CODE"
req GET /mfa/enrolement "$CE"
check "page d'enrolement : 200" 200 "$CODE"
SECRET=$(sed -n 's/.*<code>\([A-Z2-7 ]*\)<\/code>.*/\1/p' $BODY | head -n1 | tr -d ' ')
check "secret TOTP affiche : 32 caracteres base32" 32 "${#SECRET}"
CS=$(csrf_of)
req GET /mfa/enrolement "$CE"
check "secret stable pendant l'enrolement (rechargement)" "$SECRET" "$(sed -n 's/.*<code>\([A-Z2-7 ]*\)<\/code>.*/\1/p' $BODY | head -n1 | tr -d ' ')"
check "secret jamais en clair en base" 0 "$([ ${#SECRET} -eq 32 ] && sql "SELECT COUNT(*) FROM hq_mfa_totp WHERE secret_enc LIKE '%$SECRET%'" || echo secret_vide)"
req POST /mfa/enrolement "$CE" "_csrf=$CS" "code=000000"
check "enrolement : mauvais code refuse" 422 "$CODE"
check "enrolement refuse : le compte reste en attente" pending_mfa "$(sql "SELECT status FROM hq_staff WHERE id=$IDA")"
req POST /mfa/enrolement "$CE" "_csrf=$CS" "code=$($HELP codefor "$SECRET")"
check "enrolement : bon code accepte" 200 "$CODE"
check "enrolement : 10 codes de secours affiches" 10 "$(grep -oE '[A-Z2-7]{4}(-[A-Z2-7]{4}){3}' $BODY | wc -l)"
BACKUPS=$(grep -oE '[A-Z2-7]{4}(-[A-Z2-7]{4}){3}' $BODY | tr -d '-')
BK1=$(echo "$BACKUPS" | sed -n 1p); BK2=$(echo "$BACKUPS" | sed -n 2p)
check "enrolement : compte actif, 2FA confirme, 10 codes de secours haches" "active/1/10" "$(sql "SELECT status FROM hq_staff WHERE id=$IDA")/$(sql "SELECT COUNT(*) FROM hq_mfa_totp WHERE staff_id=$IDA AND confirmed_at IS NOT NULL")/$(sql "SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE staff_id=$IDA")"
check "codes de secours jamais en clair en base" 0 "$(sql "SELECT COUNT(*) FROM hq_mfa_backup_codes WHERE code_hash='$BK1' OR code_hash LIKE '%$BK1%'")"
CA=$(cookie_of)
check "enrolement : nouvel identifiant de session apres validation" oui "$(yn test -n "$CA" -a "$CA" != "$CE")"
req GET / "$CA"
check "apres enrolement : tableau de bord accessible" "200/oui" "$CODE/$(yn has 'zz_test_a')"
check "tableau de bord : jeu et securite affiches" oui "$(yn has 'Mes permissions')"
# 0.1b-7 : le nombre suit les migrations (3 en 007, davantage ensuite) : on compare a la base
FPERMS=$(sql "SELECT COUNT(*) FROM hq_role_permissions rp JOIN hq_roles r ON r.id=rp.role_id WHERE r.slug='founder'")
check "tableau de bord : toutes les permissions du fondateur ($FPERMS)" "$FPERMS" "$(grep -c '<code>hq\.' $BODY)"
req GET /journal "$CA"
check "journal : accessible au fondateur" 200 "$CODE"
req GET /journal/verification "$CA"
check "verification d'integrite : chaine intacte" "200/oui" "$CODE/$(yn has 'Journal intègre')"

# --- Rejeu du TOTP et codes de secours
req POST /deconnexion "$CA" "_csrf=$(csrf_of)"
CSRF_LOGOUT_OK=$CODE
req GET / "$CA"
check "deconnexion : session invalide ensuite" "302/302" "$CSRF_LOGOUT_OK/$CODE"
reset_limits
NEXT=$($HELP code zz_test_a 1)
post_login zz_test_a "$PWA" "$NEXT"
check "connexion avec un code du pas suivant (fenetre +1)" 302 "$CODE"
CA2=$C1
check "connexion : nouvel identifiant de session (anti-fixation)" oui "$(yn test -n "$CA2" -a "$CA2" != "$C0")"
req GET / "$C0"
check "ancien identifiant (avant connexion) inutilisable" 302 "$CODE"
req GET / "$CA2"
check "nouvelle session valide" 200 "$CODE"
post_login zz_test_a "$PWA" "$NEXT"
check "meme code rejoue : refuse (anti-rejeu)" 401 "$CODE"
post_login zz_test_a "$PWA" "$($HELP code zz_test_a 0)"
check "code d'un pas anterieur au dernier utilise : refuse" 401 "$CODE"
post_login zz_test_a "$PWA" "$BK1"
check "code de secours accepte" 302 "$CODE"
post_login zz_test_a "$PWA" "$BK1"
check "code de secours deja utilise : refuse" 401 "$CODE"
post_login zz_test_a "$PWA" "$(echo "$BK2" | tr 'A-Z' 'a-z')"
check "code de secours en minuscules accepte" 302 "$CODE"
check "audit : code de secours journalise" 2 "$(audit_n staff.backup_code_used "actor='zz_test_a'")"

# --- Force brute : verrouillage
reset_limits
for i in 1 2 3 4 5; do post_login zz_test_c "$PWC" "00000$i"; done
post_login zz_test_c "$PWC" "$($HELP code zz_test_c 1)"
check "apres 5 echecs : meme les bons identifiants sont refuses" 401 "$CODE"
check "verrouillage journalise (blocked)" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE action='staff.login' AND details LIKE '%blocked%'")" -ge 1)"
tlogin zz_test_c "$PWC"
check "verrou leve : connexion de nouveau possible" 302 "$CODE"

# --- Droits (compte B : moderateur, tableau de bord seulement)
reset_limits
post_login zz_test_b "$PWB" ""
CBE=$C1
req GET /mfa/enrolement "$CBE"
SECB=$(sed -n 's/.*<code>\([A-Z2-7 ]*\)<\/code>.*/\1/p' $BODY | head -n1 | tr -d ' '); CSB=$(csrf_of)
req POST /mfa/enrolement "$CBE" "_csrf=$CSB" "code=$($HELP codefor "$SECB")"
CB=$(cookie_of)
req GET / "$CB"
check "moderateur : tableau de bord accessible" 200 "$CODE"
check "moderateur : pas de lien vers le journal" 0 "$(grep -c 'href="/journal' $BODY)"
req GET /journal "$CB"
check "moderateur : journal refuse (403)" 403 "$CODE"
req GET /journal/verification "$CB"
check "moderateur : verification refusee (403)" 403 "$CODE"
check "audit : refus de droit journalises" oui "$(yn test "$(audit_n rbac.denied "actor='zz_test_b'")" -ge 2)"
check "audit : la consultation du journal est journalisee" oui "$(yn test "$(audit_n audit.view "actor='zz_test_a'")" -ge 1)"

# --- Session : liaison a l'appareil, invalidation immediate, expiration
tlogin zz_test_c "$PWC"
CC=$C1
req GET / "$CC"
check "session de C valide" 200 "$CODE"
UA_SAVE=$UA; UA='Autre navigateur/9.9'
req GET / "$CC"
check "autre navigateur avec le meme cookie : session refusee" 302 "$CODE"
UA=$UA_SAVE
req GET / "$CC"
check "session revoquee definitivement apres le changement d'appareil" 302 "$CODE"
check "audit : changement d'appareil journalise" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE action='staff.session_revoked' AND details LIKE '%device_changed%'")" -ge 1)"

tlogin zz_test_c "$PWC"
CC=$C1
req GET / "$CC"; BEFORE=$CODE
sql "UPDATE hq_staff SET sess_version = sess_version + 1 WHERE id=$IDC"
req GET / "$CC"
check "changement de version de session : session morte immediatement" "200/302" "$BEFORE/$CODE"

tlogin zz_test_c "$PWC"
CC=$C1
req GET / "$CC"; BEFORE=$CODE
sql "UPDATE hq_staff SET status='disabled' WHERE id=$IDC"
req GET / "$CC"
check "compte desactive : acces coupe sur-le-champ" "200/302" "$BEFORE/$CODE"
sql "UPDATE hq_staff SET status='active' WHERE id=$IDC"

tlogin zz_test_c "$PWC"
CC=$C1
req GET / "$CC"; BEFORE=$CODE
SESS_ID=${CC#*=}
sql "UPDATE hq_sessions SET last_activity = UNIX_TIMESTAMP() - 1000 WHERE id='$SESS_ID'"
req GET / "$CC"
check "inactivite de plus de 15 minutes : session expiree" "200/302" "$BEFORE/$CODE"

# --- Contenu hostile affiche dans le HQ (blind XSS)
reset_limits
UA_SAVE=$UA; UA='</td><script>alert(1)</script><img src=x onerror=alert(2)>'
post_login "zz_test_<b>x</b>" "mauvais" ""
UA=$UA_SAVE
tlogin zz_test_a "$PWA"
CA=$C1
req GET /journal "$CA"
check "journal : le User-Agent hostile est echappe (pas de balise script)" 0 "$(grep -c '<script>alert' $BODY)"
check "journal : le texte hostile est affiche tel quel, echappe" oui "$(yn grep -q '&lt;script&gt;alert(1)&lt;/script&gt;' $BODY)"
check "journal : aucun attribut onerror actif" 0 "$(grep -c '<img src=x' $BODY)"
check "journal : identifiant saisi non conforme remplace par [invalide]" oui "$(yn test "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE details LIKE '%[invalide]%'")" -ge 1)"
check "journal : aucun script ni style en ligne" 0 "$(grep -c -E '<script|<style|[[:space:]]style=' $BODY)"

# --- Integrite du journal : chaine, falsification, concurrence
check "journal : chaine intacte" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
S0=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")
for i in 1 2 3 4 5 6; do ( $HELP audit 5 > "$T/a$i" ) & done; wait
check "concurrence : 6 processus x 5 ajouts simultanes, sans erreur" 6 "$(cat $T/a* | grep -c '^OK')"
check "concurrence : exactement 30 entrees ajoutees, numeros consecutifs" "30/30" "$(( $(sql "SELECT seq FROM hq_audit_head WHERE id=1") - S0 ))/$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE seq > $S0")"
check "concurrence : chaine toujours intacte (numeros continus)" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
LASTSEQ=$(sql "SELECT MAX(seq) FROM hq_audit_log")
OLD=$(sql "SELECT result FROM hq_audit_log WHERE seq=$((LASTSEQ-3))")
sql "UPDATE hq_audit_log SET result='denied' WHERE seq=$((LASTSEQ-3))"
check "falsification d'une entree detectee (HMAC)" oui "$(yn grep -q "hmac@$((LASTSEQ-3))" <<<"$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)")"
sql "UPDATE hq_audit_log SET result='$OLD' WHERE seq=$((LASTSEQ-3))"
check "entree restauree : chaine intacte" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
OLDACT=$(sql "SELECT created_at FROM hq_audit_log WHERE seq=$((LASTSEQ-2))")
sql "UPDATE hq_audit_log SET created_at='2020-01-01 00:00:00.000000' WHERE seq=$((LASTSEQ-2))"
check "falsification de la date detectee" oui "$(yn grep -q "hmac@$((LASTSEQ-2))" <<<"$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)")"
sql "UPDATE hq_audit_log SET created_at='$OLDACT' WHERE seq=$((LASTSEQ-2))"
OLDHEAD=$(sql "SELECT seq FROM hq_audit_head WHERE id=1")
sql "UPDATE hq_audit_head SET seq = seq + 1 WHERE id=1"
check "en-tete altere (suppression de la fin du journal) detecte" oui "$(yn grep -q 'head_seq' <<<"$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)")"
sql "UPDATE hq_audit_head SET seq = $OLDHEAD WHERE id=1"
check "en-tete restaure : chaine intacte" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"

# --- Premier compte (console)
R1=$(printf '%s' "$PWA" | runuser -u vs-hq -- php $V/hq/cli_hq_bootstrap.php 'zz_test_cli' 'zz-test-cli@example.com' 2>&1 | head -n1)
check "console : un fondateur existe deja (comptes de test) : creation refusee" oui "$(yn grep -q fondateur_existant <<<"$R1")"
R2=$(printf '%s' 'court' | runuser -u vs-hq -- php $V/hq/cli_hq_bootstrap.php 'zz_test_cli' 'zz-test-cli@example.com' 2>&1 | head -n1)
check "console : mot de passe trop court refuse" oui "$(yn grep -q password_short <<<"$R2")"
if [ "$(sql "SELECT COUNT(*) FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE r.slug='founder' AND s.username NOT LIKE 'zz\_test\_%'")" = 0 ]; then
  sql "DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%'"
  R3=$(printf '%s' "$PWA" | runuser -u vs-hq -- php $V/hq/cli_hq_bootstrap.php 'zz_test_cli' 'zz-test-cli@example.com' 2>&1 | head -n1)
  check "console : premier compte (fondateur) cree" OK "${R3%% *}"
  check "console : compte en attente de 2FA, grade fondateur" "pending_mfa/founder" "$(sql "SELECT s.status, r.slug FROM hq_staff s JOIN hq_roles r ON r.id=s.role_id WHERE s.username='zz_test_cli'" | tr '\t' '/')"
  check "console : creation journalisee" 1 "$(audit_n staff.bootstrap "actor='console' AND details LIKE '%zz_test_cli%'")"
  check "console : le mot de passe est hache (Argon2id), jamais en clair" 1 "$(sql "SELECT COUNT(*) FROM hq_staff WHERE username='zz_test_cli' AND password_hash LIKE '\$argon2id\$%'")"
else
  echo "SKIP   console : un vrai fondateur existe deja (test de creation du premier compte ignore)"
fi

# --- VM2
IPSRC=192.0.2.10
req GET /connexion ""
check "VM2 : formulaire de connexion" "200/oui" "$CODE/$(yn grep -q 'name="identifier"' $BODY)"
req GET / ""
check "VM2 : accueil protege (redirection)" 302 "$CODE"
IPSRC=127.0.0.1

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
