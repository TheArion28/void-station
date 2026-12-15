#!/bin/bash
# Etape 0.1b-5 - purge des periodes de veille (DEC-096, DEC-097).
# A lancer en root (su -) sur web-vm-01, APRES le depot de PausePurge.php, du cron et des droits 012 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-12c.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin ; leurs periodes partent avec eux par la cle etrangere).
# Le temps est simule en modifiant les dates en base, jamais l'horloge. Le cron est lance avec --force (purges immediates) :
# les periodes REELLES qui remplissent les conditions sont purgees elles aussi, exactement comme le ferait le cron normal.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
OK=0; KO=0
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')

# Garde-fous
command -v runuser >/dev/null || { echo "runuser introuvable : lancer ce test dans un shell root ouvert par 'su -' - STOP"; exit 1; }
LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
if [ -n "$LINT" ]; then echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP :"; echo "$LINT"; exit 1; fi
LOAD=$(php $V/database/tests/check-load.php 2>&1)
if [ "$LOAD" != "OK" ]; then echo "UNE CLASSE NE SE CHARGE PAS - STOP : $LOAD"; exit 1; fi
[ -f $V/app/Game/PausePurge.php ] || { echo "PausePurge.php absent - STOP"; exit 1; }
grep -q 'PausePurge::run' $V/app/cron.php || { echo "cron.php n'est pas la version 0.1b-5 - STOP"; exit 1; }

sql() { $M -N -e "$1"; }
purge() {
  sql "DELETE FROM station_faults WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%') OR requested_by IN (SELECT id FROM hq_staff WHERE username LIKE 'zz\_test\_%');
       DELETE FROM hq_staff WHERE username LIKE 'zz\_test\_%';
       DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM stations WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_%');
       DELETE FROM users WHERE username LIKE 'zz\_test\_%';"
}
purge
cleanup() {
  purge
  echo "--- rapprochement final : $(runuser -u vs-game -- php $V/app/cli_reconcile.php 2>&1 | head -n1 | cut -c1-120)"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), HQ $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'"), pannes $(sql "SELECT COUNT(*) FROM station_faults WHERE reason LIKE 'zz-test%'"), veilles orphelines $(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id NOT IN (SELECT id FROM users)") (attendu : 0, 0, 0, 0)"
}
trap cleanup EXIT

yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
fld() { grep -o "\"$2\":-\\?[0-9]*" <<<"$1" | head -n1 | cut -d: -f2; }
flg() { grep -o "\"$2\":\\(true\\|false\\)" <<<"$1" | head -n1 | cut -d: -f2; }
mkuser() {
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  echo "$id"
}
# Station lancee ; battery_at et last_extracted_at il y a $2 et $3 jours (0 = maintenant)
setst() { sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 60 DAY, extractor_active=1,
               battery=1800, battery_at=UTC_TIMESTAMP() - INTERVAL $2 DAY, last_extracted_at=UTC_TIMESTAMP() - INTERVAL $3 DAY WHERE user_id=$1"; }
# Periode fermee : debut il y a $2 jours, fin il y a $3 jours
pause_closed() { sql "INSERT INTO station_pauses (user_id, paused_from, paused_until) VALUES ($1, UTC_TIMESTAMP() - INTERVAL $2 DAY, UTC_TIMESTAMP() - INTERVAL $3 DAY)"; }
npauses() { sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$1"; }
cron_force() { local o i; for i in 1 2 3 4 5 6; do o=$(runuser -u vs-game -- php $V/app/cron.php --force 2>&1); case "$o" in *"VERROU OCCUPE"*) sleep 4;; *) break;; esac; done; echo "$o"; }

echo "=== Etape 0.1b-5 : purge des periodes de veille ($(hostname))"
HQ1=$($HELP create zz_test_hq1 admin 'Phrase-Test-Staff-Un-4812' 0 | sed -n 's/^ID=//p')
check "membre du HQ de test cree (auteur de la panne de test)" oui "$(yn test -n "$HQ1")"

# A. Periode fermee il y a 40 jours, station reglee aujourd'hui : purgeable
UA=$(mkuser zz_test_p1); setst $UA 0 0; pause_closed $UA 41 40
# B. Periode fermee il y a 5 jours : trop recente (retention de 30 jours)
UB=$(mkuser zz_test_p2); setst $UB 0 0; pause_closed $UB 6 5
# C. Periode fermee il y a 40 jours, mais derniere inscription d'extraction il y a 45 jours : encore lue par le calcul
UC=$(mkuser zz_test_p3); setst $UC 0 45; pause_closed $UC 41 40
# C2. Meme chose avec le dernier reglage de la batterie il y a 45 jours
UC2=$(mkuser zz_test_p4); setst $UC2 45 0; pause_closed $UC2 41 40
# D. Periode OUVERTE depuis 60 jours : jamais purgee
UD=$(mkuser zz_test_p5); setst $UD 0 0
sql "INSERT INTO station_pauses (user_id, paused_from) VALUES ($UD, UTC_TIMESTAMP() - INTERVAL 60 DAY)"
# E. Periode ancienne, mais une panne activee commence avant elle et se termine apres la borne de lecture (rejeu possible)
UE=$(mkuser zz_test_p6); setst $UE 35 35; pause_closed $UE 41 40
sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, fault_from, fault_until, start_battery)
     VALUES ($UE, 180, 'zz-test-purge', $HQ1, 'done', UTC_TIMESTAMP(), UTC_TIMESTAMP() - INTERVAL 42 DAY, UTC_TIMESTAMP() - INTERVAL 35 DAY, 600)"
# E2. Meme joueur-type, mais la panne est terminee bien avant la borne : la periode redevient purgeable
UE2=$(mkuser zz_test_p7); setst $UE2 35 35; pause_closed $UE2 41 40
sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, fault_from, fault_until, start_battery)
     VALUES ($UE2, 180, 'zz-test-purge', $HQ1, 'done', UTC_TIMESTAMP(), UTC_TIMESTAMP() - INTERVAL 42 DAY, UTC_TIMESTAMP() - INTERVAL 41 DAY, 600)"
# F. Le calcul du joueur A ne change pas : lecture avant / apres (batterie pleine, donc stable d'une minute a l'autre)
UF=$(mkuser zz_test_p8); setst $UF 0 0; pause_closed $UF 41 40; pause_closed $UF 50 45
R1=$($SCLI state $UF)

check "avant purge : 1/1/1/1/1/1/1/2 periodes" "1/1/1/1/1/1/1/2" "$(npauses $UA)/$(npauses $UB)/$(npauses $UC)/$(npauses $UC2)/$(npauses $UD)/$(npauses $UE)/$(npauses $UE2)/$(npauses $UF)"

OUT=$(cron_force)
check "cron --force : execution sans erreur" oui "$(yn grep -q '^OK ' <<<"$OUT")"
check "cron : le resume compte des purges" oui "$(yn grep -q 'purges=[1-9]' <<<"$OUT")"

check "A : periode fermee il y a 40 jours, station reglee depuis : purgee" 0 "$(npauses $UA)"
check "B : periode fermee il y a 5 jours (retention 30 jours) : conservee" 1 "$(npauses $UB)"
check "C : derniere extraction plus ancienne que la periode : conservee" 1 "$(npauses $UC)"
check "C2 : dernier reglage de batterie plus ancien que la periode : conservee" 1 "$(npauses $UC2)"
check "D : periode encore ouverte : conservee" 1 "$(npauses $UD)"
check "E : panne activee qui recouvre la periode et la borne de lecture : conservee" 1 "$(npauses $UE)"
check "E2 : panne terminee avant la borne : periode purgee" 0 "$(npauses $UE2)"
check "F : les 2 periodes anciennes purgees" 0 "$(npauses $UF)"
R2=$($SCLI state $UF)
check "F : lecture identique avant et apres la purge (batterie, demande, veille, delestage)" \
  "$(fld "$R1" stored)/$(fld "$R1" demand)/$(flg "$R1" paused)/$(flg "$R1" shed)" \
  "$(fld "$R2" stored)/$(fld "$R2" demand)/$(flg "$R2" paused)/$(flg "$R2" shed)"

OUT=$(cron_force)
check "second passage : rien de plus a purger pour les joueurs de test" "1/1/1/1/1" "$(npauses $UB)/$(npauses $UC)/$(npauses $UC2)/$(npauses $UD)/$(npauses $UE)"

OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php 2>&1 | head -n1)
check "rapprochement du registre : aucune anomalie (la purge ne touche pas au registre)" oui "$(yn grep -q '^OK anomalies=0' <<<"$OUT")"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
