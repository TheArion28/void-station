#!/bin/bash
# Etape 0.1b-6 - DEC-098 : une veille fermee PENDANT une panne terminee doit compter dans le rejeu de cette panne, meme quand
# la fenetre d'extraction a ete ouverte en pleine panne (apres la fin de la veille).
# A lancer en root (su -) sur web-vm-01 :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-12d.sh)
# Comptes de test zz_test_* crees en base, supprimes a la fin. Le temps est simule par les dates en base, jamais l'horloge.
#
# Scenario (secondes depuis le debut de la panne ; panne de 180 min, batterie de depart 600, lecture a +11 400 s) :
#   veille de 0 a 3 000 s (stock plein), puis fenetre d'extraction ouverte a +3 600 s, panne deja terminee et repliee.
#   Modele : avec la veille, delestage a partir de +6 000 s -> 120 unites dues ; sans elle, des +3 600 s -> 60 unites.
#   Le temoin (meme panne, sans veille) doit recevoir 60 dans les deux versions du code.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
OK=0; KO=0
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')

command -v runuser >/dev/null || { echo "runuser introuvable : lancer ce test dans un shell root ouvert par 'su -' - STOP"; exit 1; }
LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
if [ -n "$LINT" ]; then echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP :"; echo "$LINT"; exit 1; fi
LOAD=$(php $V/database/tests/check-load.php 2>&1)
if [ "$LOAD" != "OK" ]; then echo "UNE CLASSE NE SE CHARGE PAS - STOP : $LOAD"; exit 1; fi
VERSION_OK=1; grep -q 'pausesFrom' $V/app/Game/Station.php || VERSION_OK=0
[ "$VERSION_OK" = 1 ] || echo "NOTE : Station.php n'a pas la correction DEC-098 (test de constat : le joueur A doit ECHOUER avec 100)"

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

check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
fld() { grep -o "\"$2\":-\\?[0-9]*" <<<"$1" | head -n1 | cut -d: -f2; }
wal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
ent() { sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1"; }
mkuser() {
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  echo "$id"
}
# Panne terminee et deja repliee (status done), debut il y a 11 400 s ; fenetre d'extraction ouverte a +3 600 s ; batterie reglee a la fin
scenario() {
  sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 DAY, extractor_active=1,
         last_extracted_at = UTC_TIMESTAMP() - INTERVAL 7800 SECOND,
         battery = 0, battery_at = UTC_TIMESTAMP() - INTERVAL 600 SECOND WHERE user_id=$1"
  sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at, fault_from, fault_until, start_battery)
       VALUES ($1, 180, 'zz-test-dec098', $HQ1, 'done', UTC_TIMESTAMP(), $HQ2, UTC_TIMESTAMP() - INTERVAL 11500 SECOND,
               UTC_TIMESTAMP() - INTERVAL 11400 SECOND, UTC_TIMESTAMP() - INTERVAL 600 SECOND, 600)"
}

echo "=== Etape 0.1b-6 : DEC-098, veille dans le rejeu d'une panne terminee ($(hostname))"
HQ1=$($HELP create zz_test_hq1 admin 'Phrase-Test-Staff-Un-4812' 0 | sed -n 's/^ID=//p')
HQ2=$($HELP create zz_test_hq2 founder 'Phrase-Test-Staff-Deux-7391' 0 | sed -n 's/^ID=//p')
check "membres du HQ de test crees (auteurs de la panne)" oui "$( [ -n "$HQ1" ] && [ -n "$HQ2" ] && echo oui || echo non)"

# A : veille fermee pendant la panne (de +0 a +3 000 s)
UA=$(mkuser zz_test_d1); scenario $UA
sql "INSERT INTO station_pauses (user_id, paused_from, paused_until) VALUES ($UA, UTC_TIMESTAMP() - INTERVAL 11400 SECOND, UTC_TIMESTAMP() - INTERVAL 8400 SECOND)"
# T : temoin, meme panne, aucune veille
UT=$(mkuser zz_test_d2); scenario $UT

check "depart : 40 metal, 1 ecriture chacun" "40/1/40/1" "$(wal $UA)/$(ent $UA)/$(wal $UT)/$(ent $UT)"
RA=$($SCLI state $UA); RT=$($SCLI state $UT)
check "temoin sans veille : 60 unites inscrites (delestage des +3 600 s)" "100/2" "$(wal $UT)/$(ent $UT)"
check "A, veille comptee dans le rejeu : 120 unites inscrites (delestage a partir de +6 000 s)" "160/2" "$(wal $UA)/$(ent $UA)"
check "A : le joueur voit 160" 160 "$(fld "$RA" metal)"
check "A : la veille fermee est intacte (rien n'est reecrit)" 1 "$(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$UA AND paused_until IS NOT NULL")"
$SCLI state $UA >/dev/null
check "A : seconde lecture : aucun second credit" "160/2" "$(wal $UA)/$(ent $UA)"
check "registres A et temoin intacts" "CLEAN/CLEAN" "$($LCLI verify $UA)/$($LCLI verify $UT)"

OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php 2>&1 | head -n1)
check "rapprochement du registre : aucune anomalie" oui "$(grep -q '^OK anomalies=0' <<<"$OUT" && echo oui || echo non)"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
