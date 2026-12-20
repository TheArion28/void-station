#!/bin/bash
# livrer.sh - livre un lot de bout en bout, en une commande (root, web-vm-01, shell ouvert avec « su - »).
#
#   bash /var/www/voidstation.shendow.fr/bin/livrer.sh NOM              (ex. : livrer.sh 0.2-8)
#   bash /var/www/voidstation.shendow.fr/bin/livrer.sh NOM --plan       (montre les etapes prevues, ne change rien)
#
# Le paquet est lu dans /home/admddurand/lot/ : lot-NOM.tar et lot-NOM.sha256 (produits par tools/lot.mjs sur le poste).
# Etapes, chacune s'arrete net au premier echec (« === LIVRAISON ARRETEE a l'etape N » et la sortie de l'etape) :
#   0. controles : root, PATH de « su - », paquet present, /root/.void-infra.env (DB_SSH, WEB_VM1, WEB_VM2, VM2_SSH),
#      web-vm-02 joignable par ssh sans mot de passe ;
#   1. SI le lot contient des migrations ou des droits (« base d'abord ») : deploy-lot.sh --base, migrate.sh, apply-grants.sh
#      pour chaque fichier de droits du lot (hors *_revoke.sql ; le mot de passe root du serveur MariaDB est demande ici si
#      la cle ssh n'est pas installee), puis les tests des droits du lot (profils game et hq) ;
#   2. deploy-lot.sh --dry-run, puis deploy-lot.sh (le code) ;
#   3. run-all.sh (toutes les suites ; test-14 seulement sur demande, comme avant) ;
#   4. empreintes de chaque fichier du lot sur web-vm-01 ET web-vm-02 (lsyncd : jusqu'a 2 min d'attente), comparees au paquet.
# Fin : « === LIVRAISON VERTE : lot NOM » seulement si TOUT est passe. Journal complet : /root/void-db/livrer-NOM-DATE.txt.
# Retour arriere : la ligne « Retour arriere si besoin » de deploy-lot.sh (code) ; pour la base, le fichier *_revoke.sql du lot
# PUIS le DOWN de la migration (en commentaire a la fin du fichier de migration). Rien n'est annule automatiquement.
#
# Premiere utilisation (le lot 0.2-7 apporte ce script) : il se lance depuis le paquet, apres controle de son empreinte ; voir la
# procedure du lot 0.2-7.
set -u -o pipefail
export PATH="/usr/local/sbin:/usr/sbin:/sbin:$PATH"
V=${VOID_ROOT:-/var/www/voidstation.shendow.fr}
LOTDIR=${VOID_LOTDIR:-/home/admddurand/lot}
INFRA=${VOID_INFRA_ENV:-/root/.void-infra.env}
NAME=${1:-}; MODE=${2:-}
die() { echo "ARRET : $*" >&2; exit 1; }
[[ "$NAME" =~ ^[A-Za-z0-9._-]{1,40}$ ]] || die "usage : livrer.sh NOM [--plan]"
case "$MODE" in ''|--plan) ;; *) die "option inconnue : $MODE" ;; esac
[ "$(id -u)" = 0 ] || die "a lancer en root"
command -v runuser >/dev/null || die "runuser introuvable : ouvrez le shell root avec « su - »"
TAR=$LOTDIR/lot-$NAME.tar; SUMS=$LOTDIR/lot-$NAME.sha256
[ -f "$TAR" ] && [ -f "$SUMS" ] || die "paquet introuvable : $TAR et $SUMS (envoyes en mode BINAIRE)"
[ -f "$V/bin/deploy-lot.sh" ] || die "$V/bin/deploy-lot.sh absent"
[ -r "$INFRA" ] || die "$INFRA absent (modele : docs/infra.env.example)"
perm=$(stat -c %a "$INFRA"); case "$perm" in 600|400) ;; *) die "droits de $INFRA : $perm (600 attendu)" ;; esac
# shellcheck disable=SC1090
. "$INFRA"
[ -n "${VM2_SSH:-}" ] || die "VM2_SSH absent de $INFRA : ajoutez la ligne  VM2_SSH=root@<adresse de web-vm-02>  (puis relancez)"
[[ "$VM2_SSH" =~ ^[A-Za-z0-9._@-]+$ ]] || die "VM2_SSH contient un caractere interdit"

mkdir -p /root/void-db && chmod 700 /root/void-db
LOG=/root/void-db/livrer-$NAME-$(date -u +%Y%m%d-%H%M%S).txt
W=$(mktemp -d /root/void-db/livrer.XXXXXX); trap 'rm -rf "$W"' EXIT
sed 's/\r$//' "$SUMS" > "$W/sums"
mapfile -t FILES < <(awk '{print $2}' "$W/sums")
[ "${#FILES[@]}" -gt 0 ] || die "fichier d'empreintes vide"
BASE=$(grep -c -E ' server/database/(migrations|grants)/[^/]+\.sql$' "$W/sums")
mapfile -t GRANTS < <(awk '{print $2}' "$W/sums" | grep -E '^server/database/grants/[^/]+\.sql$' | grep -v '_revoke\.sql$' | sort)
mapfile -t GTESTS < <(awk '{print $2}' "$W/sums" | grep -E '^server/database/tests/test-grants-[^/]+\.php$' | sort)

STEP=0
step() { STEP=$((STEP + 1)); echo; echo "=== [$STEP] $*" | tee -a "$LOG"; }
run() { # commande... : sortie dans le journal ET a l'ecran ; arret net si elle echoue
  "$@" 2>&1 | tee -a "$LOG"
  local rc=${PIPESTATUS[0]}
  [ "$rc" -eq 0 ] || { echo "=== LIVRAISON ARRETEE a l'etape $STEP (code $rc). Journal : $LOG"; exit 1; }
}

echo "=== Lot $NAME : ${#FILES[@]} fichier(s) ; base d'abord : $([ "$BASE" -gt 0 ] && echo "oui ($BASE fichier(s) de migration ou de droits)" || echo non)" | tee "$LOG"
if [ "$MODE" = "--plan" ]; then
  [ "$BASE" -gt 0 ] && { echo "1. deploy-lot.sh --base ; migrate.sh"; for g in "${GRANTS[@]}"; do echo "   apply-grants.sh ${g#server/}"; done
                          for t in "${GTESTS[@]}"; do echo "   php ${t#server/} game|hq"; done; }
  echo "2. deploy-lot.sh --dry-run ; deploy-lot.sh"
  echo "3. run-all.sh"
  echo "4. empreintes web-vm-01 et web-vm-02 ($VM2_SSH)"
  exit 0
fi

step "controles"
run ssh -o BatchMode=yes -o ConnectTimeout=10 "$VM2_SSH" true
echo "OK     web-vm-02 joignable ($VM2_SSH)" | tee -a "$LOG"

if [ "$BASE" -gt 0 ]; then
  step "base d'abord : migrations, droits, tests des droits"
  run bash "$V/bin/deploy-lot.sh" "$TAR" "$SUMS" --base
  run bash "$V/bin/migrate.sh"
  for g in "${GRANTS[@]}"; do run bash "$V/bin/apply-grants.sh" "$V/${g#server/}"; done
  for t in "${GTESTS[@]}"; do
    for p in game hq; do
      run php "$V/${t#server/}" "$p"
    done
  done
fi

step "code : controle a blanc, puis installation"
run bash "$V/bin/deploy-lot.sh" "$TAR" "$SUMS" --dry-run
run bash "$V/bin/deploy-lot.sh" "$TAR" "$SUMS"

step "toutes les suites (run-all)"
run bash <(sed 's/\r$//' "$V/database/tests/run-all.sh")

step "empreintes web-vm-01 et web-vm-02"
# Chemins relatifs a l'installation ; empreintes attendues = celles du paquet
awk '{print $1"  "substr($2, 8)}' "$W/sums" > "$W/expect"
LIST=$(awk '{print $2}' "$W/expect" | tr '\n' ' ')
run bash -c "cd '$V' && sha256sum -c --quiet '$W/expect'"
echo "OK     web-vm-01 : ${#FILES[@]} fichier(s) conformes au paquet" | tee -a "$LOG"
ok2=0
for i in $(seq 1 12); do
  ssh -o BatchMode=yes "$VM2_SSH" "cd '$V' && sha256sum $LIST" > "$W/vm2" 2>/dev/null
  if diff -q <(sort -k2 "$W/expect") <(sort -k2 "$W/vm2") >/dev/null; then ok2=1; break; fi
  sleep 10
done
if [ "$ok2" -ne 1 ]; then
  echo "ECHEC  web-vm-02 : empreintes differentes apres 2 min (lsyncd ?). Differences :" | tee -a "$LOG"
  diff <(sort -k2 "$W/expect") <(sort -k2 "$W/vm2") | head -n 20 | sed -E 's/([0-9a-f]{16})[0-9a-f]{48}/\1/' | tee -a "$LOG"
  echo "=== LIVRAISON ARRETEE a l'etape $STEP. Journal : $LOG"; exit 1
fi
echo "OK     web-vm-02 : ${#FILES[@]} fichier(s) identiques" | tee -a "$LOG"

echo | tee -a "$LOG"
echo "=== LIVRAISON VERTE : lot $NAME (${#FILES[@]} fichier(s), base $([ "$BASE" -gt 0 ] && echo incluse || echo "sans objet"), run-all vert, VM1 = VM2 = paquet)" | tee -a "$LOG"
echo "Journal : $LOG"
