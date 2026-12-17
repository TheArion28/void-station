#!/bin/bash
# deploy-lot.sh - installe un lot prepare par tools/preparer-lot.mjs, en une commande (root, web-vm-01).
#
#   deploy-lot.sh /home/admddurand/lot/lot-NOM.tar /home/admddurand/lot/lot-NOM.sha256 [--dry-run | --base]
#
# --base : verifie TOUTE l'archive, mais n'installe que les migrations, les droits et les tests des droits. C'est l'etape
#          « base d'abord » : migrate.sh et apply-grants.sh lisent ces fichiers. Le code s'installe ensuite, sans option.
#
# Etapes, chacune s'arrete net en cas d'echec (rien n'est installe tant que tout n'est pas verifie) :
#   1. extraction dans un dossier temporaire, controle des empreintes (sha256) de CHAQUE fichier ;
#   2. compilation de chaque fichier PHP (php -l) et syntaxe de chaque script shell (bash -n) ;
#   3. sauvegarde des fichiers remplaces (/root/void-db/avant-NOM-DATE.tar) et liste des fichiers nouveaux ;
#   4. installation DANS L'ORDRE du fichier d'empreintes (migrations, droits, nouveaux, modifies, front, index.html en dernier),
#      avec les droits du serveur : bin/ root:voidstation 750 ; public/ et public-hq/ admddurand:www-data 644 ;
#      le reste admddurand:voidstation 640 ; dossiers crees au besoin (2750, ou 755 sous public/) ;
#   5. check-load.php, puis comparaison des empreintes INSTALLEES avec celles attendues.
# La base (migrate.sh, apply-grants.sh) reste une etape separee, a faire AVANT le code.
set -u -o pipefail
export PATH="/usr/local/sbin:/usr/sbin:/sbin:$PATH"
V=${VOID_ROOT:-/var/www/voidstation.shendow.fr}
OWNER=${VOID_OWNER:-admddurand}
die() { echo "ARRET : $*" >&2; exit 1; }

TAR=${1:-}; SUMS=${2:-}; MODE=${3:-}
[ -n "$TAR" ] && [ -n "$SUMS" ] || die "usage : deploy-lot.sh LOT.tar LOT.sha256 [--dry-run | --base]"
case "$MODE" in ''|--dry-run|--base) ;; *) die "option inconnue : $MODE" ;; esac
[ "$(id -u)" = 0 ] || die "a lancer en root"
[ -f "$TAR" ] || die "archive introuvable : $TAR"
[ -f "$SUMS" ] || die "fichier d'empreintes introuvable : $SUMS"
[ -d "$V/app" ] && [ -d "$V/hq" ] || die "$V ne ressemble pas a l'installation de VOID STATION"
NAME=$(basename "$TAR" .tar); NAME=${NAME#lot-}
[[ "$NAME" =~ ^[A-Za-z0-9._-]{1,40}$ ]] || die "nom de lot invalide : $NAME"
STAMP=$(date -u +%Y%m%d-%H%M%S)

mkdir -p /root/void-db && chmod 700 /root/void-db
W=$(mktemp -d /root/void-db/lot.XXXXXX)
trap 'rm -rf "$W"' EXIT
sed 's/\r$//' "$SUMS" > "$W/sums"
mapfile -t FILES < <(awk '{print $2}' "$W/sums")
[ "${#FILES[@]}" -gt 0 ] || die "fichier d'empreintes vide"
for f in "${FILES[@]}"; do
  [[ "$f" =~ ^server/[A-Za-z0-9._/-]+$ ]] && [[ "$f" != *..* ]] || die "chemin refuse dans les empreintes : $f"
done

# 1. Extraction et empreintes
mkdir "$W/x" && tar -xf "$TAR" -C "$W/x" || die "extraction impossible"
n=$(find "$W/x" -type f | wc -l)
[ "$n" -eq "${#FILES[@]}" ] || die "l'archive contient $n fichier(s), les empreintes en listent ${#FILES[@]}"
(cd "$W/x" && sha256sum -c --quiet "$W/sums") || die "empreinte(s) differente(s) : archive alteree ou incomplete"
echo "OK     empreintes : ${#FILES[@]} fichier(s) conformes"

# 2. Compilation
bad=0
for f in "${FILES[@]}"; do
  case "$f" in
    *.php) php -l "$W/x/$f" >/dev/null 2>&1 || { echo "ERREUR $f ne compile pas"; bad=1; } ;;
    *.sh)  bash -n "$W/x/$f" 2>/dev/null || { echo "ERREUR $f : syntaxe shell invalide"; bad=1; } ;;
  esac
done
[ "$bad" = 0 ] || die "code invalide : rien n'a ete installe"
echo "OK     compilation : aucun fichier PHP ni script en erreur"
if [ "$MODE" = "--base" ]; then
  # Pas les autres outils de test (check-load.php, par exemple, peut deja citer des classes du code a venir)
  BASE_RE='^server/database/(migrations/[^/]+\.sql|grants/[^/]+\.sql|tests/test-grants-[^/]+\.php)$'
  mapfile -t FILES < <(printf '%s\n' "${FILES[@]}" | grep -E "$BASE_RE")
  [ "${#FILES[@]}" -gt 0 ] || die "--base : aucune migration, aucun droit ni test des droits dans ce lot"
  # ENVIRON et non « awk -v » : -v interprete les barres obliques inverses (« \. » deviendrait « . », filtre trop large)
  BASE_RE="$BASE_RE" awk '$2 ~ ENVIRON["BASE_RE"]' "$W/sums" > "$W/sums.base"; mv "$W/sums.base" "$W/sums"
  NAME="$NAME-base"
  echo "OK     --base : seuls ${#FILES[@]} fichier(s) (migrations, droits, tests des droits) seront installes"
fi

perm_of() { # chemin relatif a $V -> proprietaire:groupe mode
  case "$1" in
    bin/*) echo "root:voidstation 750" ;;
    public/*|public-hq/*) echo "$OWNER:www-data 644" ;;
    *) echo "$OWNER:voidstation 640" ;;
  esac
}

# 3. Sauvegarde de ce qui sera remplace, liste de ce qui sera nouveau
: > "$W/old"; : > "$W/new"
for f in "${FILES[@]}"; do
  rel=${f#server/}
  if [ -f "$V/$rel" ]; then echo "$rel" >> "$W/old"; else echo "$rel" >> "$W/new"; fi
done
echo "OK     a remplacer : $(wc -l < "$W/old") ; nouveaux : $(wc -l < "$W/new")"
if [ "$MODE" = "--dry-run" ]; then
  echo "=== DRY-RUN : tout est verifie, rien n'a ete sauvegarde ni installe. Ordre prevu :"
  for f in "${FILES[@]}"; do rel=${f#server/}; printf '  %-60s %s\n' "$rel" "$(perm_of "$rel")"; done
  exit 0
fi
BK=/root/void-db/avant-$NAME-$STAMP.tar; NEWLIST=/root/void-db/nouveaux-$NAME-$STAMP.txt
if [ -s "$W/old" ]; then
  tar -cf "$BK" -C "$V" -T "$W/old" || die "sauvegarde impossible : rien n'a ete installe"
else
  tar -cf "$BK" -T /dev/null
fi
cp "$W/new" "$NEWLIST"; chmod 600 "$BK" "$NEWLIST"
[ "$(tar -tf "$BK" | wc -l)" -eq "$(wc -l < "$W/old")" ] || die "sauvegarde incomplete : rien n'a ete installe"
echo "OK     sauvegarde : $BK ($(wc -l < "$W/old") fichier(s))"

# 4. Installation dans l'ordre
fail=0
for f in "${FILES[@]}"; do
  rel=${f#server/}; dir=$(dirname "$rel")
  read -r og mode <<<"$(perm_of "$rel")"
  if [ ! -d "$V/$dir" ]; then
    case "$rel" in public/*|public-hq/*) install -d -o "$OWNER" -g www-data -m 755 "$V/$dir" ;; *) install -d -o "$OWNER" -g voidstation -m 2750 "$V/$dir" ;; esac
  fi
  install -o "${og%%:*}" -g "${og##*:}" -m "$mode" "$W/x/$f" "$V/$rel" || { echo "ECHEC  installation de $rel"; fail=1; }
done
[ "$fail" = 0 ] || die "installation incomplete : retour arriere : tar -xf $BK -C $V puis supprimer les fichiers de $NEWLIST"
echo "OK     installation : ${#FILES[@]} fichier(s)"

# 5. Controles apres installation
LOAD=$(php "$V/database/tests/check-load.php" 2>&1)
[ "$LOAD" = OK ] || echo "ECHEC  check-load : $LOAD"
(cd "$V" && sed 's# server/# #' "$W/sums" | sha256sum -c --quiet -) && SAME=1 || SAME=0
[ "$SAME" = 1 ] || echo "ECHEC  les fichiers installes ne correspondent pas aux empreintes"
if [ "$LOAD" = OK ] && [ "$SAME" = 1 ]; then
  echo "=== DEPLOYE-CONFORME : lot $NAME (${#FILES[@]} fichier(s)). web-vm-02 recoit la copie par lsyncd sous 30 s environ."
  [ "$MODE" = "--base" ] && echo "Suite : migrate.sh, apply-grants.sh et test des droits, PUIS le code : la meme commande sans --base"
else
  echo "=== ECHEC APRES INSTALLATION"
fi
echo "Retour arriere si besoin : tar -xf $BK -C $V && xargs -a $NEWLIST -I{} rm -f $V/{}"
[ "$LOAD" = OK ] && [ "$SAME" = 1 ]
