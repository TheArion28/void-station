#!/bin/bash
# apply-grants.sh - applique un fichier de droits MariaDB dont les adresses sont des MARQUEURS, sans jamais les ecrire dans Git.
#
#   apply-grants.sh FICHIER.sql [--dry-run]
#
# Le depot (public) contient des marqueurs : @WEB_VM1@ et @WEB_VM2@ (adresses de web-vm-01 et web-vm-02 vues par MariaDB).
# Les vraies valeurs vivent dans /root/.void-infra.env (root, mode 600, HORS Git ; modele : docs/infra.env.example) :
#   DB_SSH=root@<serveur MariaDB>   WEB_VM1=<adresse>   WEB_VM2=<adresse>
# Garde-fous : droits du fichier d'environnement, valeurs limitees a [A-Za-z0-9._-] (aucune injection SQL possible),
# refus s'il reste un marqueur non resolu, --dry-run pour voir le SQL rendu sans rien envoyer.
set -u
INFRA=${VOID_INFRA_ENV:-/root/.void-infra.env}
die() { echo "ERREUR : $*" >&2; exit 1; }
FILE=${1:-}; MODE=${2:-}
[ -n "$FILE" ] || die "usage : apply-grants.sh FICHIER.sql [--dry-run]"
[ -f "$FILE" ] || die "fichier introuvable : $FILE"
[ -r "$INFRA" ] || die "$INFRA absent (voir docs/infra.env.example)"
perm=$(stat -c %a "$INFRA" 2>/dev/null); case "$perm" in 600|400) ;; *) die "droits de $INFRA : $perm (600 attendu)" ;; esac
[ "$(stat -c %u "$INFRA" 2>/dev/null)" = "$(id -u)" ] || die "$INFRA doit appartenir a l'utilisateur qui lance le script (root)"
# shellcheck disable=SC1090
. "$INFRA"
for v in DB_SSH WEB_VM1 WEB_VM2; do [ -n "${!v:-}" ] || die "$v non defini dans $INFRA"; done
for v in WEB_VM1 WEB_VM2; do [[ "${!v}" =~ ^[A-Za-z0-9._-]+$ ]] || die "$v contient un caractere interdit"; done
[[ "$DB_SSH" =~ ^[A-Za-z0-9._@-]+$ ]] || die "DB_SSH contient un caractere interdit"

SQL=$(sed -e "s/@WEB_VM1@/$WEB_VM1/g" -e "s/@WEB_VM2@/$WEB_VM2/g" "$FILE")
left=$(printf '%s\n' "$SQL" | grep -Eo '@[A-Z][A-Z0-9_]*@' | sort -u | tr '\n' ' ')
[ -z "$left" ] || die "marqueur(s) non resolu(s) : $left"
n=$(printf '%s\n' "$SQL" | grep -c -E '^[[:space:]]*(GRANT|REVOKE|CREATE|ALTER|DROP|FLUSH)')
if [ "$MODE" = "--dry-run" ]; then printf '%s\n' "$SQL"; echo "-- (dry-run : $n instruction(s), rien n'a ete envoye)" >&2; exit 0; fi
printf '%s\n' "$SQL" | ssh "$DB_SSH" mariadb && echo "DROITS APPLIQUES : $n instruction(s) depuis $(basename "$FILE")"
