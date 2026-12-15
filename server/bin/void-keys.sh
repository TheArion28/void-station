#!/bin/bash
# void-keys.sh - Sauvegarde chiffree, verification et restauration des cles de VOID STATION.
#
#   LEDGER_KEY   (config/game/.env) : signature du registre du metal. Perdue, le registre n'est plus verifiable.
#   HQ_ENC_KEY   (config/hq/.env)   : chiffrement des secrets TOTP du personnel. Perdue, tout le personnel doit se reenroler.
#   HQ_AUDIT_KEY (config/hq/.env)   : signature du journal d'audit du HQ. Perdue, le journal n'est plus verifiable.
#   HQ_ENC_KEY_OLD (si presente)    : ancienne cle de chiffrement, gardee le temps d'une rotation.
#
# Usage (root, sur web-vm-01) :
#   void-keys.sh backup            cree /root/void-keys/void-keys-AAAAMMJJ-HHMM.enc (chiffre par une phrase de passe)
#   void-keys.sh verify FICHIER    dechiffre en memoire et compare aux cles en place (n'affiche JAMAIS une cle)
#   void-keys.sh restore FICHIER   remet les cles manquantes ; refuse d'ecraser une cle differente sans --force
#   void-keys.sh fingerprints      empreintes courtes (12 caracteres) des cles en place, pour les reconnaitre
#
# Garanties : le contenu en clair ne touche jamais le disque (tube uniquement) ; aucune cle n'est affichee ;
# le fichier chiffre est cree en mode 600 dans un dossier 700 ; une phrase de passe de moins de 20 caracteres est refusee.
# La phrase de passe est lue au clavier (sans echo), ou sur l'entree standard si elle n'est pas un terminal.
set -u
umask 077

V=${V:-/var/www/voidstation.shendow.fr}
OUT_DIR=${OUT_DIR:-/root/void-keys}
GAME_ENV=$V/config/game/.env
HQ_ENV=$V/config/hq/.env
ITER=${ITER:-600000}
KEYS=(LEDGER_KEY HQ_ENC_KEY HQ_AUDIT_KEY HQ_ENC_KEY_OLD)

die() { echo "ERREUR : $*" >&2; exit 1; }
need() { command -v "$1" >/dev/null 2>&1 || die "commande absente : $1"; }
need openssl; need sha256sum

env_of() { case "$1" in LEDGER_KEY) echo "$GAME_ENV";; *) echo "$HQ_ENV";; esac; }

# Valeur d'une cle dans son fichier .env (sans guillemets) ; vide si absente
live_value() { # NOM
  local f; f=$(env_of "$1")
  [ -r "$f" ] || return 0
  grep -E "^$1=" "$f" | tail -n 1 | cut -d= -f2- | tr -d '"'"'"'\r '
}
fp() { printf '%s' "$1" | sha256sum | cut -c1-12; }
is_key() { [[ "$1" =~ ^[a-f0-9]{64}$ ]]; }

read_pass() { # CONFIRMER(0|1) -> PASS
  if [ -t 0 ]; then
    read -rsp "Phrase de passe : " PASS; echo >&2
    if [ "$1" = 1 ]; then
      local again; read -rsp "Confirmez la phrase de passe : " again; echo >&2
      [ "$PASS" = "$again" ] || die "les deux phrases de passe sont differentes"
    fi
  else
    IFS= read -r PASS || die "phrase de passe absente sur l'entree standard"
    if [ "$1" = 1 ]; then IFS= read -r again || die "confirmation absente"; [ "$PASS" = "$again" ] || die "les deux phrases de passe sont differentes"; fi
  fi
  if [ "$1" = 1 ] && [ "${#PASS}" -lt 20 ]; then die "phrase de passe trop courte (20 caracteres minimum ; une phrase de plusieurs mots convient)"; fi
}

encrypt() { openssl enc -aes-256-cbc -pbkdf2 -iter "$ITER" -salt -md sha256 -pass fd:3 3<<<"$PASS"; }
decrypt() { openssl enc -d -aes-256-cbc -pbkdf2 -iter "$ITER" -md sha256 -pass fd:3 3<<<"$PASS"; }

# Contenu en clair d'une sauvegarde : lignes NOM=valeur, puis une ligne d'integrite
build_plain() {
  local body="# VOID STATION - sauvegarde des cles - $(date -u +%Y-%m-%dT%H:%MZ) - $(hostname 2>/dev/null || uname -n)" k v
  for k in "${KEYS[@]}"; do
    v=$(live_value "$k")
    if [ -z "$v" ]; then
      [ "$k" = HQ_ENC_KEY_OLD ] && continue
      die "$k est absente de $(env_of "$k")"
    fi
    is_key "$v" || die "$k n'a pas le format attendu (64 caracteres hexadecimaux) : sauvegarde refusee"
    body+=$'\n'"$k=$v"
  done
  printf '%s\n# SHA256 %s\n' "$body" "$(printf '%s\n' "$body" | sha256sum | cut -d' ' -f1)"
}

# Dechiffre un fichier et verifie son integrite. Place le contenu dans PLAIN.
open_backup() { # FICHIER
  [ -f "$1" ] || die "fichier introuvable : $1"
  PLAIN=$(decrypt < "$1" 2>/dev/null) || die "dechiffrement impossible : mauvaise phrase de passe, ou fichier abime"
  local last body want got
  last=$(printf '%s\n' "$PLAIN" | tail -n 1)
  [[ "$last" =~ ^#\ SHA256\ ([a-f0-9]{64})$ ]] || die "fichier invalide : ligne d'integrite absente"
  want=${BASH_REMATCH[1]}
  body=$(printf '%s\n' "$PLAIN" | sed '$d')
  got=$(printf '%s\n' "$body" | sha256sum | cut -d' ' -f1)
  [ "$want" = "$got" ] || die "integrite : le contenu a ete modifie ou le fichier est abime"
}
backup_value() { printf '%s\n' "$PLAIN" | grep -E "^$1=" | cut -d= -f2-; }

cmd_fingerprints() {
  local k v
  for k in "${KEYS[@]}"; do
    v=$(live_value "$k")
    if [ -z "$v" ]; then printf '%-15s %s\n' "$k" "absente"; continue; fi
    is_key "$v" && printf '%-15s sha256:%s\n' "$k" "$(fp "$v")" || printf '%-15s %s\n' "$k" "format invalide"
  done
}

cmd_backup() {
  mkdir -p "$OUT_DIR" && chmod 700 "$OUT_DIR"
  local plain; plain=$(build_plain) || exit 1
  read_pass 1
  local file="$OUT_DIR/void-keys-$(date -u +%Y%m%d-%H%M).enc"
  [ -e "$file" ] && die "$file existe deja (attendez une minute)"
  printf '%s\n' "$plain" | encrypt > "$file" || { rm -f "$file"; die "chiffrement impossible"; }
  chmod 600 "$file"
  # Relecture immediate : la sauvegarde doit se rouvrir et correspondre aux cles en place
  open_backup "$file"
  local k v b ok=1
  echo "Sauvegarde creee : $file ($(stat -c %s "$file") octets)"
  echo "Empreinte du fichier (a comparer apres chaque copie) : sha256:$(sha256sum "$file" | cut -d' ' -f1)"
  for k in "${KEYS[@]}"; do
    v=$(live_value "$k"); b=$(backup_value "$k")
    [ -z "$v" ] && continue
    if [ "$v" = "$b" ]; then printf '  %-15s sha256:%s  relu : identique\n' "$k" "$(fp "$v")"; else printf '  %-15s DIFFERENTE\n' "$k"; ok=0; fi
  done
  [ "$ok" = 1 ] || { rm -f "$file"; die "relecture differente : sauvegarde supprimee"; }
  echo "RELECTURE OK. Copiez ce fichier HORS du serveur, et rangez la phrase de passe a part (voir docs/SAUVEGARDE-CLES.md)."
}

cmd_verify() {
  read_pass 0
  open_backup "$1"
  local k v b rc=0
  for k in "${KEYS[@]}"; do
    b=$(backup_value "$k"); v=$(live_value "$k")
    if [ -z "$b" ] && [ -z "$v" ]; then continue; fi
    if [ -z "$b" ]; then printf '  %-15s %s\n' "$k" "absente de la sauvegarde, presente sur le serveur"; rc=1
    elif [ -z "$v" ]; then printf '  %-15s sha256:%s  ABSENTE du serveur (a restaurer)\n' "$k" "$(fp "$b")"; rc=1
    elif [ "$b" = "$v" ]; then printf '  %-15s sha256:%s  identique\n' "$k" "$(fp "$b")"
    else printf '  %-15s sauvegarde sha256:%s / serveur sha256:%s  DIFFERENTES\n' "$k" "$(fp "$b")" "$(fp "$v")"; rc=1; fi
  done
  [ "$rc" = 0 ] && echo "VERIFICATION OK : la sauvegarde correspond aux cles en place." || echo "VERIFICATION : ecarts constates (voir ci-dessus)."
  return $rc
}

cmd_restore() { # FICHIER [--force]
  local force=0; [ "${2:-}" = "--force" ] && force=1
  read_pass 0
  open_backup "$1"
  local k v b todo=() clash=()
  for k in "${KEYS[@]}"; do
    b=$(backup_value "$k"); v=$(live_value "$k")
    [ -z "$b" ] && continue
    if [ -z "$v" ]; then todo+=("$k")
    elif [ "$v" != "$b" ]; then clash+=("$k"); fi
  done
  if [ "${#clash[@]}" -gt 0 ] && [ "$force" = 0 ]; then
    die "ces cles existent deja avec une AUTRE valeur : ${clash[*]}. Aucun changement. Relancez avec --force si vous voulez les remplacer (une cle remplacee rend illisible ce qu'elle protegeait)."
  fi
  [ "$force" = 1 ] && todo+=("${clash[@]}")
  [ "${#todo[@]}" -gt 0 ] || { echo "Rien a restaurer : toutes les cles sont deja en place."; return 0; }
  echo "Cles qui vont etre ecrites : ${todo[*]}"
  local answer
  if [ -t 0 ]; then read -rp "Tapez RESTAURER pour confirmer : " answer; else IFS= read -r answer || answer=""; fi
  [ "$answer" = "RESTAURER" ] || die "annule"
  for k in "${todo[@]}"; do
    local f; f=$(env_of "$k"); b=$(backup_value "$k")
    [ -f "$f" ] || die "fichier absent : $f (creez-le avec les droits voulus avant de restaurer)"
    cp -p "$f" "$f.avant-restauration" || die "sauvegarde du fichier impossible : $f"
    if grep -qE "^$k=" "$f"; then
      grep -vE "^$k=" "$f" > "$f.tmp" && printf '%s=%s\n' "$k" "$b" >> "$f.tmp"
    else
      cp "$f" "$f.tmp" && printf '%s=%s\n' "$k" "$b" >> "$f.tmp"
    fi
    chown --reference="$f" "$f.tmp" 2>/dev/null; chmod --reference="$f" "$f.tmp" 2>/dev/null
    mv "$f.tmp" "$f"
    echo "  $k restauree (sha256:$(fp "$b")) ; ancien fichier : $f.avant-restauration"
  done
  echo "RESTAURATION TERMINEE. Supprimez les fichiers .avant-restauration apres controle (ils peuvent contenir l'ancienne valeur)."
}

case "${1:-}" in
  backup) cmd_backup ;;
  verify) [ -n "${2:-}" ] || die "usage : void-keys.sh verify FICHIER"; cmd_verify "$2" ;;
  restore) [ -n "${2:-}" ] || die "usage : void-keys.sh restore FICHIER [--force]"; cmd_restore "$2" "${3:-}" ;;
  fingerprints) cmd_fingerprints ;;
  *) sed -n '2,22p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
