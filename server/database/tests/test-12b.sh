#!/bin/bash
# Etape 0.1b-4 - veille de l'extracteur (DEC-087) : un extracteur lance dont le stock est plein ne consomme rien.
# A lancer en root sur web-vm-01, APRES la migration 011 et ses droits :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-12b.sh)
# Comptes de test : zz_test_* (crees directement en base, supprimes a la fin avec leur registre, leur station, leurs pannes et
# leurs periodes de veille). Aucun e-mail n'est envoye. Le temps est avance en modifiant les dates en base, jamais l'horloge.
# Les entrees du journal d'audit produites par ce test (comptes HQ de test) RESTENT : le journal est en ajout seul.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
LCLI="php $V/database/tests/ledger-cli.php"
SCLI="php $V/database/tests/station-cli.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
OK=0; KO=0
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')

# Garde-fous : le code doit compiler ET se charger, les migrations et les nouveaux fichiers etre en place
LINT=$(find $V/app $V/hq -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
if [ -n "$LINT" ]; then echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP (aucun test n'a ete lance) :"; echo "$LINT"; exit 1; fi
LOAD=$(php $V/database/tests/check-load.php 2>&1)
if [ "$LOAD" != "OK" ]; then echo "UNE CLASSE NE SE CHARGE PAS - STOP (aucun test n'a ete lance) : $LOAD"; exit 1; fi
grep -q '^LEDGER_KEY=[a-f0-9]\{64\}$' $V/config/game/.env || { echo "LEDGER_KEY absente - STOP"; exit 1; }
[ "$($M -N -e "SELECT COUNT(*) FROM schema_migrations WHERE version='011_station_pauses'")" = 1 ] || { echo "migration 011 non appliquee - STOP"; exit 1; }
grep -q 'syncPause' $V/app/Game/Station.php || { echo "Station.php n'est pas la version 0.1b-4 - STOP"; exit 1; }
grep -q 'settleStation' $V/app/Game/AdjustmentApplier.php || { echo "AdjustmentApplier.php n'est pas la version 0.1b-4 - STOP"; exit 1; }
grep -q 'inPause' $V/app/Game/EnergyModel.php || { echo "EnergyModel.php n'est pas la version 0.1b-4 - STOP"; exit 1; }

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
  echo "--- rapprochement final : $(runuser -u vs-game -- php $V/app/cli_reconcile.php 2>&1 | head -n1 | cut -c1-120)"
  echo "--- nettoyage fait ; restes : joueurs $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_%'"), HQ $(sql "SELECT COUNT(*) FROM hq_staff WHERE username LIKE 'zz\_test\_%'"), pannes $(sql "SELECT COUNT(*) FROM station_faults WHERE reason LIKE 'zz-test%'"), veilles orphelines $(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id NOT IN (SELECT id FROM users)") (attendu : 0, 0, 0, 0)"
}
trap cleanup EXIT

yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
# Valeurs de la reponse JSON de la station (les cles sont UNIQUES dans la reponse)
fld() { grep -o "\"$2\":-\\?[0-9]*" <<<"$1" | head -n1 | cut -d: -f2; }
flg() { grep -o "\"$2\":\\(true\\|false\\)" <<<"$1" | head -n1 | cut -d: -f2; }
wal() { sql "SELECT metal FROM wallets WHERE user_id=$1"; }
ent() { sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1"; }
open_n() { sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$1 AND paused_until IS NULL"; }
closed_n() { sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$1 AND paused_until IS NOT NULL"; }
mkuser() { # pseudo -> id (compte actif, portefeuille ouvert avec 40 metal, station creee : batterie 10 UE)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(sql "SELECT id FROM users WHERE username='$1'")
  $LCLI open "$id" >/dev/null
  $SCLI state "$id" >/dev/null
  echo "$id"
}
fill() { $LCLI apply "$1" $((200 - $(wal "$1"))) extraction "test-fill-$1-0001" >/dev/null; }   # amene le stock a 200 (plein)
# Relais repare, extracteur lance depuis maintenant, batterie de 10 UE, aucune extraction due
setup_ext() { sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR, extractor_active=1, last_extracted_at=UTC_TIMESTAMP(), battery=600, battery_at=UTC_TIMESTAMP() WHERE user_id=$1"; }
open_pause() { sql "INSERT INTO station_pauses (user_id, paused_from) VALUES ($1, UTC_TIMESTAMP() - INTERVAL $2 SECOND)"; }
wait_quiet() { while [ "$(date +%S | sed 's/^0//')" -ge 52 ] || [ "$(date +%S | sed 's/^0//')" -lt 3 ]; do sleep 1; done; }
cron_raw() { runuser -u vs-game -- php $V/app/cron.php 2>&1; }
cron_run() { local o i; for i in 1 2 3 4 5 6; do o=$(cron_raw); case "$o" in *"VERROU OCCUPE"*) sleep 4;; *) break;; esac; done; echo "$o"; }
fault_row() { # joueur debut_il_y_a_s duree_min batterie_depart -> insere une panne ACTIVE (comme si le jeu l'avait activee)
  # Invariant du vrai jeu : une panne demarre TOUJOURS apres le dernier reglage de la batterie (battery_at). On le respecte ici,
  # sinon la lecture ignorerait volontairement les veilles anterieures a ce reglage.
  sql "UPDATE stations SET battery_at = UTC_TIMESTAMP() - INTERVAL $2 SECOND WHERE user_id=$1"
  sql "INSERT INTO station_faults (user_id, duration_min, reason, requested_by, status, expires_at, decided_by, decided_at, fault_from, fault_until, start_battery)
       VALUES ($1, $3, 'zz-test-veille', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP(), UTC_TIMESTAMP() - INTERVAL $2 SECOND,
               UTC_TIMESTAMP() - INTERVAL $2 SECOND + INTERVAL $3 MINUTE, $4)"
}

echo "=== Etape 0.1b-4 : veille de l'extracteur ($(hostname))"
HQ1=$($HELP create zz_test_hq1 admin 'Phrase-Test-Staff-Un-4812' 0 | sed -n 's/^ID=//p')
HQ2=$($HELP create zz_test_hq2 founder 'Phrase-Test-Staff-Deux-7391' 0 | sed -n 's/^ID=//p')
check "membres du HQ de test crees" oui "$(yn test -n "$HQ1" -a -n "$HQ2")"

# --- A. Stock plein : la veille s'ouvre, l'extracteur ne consomme rien
U1=$(mkuser zz_test_a1); fill $U1; setup_ext $U1
check "joueur A : stock plein (200), 2 ecritures au registre (metal initial, remplissage)" "200/2" "$(wal $U1)/$(ent $U1)"
R=$($SCLI state $U1)
check "stock plein, extracteur lance : en veille et plein" "true/true" "$(flg "$R" paused)/$(flg "$R" full)"
check "veille : l'extracteur ne consomme rien : demande 16 (8+5+3), marge 14, eclairage alimente" "16/14/true" "$(fld "$R" demand)/$(fld "$R" margin)/$(flg "$R" lighting)"
check "veille : ce n'est PAS un delestage (rien n'est coupe faute d'energie)" false "$(flg "$R" shed)"
check "veille enregistree : une periode ouverte" 1 "$(open_n $U1)"
$SCLI state $U1 >/dev/null; $SCLI state $U1 >/dev/null
check "lectures suivantes : toujours une seule periode ouverte (pas de doublon)" "1/0" "$(open_n $U1)/$(closed_n $U1)"
for i in $(seq 1 20); do ( $SCLI state $U1 > "/tmp/zz12b-$i" ) & done; wait
check "20 lectures en parallele : aucune erreur, toujours une seule periode ouverte" "0/1" "$(cat /tmp/zz12b-* | grep -c '^ERR')/$(open_n $U1)"
rm -f /tmp/zz12b-*
check "la veille n'ecrit rien au registre ni au portefeuille" "200/2" "$(wal $U1)/$(ent $U1)"
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() - INTERVAL 100 SECOND WHERE user_id=$U1"
R=$($SCLI state $U1)
check "stock plein et extraction due : rien n'est credite, la fenetre repart de maintenant" "200/2/true" "$(fld "$R" metal)/$(ent $U1)/$(flg "$R" paused)"

# --- B. Stock non plein, ou extracteur non lance : pas de veille
U2=$(mkuser zz_test_a2); setup_ext $U2
R=$($SCLI state $U2)
check "stock non plein (40), extracteur lance : pas de veille, demande 28 (8+5+12+3), marge 2" "false/28/2/false" "$(flg "$R" paused)/$(fld "$R" demand)/$(fld "$R" margin)/$(flg "$R" shed)"
check "stock non plein : aucune periode enregistree" 0 "$(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$U2")"
U3=$(mkuser zz_test_a3); fill $U3
sql "UPDATE stations SET relay_state='repaired', repair_ready_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE user_id=$U3"
R=$($SCLI state $U3)
check "extracteur non lance, stock plein : pas de veille (il est arrete), demande 16, aucune periode" "false/16/0" "$(flg "$R" paused)/$(fld "$R" demand)/$(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$U3")"

# --- C. Fermeture et reouverture
$LCLI apply $U1 -10 extraction "test-spend-a1-0001" >/dev/null
sql "UPDATE stations SET last_extracted_at = UTC_TIMESTAMP() WHERE user_id=$U1"
R=$($SCLI state $U1)
check "le stock n'est plus plein (190) : la veille se ferme, l'extracteur reconsomme : demande 28" "false/28/190" "$(flg "$R" paused)/$(fld "$R" demand)/$(fld "$R" metal)"
check "periode fermee : 0 ouverte, 1 fermee avec une date de fin" "0/1/1" "$(open_n $U1)/$(closed_n $U1)/$(sql "SELECT paused_until >= paused_from FROM station_pauses WHERE user_id=$U1 AND paused_until IS NOT NULL")"
$LCLI apply $U1 10 extraction "test-refill-a1-0001" >/dev/null
R=$($SCLI state $U1)
check "le stock est de nouveau plein : une NOUVELLE periode s'ouvre (2 au total)" "true/16/1/2" "$(flg "$R" paused)/$(fld "$R" demand)/$(open_n $U1)/$(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id=$U1")"
check "registre du joueur A intact apres tout cela" CLEAN "$($LCLI verify $U1)"

# --- D. Recharge de la batterie hors panne : 10 UP.min par minute en veille, 2 en marche
U4=$(mkuser zz_test_d4); fill $U4; setup_ext $U4
open_pause $U4 600
sql "UPDATE stations SET battery=600, battery_at=UTC_TIMESTAMP() - INTERVAL 330 SECOND WHERE user_id=$U4"
R=$($SCLI state $U4)
check "recharge, extracteur en veille depuis 10 min, 5 minutes entieres : 600 + 5 x 10 = 650" "650/true" "$(fld "$R" stored)/$(flg "$R" paused)"
U5=$(mkuser zz_test_d5); setup_ext $U5
sql "UPDATE stations SET battery=600, battery_at=UTC_TIMESTAMP() - INTERVAL 330 SECOND WHERE user_id=$U5"
R=$($SCLI state $U5)
check "meme situation, extracteur en marche (stock non plein) : 600 + 5 x 2 = 610" "610/false" "$(fld "$R" stored)/$(flg "$R" paused)"

# --- E. Panne de 180 min, extracteur en veille depuis le debut de la panne : la batterie ne perd que 10 UP.min par pas
U6=$(mkuser zz_test_e6); fill $U6; setup_ext $U6
fault_row $U6 5715 180 600
sql "INSERT INTO station_pauses (user_id, paused_from) SELECT $U6, fault_from FROM station_faults WHERE user_id=$U6"
N0=$(ent $U6)
R=$($SCLI state $U6)
check "panne en cours, reacteur a 15 UP, veille : batterie 510 (600 - 9 pas x 10), 28 %" "true/15/510/28" "$(flg "$R" ongoing)/$(fld "$R" production)/$(fld "$R" stored)/$(fld "$R" percent)"
check "panne + veille : demande 16, marge -1, eclairage alimente, rien de deleste" "16/-1/true/false" "$(fld "$R" demand)/$(fld "$R" margin)/$(flg "$R" lighting)/$(flg "$R" shed)"
check "panne + veille : aucun metal ne bouge (stock plein)" "200/$N0" "$(wal $U6)/$(ent $U6)"
# Contraste : la MEME panne sans veille (stock non plein) a epuise la batterie et deleste l'extracteur
U7=$(mkuser zz_test_e7); setup_ext $U7
fault_row $U7 5715 180 600
R=$($SCLI state $U7)
check "contraste : meme panne sans veille : batterie 60, extracteur deleste, eclairage coupe, demande 13" "60/true/false/13" "$(fld "$R" stored)/$(flg "$R" shed)/$(flg "$R" lighting)/$(fld "$R" demand)"

# --- F. Veille qui se termine en pleine panne : l'extracteur reconsomme et la batterie se vide de nouveau
U8=$(mkuser zz_test_f8); fill $U8; setup_ext $U8
$LCLI apply $U8 -50 extraction "test-spend-f8-0001" >/dev/null
fault_row $U8 5715 180 600
sql "INSERT INTO station_pauses (user_id, paused_from, paused_until) SELECT $U8, fault_from, DATE_ADD(fault_from, INTERVAL 3000 SECOND) FROM station_faults WHERE user_id=$U8"
R=$($SCLI state $U8)
check "veille de 0 a 50 min puis reprise : batterie 150 (8 %), extracteur consomme de nouveau, demande 25, marge -10" "150/8/25/-10" "$(fld "$R" stored)/$(fld "$R" percent)/$(fld "$R" demand)/$(fld "$R" margin)"
check "veille terminee : pas de veille en cours, extracteur alimente (non deleste), eclairage coupe" "false/false/false" "$(flg "$R" paused)/$(flg "$R" shed)/$(flg "$R" lighting)"
check "aucune periode ouverte (stock a 150, non plein)" 0 "$(open_n $U8)"

# --- G. Un ajustement du personnel qui libere de la place referme la veille tout de suite
U9=$(mkuser zz_test_g9); fill $U9; setup_ext $U9
open_pause $U9 600
sql "INSERT INTO hq_adjustments (user_id, delta, reason, requested_by, status, expires_at, decided_by, decided_at)
     VALUES ($U9, -30, 'zz-test-debit-veille', $HQ1, 'approved', UTC_TIMESTAMP() + INTERVAL 1 DAY, $HQ2, UTC_TIMESTAMP())"
ADJ=$(sql "SELECT id FROM hq_adjustments WHERE reason='zz-test-debit-veille'")
wait_quiet
OUT=$(cron_run)
ST=""; for i in $(seq 1 14); do ST=$(sql "SELECT status FROM hq_adjustments WHERE id=$ADJ"); [ "$ST" = applied ] && break; sleep 5; done
check "ajustement de -30 sur un stock plein : applique" "applied/170" "$ST/$(wal $U9)"
check "la veille s'est refermee des l'application (sans attendre une lecture du joueur)" "0/1" "$(open_n $U9)/$(closed_n $U9)"
R=$($SCLI state $U9)
check "le joueur voit son extracteur de nouveau en marche : demande 28" "false/28" "$(flg "$R" paused)/$(fld "$R" demand)"
check "registre du joueur G intact (ajustement signe, cle d'idempotence propre)" CLEAN "$($LCLI verify $U9)"

# --- H. Rapprochement et nettoyage
OUT=$(runuser -u vs-game -- php $V/app/cli_reconcile.php 2>&1 | head -n1)
check "rapprochement du registre : aucune anomalie (la veille ne touche pas au registre)" oui "$(yn grep -q '^OK anomalies=0' <<<"$OUT")"
check "toutes les veilles de test sont rattachees a un joueur (cle etrangere)" 0 "$(sql "SELECT COUNT(*) FROM station_pauses WHERE user_id NOT IN (SELECT id FROM users)")"

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
