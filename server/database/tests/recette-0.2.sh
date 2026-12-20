#!/bin/bash
# recette-0.2.sh - met en place, sur la production, les situations de la recette navigateur de l'Alpha 0.2 (lot 0.2-6), puis
# les efface. Liste des parcours a cocher : docs/RECETTE-NAVIGATEUR-0.2.md. A lancer en root sur web-vm-01 (« su - ») :
#
#   bash $V/database/tests/recette-0.2.sh preparer [--hq]   comptes, guildes, dons, evenement du reacteur ouvert ; --hq : un second
#                                                          compte du HQ (administrateur) pour les approbations en double validation
#   bash $V/database/tests/recette-0.2.sh etat              ou en sont les comptes et les guildes de la recette
#   bash $V/database/tests/recette-0.2.sh code              code 2FA courant du compte zz_test_rhq (si --hq)
#   bash $V/database/tests/recette-0.2.sh succession        le fondateur de « Zz Recette » est rendu absent ; le cron le remplace
#   bash $V/database/tests/recette-0.2.sh nettoyer          supprime tout ce que la recette a cree (comptes, guildes, registres)
#
# Comptes du jeu crees (tous zz_test_r*, meme mot de passe, affiche UNE fois par « preparer », range nulle part) :
#   zz_test_rf fondateur, zz_test_ro officier, zz_test_rm membre de « Zz Recette » ; zz_test_rs seul dans « Zz Recette Solo ».
# Le metal vient de l'extraction (aucun ajustement : le rapprochement de 03:00 UTC ne signale rien si la recette dure la nuit).
# Seul ecart aux regles, sur la guilde de test uniquement : l'objectif de l'evenement est ramene au stock + 10, pour voir
# l'installation sans attendre trois jours de dons (l'objectif normal, 300 + 100 par membre, depasse les dons possibles en 24 h).
# Les reglages du jeu ne sont JAMAIS modifies par ce script. Attention : run-all.sh et les tests suppriment aussi les comptes
# zz_test_* : ne pas les lancer pendant la recette.
set -u
export PATH="/usr/local/sbin:/usr/sbin:/sbin:$PATH"
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
SCLI="php $V/database/tests/station-cli.php"
LCLI="php $V/database/tests/ledger-cli.php"
GCLI="runuser -u vs-game -- php $V/database/tests/guild-cli.php"
HELP="runuser -u vs-hq -- php $V/database/tests/hq-test-helper.php"
STATE=/root/void-db/recette-0.2.state
die() { echo "ARRET : $*" >&2; exit 1; }
sql() { $M -N -e "SET time_zone = '+00:00'; $1"; }
[ "$(id -u)" = 0 ] || die "a lancer en root"
command -v runuser >/dev/null || die "runuser introuvable : ouvrez le shell root avec \"su -\""
[ "$(php $V/database/tests/check-load.php 2>&1)" = OK ] || die "une classe ne se charge pas"
grep -q "'donate' => Station::run" $V/database/tests/guild-cli.php || die "guild-cli.php n'est pas la version 0.2-6"
[ "$(sql "SELECT COUNT(*) FROM schema_migrations WHERE version='021_guild_lifecycle'")" = 1 ] || die "migration 021 absente"
mkdir -p /root/void-db && chmod 700 /root/void-db

R_USERS="SELECT id FROM users WHERE username LIKE 'zz\_test\_r%'"
R_GUILDS="SELECT id FROM guilds WHERE created_by IN ($R_USERS)"
uid() { sql "SELECT id FROM users WHERE username='$1'"; }
gid_of() { sql "SELECT IFNULL((SELECT guild_id FROM guild_members WHERE user_id=$1), 0)"; }
tun() { sql "SELECT int_value FROM game_tunables WHERE name='$1'"; }
did() { printf 'recette-%s-%010d' "$1" "$2"; }

fill() { # remplit le stock du joueur par l'extraction (extracteur lance il y a 3 h, puis inscription)
  # Point de depart different a chaque appel : la cle de l'inscription (« ext:<joueur>:<debut> ») ne doit jamais se repeter
  local k; k=$(sql "SELECT COUNT(*) FROM ledger_entries WHERE user_id=$1 AND reason='extraction'")
  $SCLI extract "$1" >/dev/null 2>&1
  sql "UPDATE stations SET extractor_active = 1, extractor_started_at = UTC_TIMESTAMP() - INTERVAL $((10800 + k * 7)) SECOND,
       last_extracted_at = UTC_TIMESTAMP() - INTERVAL $((10800 + k * 7)) SECOND WHERE user_id=$1"
  $SCLI settle "$1" >/dev/null || die "inscription de l'extraction impossible pour le joueur $1"
}
mkplayer() { # pseudo -> id (compte actif, relais repare par le vrai parcours, stock rempli par l'extraction)
  sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('$1', '$1@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
  local id; id=$(uid "$1")
  $LCLI open "$id" >/dev/null || die "portefeuille de $1 impossible"
  $SCLI state "$id" >/dev/null
  $SCLI repair "$id" >/dev/null || die "reparation du relais de $1 impossible"
  sql "UPDATE stations SET repair_ready_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE user_id=$id"
  $SCLI state "$id" >/dev/null
  fill "$id"
  echo "$id"
}

purge() {
  sql "DELETE FROM hq_dissolve_requests WHERE guild_id IN ($R_GUILDS) OR requested_by IN (SELECT id FROM hq_staff WHERE username='zz_test_rhq');
       DELETE FROM hq_tunable_requests WHERE requested_by IN (SELECT id FROM hq_staff WHERE username='zz_test_rhq');
       DELETE FROM hq_staff WHERE username='zz_test_rhq';
       DELETE FROM guild_unlocks WHERE guild_id IN ($R_GUILDS);
       DELETE FROM guild_event_analyses WHERE event_id IN (SELECT id FROM guild_events WHERE guild_id IN ($R_GUILDS)) OR user_id IN ($R_USERS);
       DELETE FROM guild_events WHERE guild_id IN ($R_GUILDS);
       DELETE FROM guild_ledger_entries WHERE guild_id IN ($R_GUILDS);
       DELETE FROM guild_wallets WHERE guild_id IN ($R_GUILDS);
       DELETE FROM guild_log WHERE guild_id IN ($R_GUILDS);
       DELETE FROM guild_requests WHERE guild_id IN ($R_GUILDS) OR user_id IN ($R_USERS);
       DELETE FROM guild_members WHERE guild_id IN ($R_GUILDS) OR user_id IN ($R_USERS);
       DELETE FROM guilds WHERE created_by IN ($R_USERS);
       DELETE FROM notifications WHERE user_id IN ($R_USERS);
       DELETE FROM game_events WHERE user_id IN ($R_USERS);
       DELETE FROM ledger_entries WHERE user_id IN ($R_USERS);
       DELETE FROM wallets WHERE user_id IN ($R_USERS);
       DELETE FROM station_pauses WHERE user_id IN ($R_USERS);
       DELETE FROM station_events WHERE user_id IN ($R_USERS);
       DELETE FROM stations WHERE user_id IN ($R_USERS);
       DELETE FROM users WHERE username LIKE 'zz\_test\_r%';"
}

cmd_preparer() {
  local with_hq=${1:-}
  [ "$(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_r%'")" = 0 ] || die "une recette est deja en place (« etat », ou « nettoyer » d'abord)"
  local cost cap shd rage pw f o m s ga gs ev stock
  cost=$(tun guild_create_cost); cap=$(tun guild_donation_daily_cap); shd=$(tun guild_share_min_days); rage=$(tun guild_reactor_min_age_days)
  [ "$cost" -le 190 ] 2>/dev/null || die "cout de creation d'une guilde illisible ou > 190 ($cost)"
  [ "$cap" -ge 60 ] 2>/dev/null || die "plafond de dons < 60 ($cap)"
  pw="Recette-$(openssl rand -hex 6)-$(openssl rand -hex 6)"
  HASH=$(php -r 'echo password_hash($argv[1], PASSWORD_ARGON2ID);' "$pw")
  echo "Creation des comptes (une minute environ)..."
  f=$(mkplayer zz_test_rf); o=$(mkplayer zz_test_ro); m=$(mkplayer zz_test_rm); s=$(mkplayer zz_test_rs)
  $GCLI create "$f" "Zz Recette" open >/dev/null || die "creation de « Zz Recette » impossible"
  ga=$(gid_of "$f"); fill "$f"
  $GCLI join "$o" "$ga" >/dev/null && $GCLI join "$m" "$ga" >/dev/null || die "entree dans « Zz Recette » impossible"
  $GCLI role "$f" "$o" officer >/dev/null || die "nomination de l'officier impossible"
  $GCLI create "$s" "Zz Recette Solo" open >/dev/null || die "creation de « Zz Recette Solo » impossible"
  gs=$(gid_of "$s"); fill "$s"
  # Anciennete : guilde de plus de $rage jours (evenement), membres de plus de $shd jours (part a la dissolution)
  sql "UPDATE guilds SET created_at = UTC_TIMESTAMP() - INTERVAL $((rage + 2)) DAY WHERE id IN ($ga, $gs);
       UPDATE guild_members SET joined_at = UTC_TIMESTAMP() - INTERVAL $((shd + 2)) DAY WHERE guild_id IN ($ga, $gs)"
  for u in "$f" "$o" "$m"; do $GCLI donate "$u" 50 "$(did "$u" 1)" >/dev/null || die "don de preparation impossible ($u)"; done
  $GCLI donate "$s" 30 "$(did "$s" 1)" >/dev/null || die "don de preparation impossible ($s)"
  ev=$($GCLI event_open "$ga" | sed -n 's/^OK \([0-9][0-9]*\)$/\1/p')
  [ -n "$ev" ] || die "l'evenement du reacteur ne s'est pas ouvert pour « Zz Recette »"
  stock=$(sql "SELECT metal FROM guild_wallets WHERE guild_id=$ga")
  sql "UPDATE guild_events SET metal_target = $((stock + 10)) WHERE id = $ev AND guild_id = $ga"
  $GCLI analyze "$o" >/dev/null && $GCLI analyze "$m" >/dev/null || die "analyses de preparation impossibles"
  # Presence : les comptes ont « joue » (dons, analyses) ; le jeu ne la note qu'aux requetes du navigateur, pas aux outils
  sql "UPDATE users SET last_seen_at = UTC_TIMESTAMP(), last_login_at = UTC_TIMESTAMP() WHERE username LIKE 'zz\_test\_r%'"
  if [ "$with_hq" = --hq ]; then
    local hpw; hpw="Recette-HQ-$(openssl rand -hex 8)-$(openssl rand -hex 4)"
    $HELP create zz_test_rhq admin "$hpw" 1 >/dev/null || die "creation du compte zz_test_rhq impossible"
  fi
  {
    echo "PREPARE=$(date -u '+%Y-%m-%d %H:%M') UTC"
    for t in guild_create_cost guild_donation_daily_cap guild_reactor_base guild_reactor_step guild_share_min_days guild_succession_days; do echo "$t=$(tun $t)"; done
  } > "$STATE"; chmod 600 "$STATE"
  echo
  echo "=== RECETTE PRETE"
  echo "  Jeu (https://voidstation.shendow.fr), mot de passe commun : $pw"
  echo "    zz_test_rf : fondateur de « Zz Recette » ($ga) ; zz_test_ro : officier ; zz_test_rm : membre ; zz_test_rs : seul dans « Zz Recette Solo » ($gs)"
  echo "    Evenement du reacteur $ev ouvert : 2 analyses sur 3 faites (officier, membre) ; objectif $((stock + 10)) metal, stock $stock :"
  echo "    il manque l'analyse du fondateur et un don de 10 au moins."
  if [ "$with_hq" = --hq ]; then
    echo "  HQ (https://hq-voidstation.shendow.fr) : second compte zz_test_rhq (administrateur), mot de passe : $hpw"
    echo "    code 2FA du moment : bash $V/database/tests/recette-0.2.sh code"
  fi
  echo "  Notez ces mots de passe le temps de la recette seulement : « nettoyer » supprime les comptes."
  echo "  Parcours a cocher : docs/RECETTE-NAVIGATEUR-0.2.md"
}

cmd_etat() {
  [ "$(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_r%'")" -gt 0 ] || { echo "Aucune recette en place."; return 0; }
  echo "--- Comptes"
  sql "SELECT u.username, IFNULL(w.metal, '-'), IFNULL(g.name, '(aucune guilde)'), IFNULL(gm.role, '-'), IFNULL(DATE_FORMAT(u.last_seen_at, '%d/%m %H:%i'), '-')
       FROM users u LEFT JOIN wallets w ON w.user_id = u.id LEFT JOIN guild_members gm ON gm.user_id = u.id LEFT JOIN guilds g ON g.id = gm.guild_id
       WHERE u.username LIKE 'zz\_test\_r%' ORDER BY u.username" | awk -F'\t' '{printf "  %-12s metal %-4s %-18s %-8s vu %s\n", $1, $2, $3, $4, $5}'
  echo "--- Guildes"
  sql "SELECT g.id, g.name, g.status, IFNULL(gw.metal, 0), IFNULL(CONCAT(g.emblem_symbol, ':', g.emblem_color), '-'),
         (SELECT COUNT(*) FROM guild_members x WHERE x.guild_id = g.id)
       FROM guilds g LEFT JOIN guild_wallets gw ON gw.guild_id = g.id WHERE g.created_by IN ($R_USERS) ORDER BY g.id" \
    | awk -F'\t' '{printf "  %-4s %-18s %-10s stock %-5s embleme %-6s membres %s\n", $1, $2, $3, $4, $5, $6}'
  echo "--- Evenements du reacteur"
  sql "SELECT e.id, g.name, e.status, e.metal_target, (SELECT COUNT(*) FROM guild_event_analyses a WHERE a.event_id = e.id), e.analyses_target
       FROM guild_events e JOIN guilds g ON g.id = e.guild_id WHERE e.guild_id IN ($R_GUILDS) ORDER BY e.id" \
    | awk -F'\t' '{printf "  %-4s %-18s %-10s objectif %s, analyses %s/%s\n", $1, $2, $3, $4, $5, $6}'
  echo "--- Notifications non lues"
  sql "SELECT u.username, n.kind, COUNT(*) FROM notifications n JOIN users u ON u.id = n.user_id
       WHERE u.username LIKE 'zz\_test\_r%' AND n.read_at IS NULL GROUP BY u.username, n.kind ORDER BY u.username, n.kind" \
    | awk -F'\t' '{printf "  %-12s %-26s %s\n", $1, $2, $3}'
  echo "--- Demandes du HQ en attente (reglages, dissolutions)"
  sql "SELECT 'reglage', name, CONCAT(old_value, ' -> ', new_value), status FROM hq_tunable_requests WHERE status = 'pending'
       UNION ALL SELECT 'dissolution', CAST(guild_id AS CHAR), '', status FROM hq_dissolve_requests WHERE status = 'pending'" 2>/dev/null \
    | awk -F'\t' '{printf "  %-12s %-28s %-14s %s\n", $1, $2, $3, $4}'
  if [ -f "$STATE" ]; then
    echo "--- Reglages : valeur au debut de la recette -> maintenant"
    grep -v '^PREPARE=' "$STATE" | while IFS='=' read -r k v; do
      now=$(tun "$k"); printf '  %-28s %s -> %s%s\n' "$k" "$v" "$now" "$( [ "$v" = "$now" ] || echo '   (CHANGE : a remettre par le HQ)')"
    done
  fi
}

cmd_code() {
  [ "$(sql "SELECT COUNT(*) FROM hq_staff WHERE username='zz_test_rhq'")" = 1 ] || die "pas de compte zz_test_rhq (preparer --hq)"
  echo "Code 2FA de zz_test_rhq (valable une trentaine de secondes) : $($HELP code zz_test_rhq 0)"
}

cmd_succession() {
  local f ga days
  f=$(uid zz_test_rf); [ -n "$f" ] || die "pas de recette en place"
  ga=$(gid_of "$f"); [ "$ga" != 0 ] || die "zz_test_rf n'est plus dans « Zz Recette »"
  days=$(tun guild_succession_days)
  sql "UPDATE users SET last_seen_at = UTC_TIMESTAMP() - INTERVAL $((days + 1)) DAY, last_login_at = UTC_TIMESTAMP() - INTERVAL $((days + 1)) DAY WHERE id=$f"
  # Le successeur doit etre present (vu dans le delai) : l'officier l'est s'il a joue depuis moins de $days jours
  sql "UPDATE users SET last_seen_at = GREATEST(IFNULL(last_seen_at, '1970-01-01'), UTC_TIMESTAMP() - INTERVAL 1 HOUR) WHERE username = 'zz_test_ro'"
  echo "zz_test_rf rendu absent depuis $((days + 1)) jours (deconnectez-le du navigateur avant : une page ouverte le marquerait de nouveau present)."
  echo "Passage du cron (succession) : $($GCLI succeed_due)"
  sql "SELECT u.username, gm.role FROM guild_members gm JOIN users u ON u.id = gm.user_id WHERE gm.guild_id=$ga ORDER BY gm.role" | awk -F'\t' '{printf "  %-12s %s\n", $1, $2}'
}

case "${1:-}" in
  preparer) cmd_preparer "${2:-}" ;;
  etat) cmd_etat ;;
  code) cmd_code ;;
  succession) cmd_succession ;;
  nettoyer)
    purge
    echo "=== RECETTE NETTOYEE : comptes zz_test_r* $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_r%'"), compte HQ zz_test_rhq $(sql "SELECT COUNT(*) FROM hq_staff WHERE username='zz_test_rhq'")"
    if [ -f "$STATE" ]; then
      grep -v '^PREPARE=' "$STATE" | while IFS='=' read -r k v; do now=$(tun "$k"); [ "$v" = "$now" ] || echo "  A REMETTRE par le HQ (Reglages) : $k vaut $now, $v au debut de la recette"; done
      rm -f "$STATE"
    fi
    echo "  Les entrees du journal d'audit du HQ restent (ajout seul) : c'est voulu." ;;
  *) sed -n '2,20p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
