#!/bin/bash
# export-chaines.sh - exporte les chaines signees de VOID STATION (registre des joueurs, registre des guildes, journal d'audit du HQ)
# dans un dossier de fichiers JSON (une ligne par ecriture), pour une verification HORS LIGNE par verify-export.php.
#
#   bash export-chaines.sh DOSSIER [--tables]
#
# Sert a deux endroits (lot 0.2-6, test de restauration de la base, docs/RESTAURATION-BASE.md) :
#   - dans le conteneur RESTAURE, sans reseau (client par defaut : « mariadb », compte root du conteneur par socket) ;
#   - sur web-vm-01, pour la base de PRODUCTION (lecture seule) :
#       MYSQL_CMD="mariadb --defaults-extra-file=/root/.void-migrate.cnf" bash export-chaines.sh /root/void-restore/prod
# --tables : lance aussi CHECK TABLE sur toutes les tables de la base (a utiliser sur la copie restauree, pas en production).
# Lecture seule : uniquement des SELECT (et CHECK TABLE avec --tables). Le dossier est cree en mode 700 et ne doit pas exister.
# Contenu : identifiants, montants, empreintes, et le journal d'audit du HQ (pseudo du personnel, adresse IP, navigateur) :
# donnees personnelles du personnel, a garder sous /root et a supprimer apres la verification. Jamais dans Git.
set -u -o pipefail
OUT=${1:-}; OPT=${2:-}
DB=${VOID_DB:-voidstation}
die() { echo "ARRET : $*" >&2; exit 1; }
[ -n "$OUT" ] || die "usage : export-chaines.sh DOSSIER [--tables]"
case "$OPT" in ''|--tables) ;; *) die "option inconnue : $OPT" ;; esac
[ -e "$OUT" ] && die "$OUT existe deja (choisissez un dossier neuf)"
[[ "$DB" =~ ^[a-z_][a-z0-9_]*$ ]] || die "nom de base invalide : $DB"
read -r -a CMD <<<"${MYSQL_CMD:-mariadb}"
q() { "${CMD[@]}" -N -B --raw --default-character-set=utf8mb4 "$DB" -e "SET time_zone = '+00:00'; $1"; }
has_table() { [ "$(q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='$1'")" = 1 ]; }

q "SELECT 1" >/dev/null || die "connexion a la base $DB impossible"
has_table ledger_entries && has_table wallets || die "la base $DB n'a pas de registre (ledger_entries, wallets)"
umask 077
mkdir -p "$OUT" || die "creation de $OUT impossible"
DT="'%Y-%m-%d %H:%i:%s.%f'"   # meme forme que PDO pour un DATETIME(6) : six decimales, toujours

# Registre des joueurs et tetes de chaine
q "SELECT JSON_OBJECT('user_id', user_id, 'seq', seq, 'delta', delta, 'balance_after', balance_after, 'reason', reason,
     'ref_type', ref_type, 'ref_id', ref_id, 'idem_key', idem_key, 'actor', actor, 'actor_id', actor_id,
     'prev_hash', prev_hash, 'entry_hash', entry_hash, 'created_at', DATE_FORMAT(created_at, $DT))
   FROM ledger_entries ORDER BY user_id, seq" > "$OUT/ledger.jsonl" || die "export du registre impossible"
q "SELECT JSON_OBJECT('user_id', user_id, 'metal', metal, 'seq', seq, 'last_hash', last_hash) FROM wallets ORDER BY user_id" \
  > "$OUT/wallets.jsonl" || die "export des portefeuilles impossible"
# Comptes : seulement le numero et « compte de test ou non » (aucun pseudo, aucune adresse)
q "SELECT JSON_OBJECT('id', id, 'test', username LIKE 'zz\\_test\\_%', 'status', status) FROM users ORDER BY id" \
  > "$OUT/users.jsonl" || die "export des comptes impossible"

# Registre des guildes (migration 018 et suivantes : absent d'une sauvegarde plus ancienne)
if has_table guild_ledger_entries && has_table guild_wallets; then
  q "SELECT JSON_OBJECT('guild_id', guild_id, 'seq', seq, 'delta', delta, 'balance_after', balance_after, 'reason', reason,
       'idem_key', idem_key, 'actor_id', actor_id, 'prev_hash', prev_hash, 'entry_hash', entry_hash, 'created_at', DATE_FORMAT(created_at, $DT))
     FROM guild_ledger_entries ORDER BY guild_id, seq" > "$OUT/guild_ledger.jsonl" || die "export du registre des guildes impossible"
  q "SELECT JSON_OBJECT('guild_id', guild_id, 'metal', metal, 'seq', seq, 'last_hash', last_hash) FROM guild_wallets ORDER BY guild_id" \
    > "$OUT/guild_wallets.jsonl" || die "export des stocks de guilde impossible"
  q "SELECT JSON_OBJECT('id', g.id, 'test', IFNULL((SELECT u.username LIKE 'zz\\_test\\_%' FROM users u WHERE u.id = g.created_by), 1), 'status', g.status)
     FROM guilds g ORDER BY g.id" > "$OUT/guilds.jsonl" || die "export des guildes impossible"
fi

# Journal d'audit du HQ (l'adresse IP est binaire : exportee en hexadecimal)
if has_table hq_audit_log && has_table hq_audit_head; then
  q "SELECT JSON_OBJECT('seq', seq, 'created_at', DATE_FORMAT(created_at, $DT), 'staff_id', staff_id, 'actor', actor, 'role', role,
       'ip_hex', HEX(ip), 'ua', ua, 'request_id', request_id, 'action', action, 'target_type', target_type, 'target_id', target_id,
       'result', result, 'details', details, 'prev_hash', prev_hash, 'entry_hash', entry_hash)
     FROM hq_audit_log ORDER BY seq" > "$OUT/audit.jsonl" || die "export du journal d'audit impossible"
  q "SELECT JSON_OBJECT('id', id, 'seq', seq, 'last_hash', last_hash) FROM hq_audit_head ORDER BY id" > "$OUT/audit_head.jsonl" \
    || die "export de l'en-tete du journal d'audit impossible"
fi

# Repere : date de la base, version, migrations, derniers mouvements (ce qui dit « jusqu'a quand » va la copie)
{
  echo "base=$DB"
  echo "exporte_le=$(q "SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s')") UTC"
  echo "version=$(q "SELECT VERSION()")"
  echo "machine=$(hostname 2>/dev/null || uname -n)"
  if has_table schema_migrations; then
    echo "migrations=$(q "SELECT COUNT(*) FROM schema_migrations")"
    echo "derniere_migration=$(q "SELECT MAX(version) FROM schema_migrations")"
  fi
  echo "dernier_mouvement_registre=$(q "SELECT IFNULL(DATE_FORMAT(MAX(created_at), '%Y-%m-%d %H:%i:%s'), '-') FROM ledger_entries")"
  has_table hq_audit_log && echo "derniere_entree_audit=$(q "SELECT IFNULL(DATE_FORMAT(MAX(created_at), '%Y-%m-%d %H:%i:%s'), '-') FROM hq_audit_log")"
  echo "tables=$(q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB'")"
} > "$OUT/meta.txt"

if [ "$OPT" = --tables ]; then
  : > "$OUT/check-tables.txt"
  for t in $(q "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME"); do
    [[ "$t" =~ ^[A-Za-z0-9_]+$ ]] || continue
    q "CHECK TABLE \`$t\`" | awk -F'\t' '{print $1"\t"$3"\t"$4}' >> "$OUT/check-tables.txt"
  done
  bad=$(awk -F'\t' '$2=="status" && $3!="OK"' "$OUT/check-tables.txt" | wc -l)
  errs=$(awk -F'\t' '$2=="error"' "$OUT/check-tables.txt" | wc -l)
  echo "check_tables=$(awk -F'\t' '$2=="status"' "$OUT/check-tables.txt" | wc -l) table(s), $bad statut(s) non OK, $errs erreur(s)" >> "$OUT/meta.txt"
fi

if [ -f "$OUT/check-tables.txt" ]; then (cd "$OUT" && sha256sum ./*.jsonl ./meta.txt ./check-tables.txt > SHA256SUMS)
else (cd "$OUT" && sha256sum ./*.jsonl ./meta.txt > SHA256SUMS); fi
echo "=== EXPORT FAIT : $OUT"
sed 's/^/  /' "$OUT/meta.txt"
for f in "$OUT"/*.jsonl; do printf '  %-20s %s ligne(s)\n' "$(basename "$f")" "$(wc -l < "$f")"; done
