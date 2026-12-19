#!/bin/bash
# Lot 0.1b-10 : blocage automatique des adresses IP, levee par SSH avec audit signe, purge des comptes jamais actives.
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -") :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-17.sh)
# Adresses de test : 203.0.113.0/24 (reservee a la documentation, jamais routee) et 127.0.0.1. Comptes de test : zz_test_*.
# Rien n'est envoye a l'exterieur ; le temps est avance en modifiant des dates en base, jamais l'horloge du serveur.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
BCLI="runuser -u vs-game -- php $V/database/tests/ban-cli.php"
HBAN="runuser -u vs-hq -- php $V/hq/cli_hq_ban.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0
IPS="'203.0.113.11','203.0.113.12','203.0.113.13','203.0.113.14','203.0.113.15','203.0.113.16'"

# --- Arret net si le code deploye ne compile pas, ne se charge pas, ou si la base n'est pas prete
command -v runuser >/dev/null || { echo "runuser introuvable : ouvrez le shell root avec \"su -\" (ou export PATH=/usr/sbin:/sbin:\$PATH) - STOP"; exit 1; }
LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
[ -z "$LINT" ] || { echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP :"; echo "$LINT"; exit 1; }
[ "$(php $V/database/tests/check-load.php 2>&1)" = OK ] || { echo "UNE CLASSE NE SE CHARGE PAS - STOP"; exit 1; }
sql() { $M -N -e "SET time_zone = '+00:00'; $1"; }
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='016_security'")" = 1 ] || { echo "migration 016_security non appliquee - STOP"; exit 1; }
[ "$(sql "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='voidstation' AND TRIGGER_NAME='users_guard_delete'")" = 1 ] || { echo "declencheur users_guard_delete absent (016_security.sql des droits non appliques) - STOP"; exit 1; }
grep -q 'IpBan::afterEvent' $V/app/Security/SecurityLog.php || { echo "SecurityLog.php n'est pas la version 0.1b-10 - STOP"; exit 1; }
[ -s $V/hq/cli_hq_ban.php ] && [ -s $V/database/tests/ban-cli.php ] || { echo "cli_hq_ban.php ou ban-cli.php absent - STOP"; exit 1; }
$M -e "DELETE FROM ip_bans WHERE id = 0" 2>/dev/null || { echo "le compte de migration ne peut pas supprimer dans ip_bans (nettoyage des essais impossible) - STOP"; exit 1; }

purge() {
  sql "DELETE FROM ip_bans WHERE ip IN (INET6_ATON('127.0.0.1'), INET6_ATON('0.0.0.0'), INET6_ATON('203.0.113.11'), INET6_ATON('203.0.113.12'), INET6_ATON('203.0.113.13'),
         INET6_ATON('203.0.113.14'), INET6_ATON('203.0.113.15'), INET6_ATON('203.0.113.16'));
       DELETE FROM security_events WHERE ip IN (INET6_ATON('127.0.0.1'), INET6_ATON('0.0.0.0'), INET6_ATON('203.0.113.11'), INET6_ATON('203.0.113.12'), INET6_ATON('203.0.113.13'),
         INET6_ATON('203.0.113.14'), INET6_ATON('203.0.113.15'), INET6_ATON('203.0.113.16'));
       DELETE FROM stations WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM users WHERE username LIKE 'zz\_test\_%';
       DELETE FROM rate_limits WHERE bucket LIKE 'game:%' OR bucket LIKE 'hq:%';"
}
purge
cleanup() {
  purge
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- nettoyage fait ; restes : blocages de test $(sql "SELECT COUNT(*) FROM ip_bans WHERE ip IN (INET6_ATON('127.0.0.1'), INET6_ATON('203.0.113.11'), INET6_ATON('203.0.113.12'), INET6_ATON('203.0.113.13'), INET6_ATON('203.0.113.14'), INET6_ATON('203.0.113.15'), INET6_ATON('203.0.113.16'))"), joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'")"
}
trap cleanup EXIT

check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
nban() { sql "SELECT COUNT(*) FROM ip_bans WHERE ip = INET6_ATON('$1')"; }
live() { sql "SELECT COUNT(*) FROM ip_bans WHERE ip = INET6_ATON('$1') AND lifted_at IS NULL AND expires_at > UTC_TIMESTAMP()"; }
bid() { sql "SELECT MAX(id) FROM ip_bans WHERE ip = INET6_ATON('$1')"; }
evts() { sql "SELECT COUNT(*) FROM security_events WHERE ip = INET6_ATON('$1')"; }

echo "=== A. Seuil : 14 evenements ne bloquent pas, le 15e bloque"
IP=203.0.113.11
check "14 evenements : pas de blocage" "OK bloque=non" "$($BCLI events $IP 14)"
check "14 evenements : aucune ligne dans ip_bans" 0 "$(nban $IP)"
check "15e evenement : blocage" "OK bloque=oui" "$($BCLI events $IP 1)"
check "une seule ligne de blocage" 1 "$(nban $IP)"
check "le blocage enregistre 15 evenements" 15 "$(sql "SELECT events FROM ip_bans WHERE ip = INET6_ATON('$IP')")"
check "profil enregistre : game" game "$(sql "SELECT profile FROM ip_bans WHERE ip = INET6_ATON('$IP')")"
S=$($BCLI left $IP | sed -n 's/^OK \([0-9]*\)$/\1/p')
check "duree restante : entre 3590 et 3600 s" oui "$([ -n "$S" ] && [ "$S" -ge 3590 ] && [ "$S" -le 3600 ] && echo oui || echo "non ($S)")"
check "5 evenements de plus : toujours une seule ligne (pas de doublon)" 1 "$($BCLI events $IP 5 >/dev/null; nban $IP)"
check "une autre adresse n'est pas touchee" "OK aucun" "$($BCLI left 203.0.113.12)"

echo "=== B. Fenetre de 10 minutes"
IP=203.0.113.12
sql "INSERT INTO security_events (profile, type, ip, method, uri, score, created_at)
     SELECT 'game', 'login_fail', INET6_ATON('$IP'), 'POST', '/zz-test', 1, UTC_TIMESTAMP() - INTERVAL 11 MINUTE FROM (SELECT 1 FROM information_schema.COLUMNS LIMIT 20) x"
check "20 evenements vieux de 11 minutes presents" 20 "$(evts $IP)"
check "14 evenements recents (+20 vieux) : pas de blocage" "OK bloque=non" "$($BCLI events $IP 14)"
check "15e evenement recent : blocage" "OK bloque=oui" "$($BCLI events $IP 1)"
check "le blocage compte 15 evenements (les vieux ne comptent pas)" 15 "$(sql "SELECT events FROM ip_bans WHERE ip = INET6_ATON('$IP')")"

echo "=== C. Adresses jamais bloquees"
check "127.0.0.1 : 20 evenements, pas de blocage" "OK bloque=non" "$($BCLI events 127.0.0.1 20)"
check "127.0.0.1 : aucune ligne" 0 "$(nban 127.0.0.1)"
check "adresse illisible (0.0.0.0) : 20 evenements, pas de blocage" "OK bloque=non" "$($BCLI events 0.0.0.0 20)"
check "adresse illisible : aucune ligne" 0 "$(nban 0.0.0.0)"
check "adresse de BAN_ALLOW : 20 evenements, pas de blocage" "OK bloque=non" "$($BCLI events 203.0.113.13 20 login_fail 203.0.113.13)"
check "adresse de BAN_ALLOW : aucune ligne" 0 "$(nban 203.0.113.13)"
check "meme adresse sans BAN_ALLOW : bloquee (la liste fait bien la difference)" "OK bloque=oui" "$($BCLI events 203.0.113.13 1)"

echo "=== D. Les requetes bloquees recoivent 403 ; /health reste servi"
H=(--resolve voidstation.shendow.fr:80:127.0.0.1 -H 'X-Forwarded-Proto: https' -H 'Accept: application/json' -s -m 20)
code() { curl "${H[@]}" -o $T/body -D $T/hdr -w '%{http_code}' "http://voidstation.shendow.fr$1"; }
check "avant blocage : /api/session repond 200 ou 401 (pas 403)" oui "$(c=$(code /api/session); [ "$c" != 403 ] && echo oui || echo "non ($c)")"
sql "INSERT INTO ip_bans (ip, profile, events, expires_at) VALUES (INET6_ATON('127.0.0.1'), 'game', 15, UTC_TIMESTAMP() + INTERVAL 1 HOUR)"
E0=$(evts 127.0.0.1)
check "127.0.0.1 bloquee : /api/session repond 403" 403 "$(code /api/session)"
check "... avec Retry-After entre 3500 et 3600" oui "$(r=$(grep -i '^retry-after:' $T/hdr | tr -dc 0-9); [ -n "$r" ] && [ "$r" -ge 3500 ] && [ "$r" -le 3600 ] && echo oui || echo "non ($r)")"
check "... et un message sobre, sans detail" "Acces temporairement bloque" "$(cat $T/body)"
check "/health reste servi (surveillance)" 200 "$(code /health)"
check "la page d'accueil est aussi bloquee" 403 "$(code /)"
check "une requete bloquee n'ecrit aucun evenement de securite" "$E0" "$(evts 127.0.0.1)"
sql "UPDATE ip_bans SET lifted_at = UTC_TIMESTAMP(), lifted_by = 'test' WHERE ip = INET6_ATON('127.0.0.1')"
check "blocage leve : /api/session repond de nouveau (pas 403)" oui "$(c=$(code /api/session); [ "$c" != 403 ] && echo oui || echo "non ($c)")"
sql "DELETE FROM ip_bans WHERE ip = INET6_ATON('127.0.0.1');
     INSERT INTO ip_bans (ip, profile, events, created_at, expires_at) VALUES (INET6_ATON('127.0.0.1'), 'game', 15, UTC_TIMESTAMP() - INTERVAL 2 HOUR, UTC_TIMESTAMP() - INTERVAL 1 HOUR)"
check "blocage echu : /api/session repond de nouveau (pas 403)" oui "$(c=$(code /api/session); [ "$c" != 403 ] && echo oui || echo "non ($c)")"
sql "DELETE FROM ip_bans WHERE ip = INET6_ATON('127.0.0.1')"

echo "=== E. Levee par SSH : audit signe, compteur remis a zero"
IP=203.0.113.11
ID=$(bid $IP)
check "chaine d'audit intacte avant la levee" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
N0=$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE action = 'ban.lift'")
$HBAN list 2>&1 | grep -q "203.0.113.11" && L=oui || L=non
check "list : le blocage en cours est affiche" oui "$L"
$HBAN status $IP 2>&1 | grep -q "bloquee        : oui" && L=oui || L=non
check "status : adresse bloquee" oui "$L"
$HBAN lift abc Motif assez long pour passer >/dev/null 2>&1; check "lift : numero invalide refuse (code 1)" 1 "$?"
$HBAN lift $ID court >/dev/null 2>&1; check "lift : motif trop court refuse (code 1)" 1 "$?"
$HBAN lift 999999999 Motif assez long pour passer >/dev/null 2>&1; check "lift : numero inconnu refuse (code 1)" 1 "$?"
check "les refus n'ont rien change (blocage toujours actif)" 1 "$(live $IP)"
check "les refus n'ont rien ecrit dans l'audit" "$N0" "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE action = 'ban.lift'")"
$HBAN lift $ID Essai automatique de la levee >/dev/null 2>&1; check "lift : levee acceptee (code 0)" 0 "$?"
check "blocage leve (plus de ligne active)" 0 "$(live $IP)"
check "levee par : ssh" ssh "$(sql "SELECT lifted_by FROM ip_bans WHERE id = $ID")"
check "motif enregistre" "Essai automatique de la levee" "$(sql "SELECT lift_reason FROM ip_bans WHERE id = $ID")"
check "audit : une entree ban.lift de plus" $((N0 + 1)) "$(sql "SELECT COUNT(*) FROM hq_audit_log WHERE action = 'ban.lift'")"
check "audit : resultat ok, cible = le blocage" "ok ip_ban $ID" "$(sql "SELECT CONCAT(result, ' ', target_type, ' ', target_id) FROM hq_audit_log WHERE action = 'ban.lift' ORDER BY seq DESC LIMIT 1")"
check "chaine d'audit toujours intacte apres la levee" CLEAN "$(runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php)"
$HBAN lift $ID Deuxieme levee du meme blocage >/dev/null 2>&1; check "lift : deuxieme levee refusee (code 1)" 1 "$?"
check "le jeu ne voit plus de blocage pour cette adresse" "OK aucun" "$($BCLI left $IP)"
sleep 2
check "apres la levee : 14 nouveaux evenements ne rebloquent pas (compteur remis a zero)" "OK bloque=non" "$($BCLI events $IP 14)"
check "... et le 15e nouveau evenement rebloque" "OK bloque=oui" "$($BCLI events $IP 1)"
check "deux lignes dans l'historique (le blocage leve est conserve)" 2 "$(nban $IP)"

echo "=== F. Purge des comptes jamais actives (7 jours)"
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
mk() { # nom statut age_jours verifie(0|1)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at, created_at) VALUES ('$1', '$1@example.com', '$HASH', '$2',
       $([ "$4" = 1 ] && echo UTC_TIMESTAMP\(\) || echo NULL), UTC_TIMESTAMP() - INTERVAL $3 DAY)"
}
mk zz_test_p8 pending 8 0       # a supprimer
mk zz_test_p6 pending 6 0       # trop recent
mk zz_test_pv pending 30 1      # e-mail verifie
mk zz_test_ac active 30 1       # actif
mk zz_test_su suspended 30 0    # suspendu
mk zz_test_ps pending 30 0      # ancien MAIS avec une station : la cle etrangere le protege
sql "INSERT INTO stations (user_id) SELECT id FROM users WHERE username = 'zz_test_ps'"
R=$($BCLI purge)
check "la purge repond OK" oui "$([[ "$R" =~ ^OK\ [0-9]+$ ]] && echo oui || echo "non ($R)")"
ex() { sql "SELECT COUNT(*) FROM users WHERE username = '$1'"; }
check "pending 8 jours sans e-mail verifie : supprime" 0 "$(ex zz_test_p8)"
check "pending 6 jours : conserve" 1 "$(ex zz_test_p6)"
check "pending ancien avec e-mail verifie : conserve" 1 "$(ex zz_test_pv)"
check "actif ancien : conserve" 1 "$(ex zz_test_ac)"
check "suspendu ancien : conserve" 1 "$(ex zz_test_su)"
check "pending ancien avec une station : conserve, sans erreur" 1 "$(ex zz_test_ps)"
check "la purge a supprime au moins le compte de test (compteur >= 1)" oui "$([ "${R#OK }" -ge 1 ] 2>/dev/null && echo oui || echo "non ($R)")"
check "deuxieme passage : rien de plus a supprimer" "OK 0" "$($BCLI purge)"
