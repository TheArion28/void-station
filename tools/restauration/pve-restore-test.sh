#!/bin/bash
# pve-restore-test.sh - test de restauration de la base de VOID STATION a partir d'une sauvegarde vzdump, SANS toucher a la
# production : la copie est restauree sous un nouveau numero de conteneur, SANS AUCUNE interface reseau, puis verifiee et effacee.
# Lot 0.2-6. Procedure complete : docs/RESTAURATION-BASE.md. A lancer en root sur l'hote Proxmox (pve-gen8).
#
#   pve-restore-test.sh sauvegardes [CT]                 liste les sauvegardes du conteneur CT (101 par defaut), tous stockages
#   pve-restore-test.sh examiner VOLUME                   lit la configuration enregistree dans la sauvegarde : restaurable sans risque ?
#   pve-restore-test.sh restaurer VOLUME ID STOCKAGE      restaure sous ID (9000 a 9999), retire tout reseau, ne demarre rien
#   pve-restore-test.sh verifier ID                       demarre la copie (sans reseau), controle MariaDB, exporte les chaines signees
#   pve-restore-test.sh nettoyer ID                       arrete et supprime la copie (seulement un conteneur cree par ce script)
#
# Garde-fous : numero de test entre 9000 et 9999, jamais celui d'un conteneur existant ; refus si la sauvegarde contient un point de
# montage lie a un dossier de l'hote, une ligne « lxc. » brute ou un peripherique (la copie toucherait aux donnees de l'hote) ;
# reseau, script d'accroche (hookscript), demarrage automatique et protection retires AVANT tout demarrage ; « verifier » refuse de
# demarrer un conteneur qui a encore une interface reseau ; « nettoyer » ne supprime qu'un conteneur portant la marque de ce script.
# Le conteneur de production n'est jamais arrete, modifie ni redemarre : ce script ne fait que lire sa liste de sauvegardes.
set -u -o pipefail
export PATH="/usr/local/sbin:/usr/sbin:/sbin:$PATH"
MARK="VOID-RESTORE-TEST"
WORK=/root/void-restore
EXPORT_SCRIPT=$WORK/export-chaines.sh
die() { echo "ARRET : $*" >&2; exit 1; }
say() { printf '%s\n' "$*"; }

[ "$(id -u)" = 0 ] || die "a lancer en root"
command -v pct >/dev/null && command -v pvesm >/dev/null || die "pct ou pvesm introuvable : ce script se lance sur l'hote Proxmox"

valid_id() { [[ "$1" =~ ^9[0-9]{3}$ ]] || die "numero de test invalide : $1 (choisir entre 9000 et 9999)"; }
valid_vol() { [[ "$1" =~ ^[A-Za-z0-9._-]+:[A-Za-z0-9._/-]+$ ]] || die "volume de sauvegarde invalide : $1 (forme STOCKAGE:backup/vzdump-lxc-...)"; }
exists() { pct config "$1" >/dev/null 2>&1 || qm config "$1" >/dev/null 2>&1; }
is_ours() { pct config "$1" 2>/dev/null | grep -q "$MARK"; }
leftovers() { # ce qui ne doit plus exister dans la configuration d'une copie avant demarrage
  pct config "$1" | grep -E '^(net[0-9]+|hookscript|lxc\.|dev[0-9]+|onboot: 1|protection: 1)' || true
}

# Lit la configuration d'une sauvegarde et la juge. Code 0 : restaurable sans risque ; 1 : refus.
review_config() { # VOLUME
  local cfg rc=0 l
  cfg=$(pvesm extractconfig "$1" 2>/dev/null) || die "configuration illisible dans $1 (pvesm extractconfig)"
  say "--- Configuration enregistree dans la sauvegarde :"
  printf '%s\n' "$cfg" | grep -v -E '^(#|description:)' | sed 's/^/    /'
  say "--- Avis :"
  while IFS= read -r l; do
    case "$l" in
      mp[0-9]*:*)
        if [[ "$l" =~ ^mp[0-9]+:\ */ ]]; then
          say "REFUS  point de montage lie a un dossier de l'hote : ${l%%,*} (la copie partagerait ce dossier avec la production)"; rc=1
        elif [[ "$l" != *backup=1* ]]; then
          say "ATTENTION  ${l%%,*} n'est pas dans la sauvegarde (backup=1 absent) : volume vide apres restauration"
        else
          say "OK     ${l%%,*} : volume inclus dans la sauvegarde, restaure comme un volume NEUF"
        fi ;;
      lxc.*) say "REFUS  ligne brute « ${l%% *} » : a examiner a la main (montage ou reseau possibles)"; rc=1 ;;
      dev[0-9]*:*) say "REFUS  peripherique de l'hote transmis : ${l%%,*}"; rc=1 ;;
      net[0-9]*:*) say "OK     ${l%%:*} : sera RETIRE avant tout demarrage (aucune adresse de la production ne sera reprise)" ;;
      hookscript:*) say "OK     script d'accroche : sera RETIRE avant tout demarrage" ;;
      rootfs:*) say "OK     disque principal : ${l#rootfs: }" ;;
    esac
  done <<<"$cfg"
  [ "$rc" = 0 ] && say "=== RESTAURABLE : aucune ressource de l'hote partagee" || say "=== REFUS : ne pas restaurer cette sauvegarde avec ce script"
  return $rc
}

cmd_sauvegardes() {
  local ct=${1:-101} st n=0
  [[ "$ct" =~ ^[0-9]+$ ]] || die "numero de conteneur invalide : $ct"
  say "Sauvegardes du conteneur $ct (les plus recentes en dernier) :"
  for st in $(pvesm status --content backup 2>/dev/null | awk 'NR>1 && $3=="active" {print $1}'); do
    while read -r vol fmt _ size _; do
      [ -n "${vol:-}" ] || continue
      printf '  %-80s %s  %s Mo\n' "$vol" "$fmt" "$(( ${size:-0} / 1048576 ))"; n=$((n+1))
    done < <(pvesm list "$st" --vmid "$ct" 2>/dev/null | awk 'NR>1')
  done
  [ "$n" -gt 0 ] || die "aucune sauvegarde trouvee pour le conteneur $ct"
  say "Stockages possibles pour la copie (contenu « rootdir », place libre) :"
  pvesm status --content rootdir 2>/dev/null | awk 'NR>1 {printf "  %-24s %-10s libre %6.1f Go\n", $1, $2, $6/1048576}'
}

cmd_examiner() { valid_vol "$1"; review_config "$1"; }

cmd_restaurer() {
  local vol=$1 id=$2 st=$3 n
  valid_vol "$vol"; valid_id "$id"
  [[ "$st" =~ ^[A-Za-z0-9._-]+$ ]] || die "stockage invalide : $st"
  exists "$id" && die "le numero $id est deja utilise : choisissez-en un autre (rien n'a ete fait)"
  pvesm status --content rootdir 2>/dev/null | awk 'NR>1 {print $1}' | grep -qx "$st" || die "le stockage $st n'accepte pas de conteneurs (pvesm status --content rootdir)"
  review_config "$vol" >/dev/null || { review_config "$vol"; die "sauvegarde refusee (voir l'avis ci-dessus) : rien n'a ete restaure"; }
  say "Restauration de $vol sous le numero $id (stockage $st). Le conteneur ne demarre PAS."
  pct restore "$id" "$vol" --storage "$st" --unique 1 || die "pct restore a echoue. Si un conteneur $id a ete cree a moitie : pct destroy $id --purge 1"
  # Aucune interface reseau, aucun script d'accroche, aucun demarrage automatique, aucune protection contre la suppression
  for n in $(pct config "$id" | grep -oE '^net[0-9]+'); do pct set "$id" --delete "$n" || die "impossible de retirer $n de $id : NE PAS DEMARRER, supprimer avec : pct destroy $id --purge 1"; done
  pct config "$id" | grep -q '^hookscript:' && { pct set "$id" --delete hookscript || die "impossible de retirer le script d'accroche de $id"; }
  pct config "$id" | grep -q '^startup:' && { pct set "$id" --delete startup || die "impossible de retirer l'ordre de demarrage de $id"; }
  pct set "$id" --onboot 0 --protection 0 --hostname void-restore-test \
    --description "$MARK : copie de test de $vol, restauree le $(date -u '+%Y-%m-%d %H:%M') UTC, sans reseau. A supprimer avec pve-restore-test.sh nettoyer $id" \
    || die "impossible de marquer $id : NE PAS DEMARRER, supprimer avec : pct destroy $id --purge 1"
  local left; left=$(leftovers "$id")
  [ -z "$left" ] || die "la copie $id garde : $left. NE PAS DEMARRER. Supprimer : pct destroy $id --purge 1"
  say "=== RESTAURE : conteneur $id, sans reseau, arrete. Suite : pve-restore-test.sh verifier $id"
}

cmd_verifier() {
  local id=$1 i unit="" stamp out
  valid_id "$id"
  exists "$id" || die "conteneur $id introuvable"
  is_ours "$id" || die "le conteneur $id n'a pas ete cree par ce script (marque $MARK absente) : refus"
  local left; left=$(leftovers "$id")
  [ -z "$left" ] || die "le conteneur $id a encore : $left. Refus de demarrer."
  [ -s "$EXPORT_SCRIPT" ] && bash -n "$EXPORT_SCRIPT" || die "$EXPORT_SCRIPT absent ou invalide (le copier depuis le depot : server/database/tests/export-chaines.sh)"
  install -d -m 700 "$WORK"
  stamp=$(date -u +%Y%m%d-%H%M%S); out=$WORK/verif-$id-$stamp; install -d -m 700 "$out"
  if ! pct status "$id" | grep -q running; then pct start "$id" || die "demarrage de $id impossible"; fi
  sleep 3
  # Interfaces vues DANS la copie (/proc/net/dev existe partout, contrairement a la commande ip)
  pct exec "$id" -- cat /proc/net/dev 2>&1 | awk -F: 'NR > 2 {gsub(/ /, "", $1); print $1}' > "$out/interfaces.txt"
  if [ "$(cat "$out/interfaces.txt")" != "lo" ]; then
    pct stop "$id"; die "une interface autre que lo existe dans la copie (voir $out/interfaces.txt) : copie arretee"
  fi
  say "OK     aucune interface reseau dans la copie (seulement lo)"
  for unit in mariadb mysql; do pct exec "$id" -- systemctl cat "$unit.service" >/dev/null 2>&1 && break; unit=""; done
  [ -n "$unit" ] || die "service MariaDB introuvable dans la copie"
  for i in $(seq 1 60); do
    pct exec "$id" -- systemctl is-active --quiet "$unit" && break
    sleep 2
  done
  pct exec "$id" -- systemctl is-active --quiet "$unit" || {
    pct exec "$id" -- journalctl -u "$unit" -b --no-pager -n 60 > "$out/mariadb.log" 2>&1
    die "MariaDB ne demarre pas dans la copie (journal : $out/mariadb.log). La copie reste allumee pour examen ; puis : pve-restore-test.sh nettoyer $id"
  }
  say "OK     MariaDB demarre dans la copie (service $unit, $((i * 2)) s environ)"
  pct exec "$id" -- journalctl -u "$unit" -b --no-pager -n 200 > "$out/mariadb.log" 2>&1
  say "--- Reprise d'InnoDB apres la copie a chaud (lignes du journal) :"
  grep -i -E 'crash recovery|recover|apply batch|corrupt|\[ERROR\]' "$out/mariadb.log" | sed 's/^/    /' | head -20
  grep -q -i -E 'corrupt|\[ERROR\]' "$out/mariadb.log" && say "ATTENTION  erreur ou corruption dans le journal de MariaDB : voir $out/mariadb.log" || say "OK     aucune erreur ni corruption dans le journal de MariaDB"
  pct push "$id" "$EXPORT_SCRIPT" /root/export-chaines.sh --perms 700 || die "copie du script d'export dans $id impossible"
  pct exec "$id" -- rm -rf /root/void-export /root/void-export.tar
  pct exec "$id" -- bash /root/export-chaines.sh /root/void-export --tables | tee "$out/export.txt" || die "export impossible dans la copie (voir $out/export.txt)"
  pct exec "$id" -- tar -C /root -cf /root/void-export.tar void-export || die "archive de l'export impossible"
  pct pull "$id" /root/void-export.tar "$WORK/export-restaure-$id-$stamp.tar" || die "recuperation de l'export impossible"
  chmod 600 "$WORK/export-restaure-$id-$stamp.tar"
  pct shutdown "$id" --timeout 60 >/dev/null 2>&1 || pct stop "$id"
  say "OK     copie arretee"
  say "=== VERIFIEE ET EXPORTEE : $WORK/export-restaure-$id-$stamp.tar"
  say "    sha256 : $(sha256sum "$WORK/export-restaure-$id-$stamp.tar" | cut -d' ' -f1)"
  say "    Suite : envoyer ce fichier sur web-vm-01 (/home/admddurand/lot/), verifier les chaines (docs/RESTAURATION-BASE.md), puis :"
  say "            pve-restore-test.sh nettoyer $id"
}

cmd_nettoyer() {
  local id=$1 answer
  valid_id "$id"
  exists "$id" || die "conteneur $id introuvable (deja supprime ?)"
  is_ours "$id" || die "le conteneur $id n'a pas ete cree par ce script (marque $MARK absente) : refus de supprimer"
  pct config "$id" | sed -n 's/^description: /  /p' | head -n 1
  if [ -t 0 ]; then read -rp "Tapez le numero $id pour supprimer definitivement cette copie de test : " answer; else IFS= read -r answer || answer=""; fi
  [ "$answer" = "$id" ] || die "annule : rien n'a ete supprime"
  pct status "$id" | grep -q running && { pct stop "$id" || die "arret de $id impossible"; }
  pct destroy "$id" --purge 1 --destroy-unreferenced-disks 1 || die "suppression de $id impossible"
  say "=== SUPPRIME : conteneur de test $id et ses disques. Les exports restent dans $WORK (a supprimer apres verification)."
}

case "${1:-}" in
  sauvegardes) cmd_sauvegardes "${2:-101}" ;;
  examiner) [ $# -eq 2 ] || die "usage : pve-restore-test.sh examiner VOLUME"; cmd_examiner "$2" ;;
  restaurer) [ $# -eq 4 ] || die "usage : pve-restore-test.sh restaurer VOLUME ID STOCKAGE"; cmd_restaurer "$2" "$3" "$4" ;;
  verifier) [ $# -eq 2 ] || die "usage : pve-restore-test.sh verifier ID"; cmd_verifier "$2" ;;
  nettoyer) [ $# -eq 2 ] || die "usage : pve-restore-test.sh nettoyer ID"; cmd_nettoyer "$2" ;;
  *) sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
