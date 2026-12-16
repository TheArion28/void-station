#!/bin/bash
# tools/pushcheck.sh - Controle de confidentialite avant commit ou push (depot public sur GitHub).
#
#   pushcheck.sh staged                   contenu indexe (apres "git add") ; appele par le hook pre-commit
#   pushcheck.sh range BASE TIP           chaque commit de BASE..TIP            ; appele par le hook pre-push
#   pushcheck.sh range --new TIP REMOTE   chaque commit de TIP absent de REMOTE ; (premier envoi d'une branche)
#
# Il lit UNIQUEMENT les lignes AJOUTEES et les noms de fichiers. Il n'affiche JAMAIS la valeur trouvee : seulement la
# regle, le commit, le fichier et la ligne. Une valeur ajoutee puis retiree dans un commit suivant est detectee quand meme,
# car tout l'historique devient public a l'envoi.
#
# Reglages (facultatifs, locaux a ton poste, jamais commites) :
#   git config pushcheck.allowedEmail "ton.adresse@exemple.com"   (peut etre repete) : seules ces adresses peuvent signer
#   git config pushcheck.urlPattern   "github.com[:/]TheArion28/void-station"       : refuse tout autre depot distant
# Exceptions versionnees : .pushcheck-ignore (RULE <TAB> regex-fichier <TAB> regex-contenu).
#
# Codes de sortie : 0 = rien de bloquant ; 1 = au moins un point bloquant.
export LC_ALL=C
set -u

MODE=${1:-}
T=$(mktemp -d 2>/dev/null || mktemp -d -t pushcheck)
trap 'rm -rf "$T"' EXIT
REC=$T/records; CONT=$T/content; : > "$REC"
BLOCKS=0; WARNS=0
ROOT=$(git rev-parse --show-toplevel 2>/dev/null) || { echo "pushcheck : pas dans un depot Git" >&2; exit 2; }
IGNORE=$ROOT/.pushcheck-ignore

# --- 1. Lignes ajoutees : commit <TAB> fichier <TAB> ligne <TAB> contenu
extract() {
  awk '
    /^@@COMMIT /      { c = substr($2, 1, 7); next }
    /^diff --git /    { f = $0; sub(/^diff --git a\/.* b\//, "", f)
                        skip = (f ~ /^(server\/public\/assets\/|dist\/|node_modules\/)/ || f ~ /(package-lock\.json|\.min\.js|\.map)$/); next }
    /^@@ /            { if (match($0, /\+[0-9]+/)) n = substr($0, RSTART + 1, RLENGTH - 1) + 0; next }
    /^\+\+\+ /        { next }
    /^\+/             { if (!skip) { line = substr($0, 2); gsub(/\t/, " ", line); print c "\t" f "\t" n "\t" line } n++; next }
  '
}

case "$MODE" in
  staged)
    git diff --cached --no-color -U0 --diff-filter=AM | { echo "@@COMMIT staged"; cat; } | extract > "$REC"
    NAMES=$(git diff --cached --name-only --diff-filter=AMR)
    LABEL="fichiers prepares pour le commit"
    ;;
  range)
    shift
    if [ "${1:-}" = "--new" ]; then
      RANGE=("$2" --not "--remotes=$3")
    else
      RANGE=("$1..$2")
    fi
    git log --no-merges --no-color -p -U0 --diff-filter=AM --format='@@COMMIT %H' "${RANGE[@]}" | extract > "$REC"
    NAMES=$(git log --no-merges --name-only --diff-filter=AMR --format= "${RANGE[@]}" | sort -u)
    NCOMMITS=$(git rev-list --no-merges --count "${RANGE[@]}")
    LABEL="$NCOMMITS commit(s) a publier"
    ;;
  *) sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac

cut -f4- "$REC" > "$CONT"

# --- 2. Exceptions versionnees
ignored() { # RULE -> filtre stdin (lignes "commit<TAB>fichier<TAB>ligne<TAB>contenu") selon .pushcheck-ignore
  local rule=$1 data=$T/f.$$ line r fre cre
  cat > "$data"
  if [ -r "$IGNORE" ]; then
    while IFS=$'\t' read -r r fre cre; do
      case "$r" in ''|\#*) continue ;; esac
      [ "$r" = "$rule" ] || continue
      # Motifs passes par l'environnement : « awk -v » interpreterait les \. et les affaiblirait
      FRE="${fre:-.}" CRE="${cre:-.}" awk -F'\t' '!($2 ~ ENVIRON["FRE"] && $4 ~ ENVIRON["CRE"])' "$data" > "$data.n" && mv "$data.n" "$data"
    done < "$IGNORE"
  fi
  cat "$data"; rm -f "$data"
}

report() { # NIVEAU REGLE MESSAGE   (stdin : enregistrements)
  local level=$1 rule=$2 msg=$3 hits; hits=$(ignored "$rule")
  [ -n "$hits" ] || return 0
  local n; n=$(printf '%s\n' "$hits" | wc -l | tr -d ' ')
  if [ "$level" = BLOCK ]; then BLOCKS=$((BLOCKS + n)); echo "  [BLOQUANT] $rule : $msg ($n)"; else WARNS=$((WARNS + n)); echo "  [ATTENTION] $rule : $msg ($n)"; fi
  printf '%s\n' "$hits" | head -n 8 | awk -F'\t' '{ printf "      commit %s  %s:%s\n", $1, $2, $3 }'
  [ "$n" -gt 8 ] && echo "      ... et $((n - 8)) autre(s)"
  return 0
}

scan() { # NIVEAU REGLE MESSAGE ERE [EXCLUDE_FICHIER_ERE] [DROP_CONTENU_ERE] [FLAGS]
  local level=$1 rule=$2 msg=$3 re=$4 excl=${5:-} drop=${6:-} flags=${7:--E}
  grep -n $flags -- "$re" "$CONT" 2>/dev/null \
    | { if [ -n "$drop" ]; then grep -Ev -- "^[0-9]+:.*($drop)"; else cat; fi; } \
    | cut -d: -f1 > "$T/idx"
  [ -s "$T/idx" ] || return 0
  awk -F'\t' 'NR==FNR { m[$1] = 1; next } (FNR in m)' "$T/idx" "$REC" \
    | { if [ -n "$excl" ]; then X="$excl" awk -F'\t' '$2 !~ ENVIRON["X"]'; else cat; fi; } > "$T/hits"
  # Appel HORS tube : sinon les compteurs BLOCKS et WARNS seraient incrementes dans un sous-processus et perdus
  report "$level" "$rule" "$msg" < "$T/hits"
}

echo "pushcheck : $LABEL"

# --- 3. Contenu
scan BLOCK private-ip "adresse IP privee (utiliser 192.0.2.x ou un marqueur @WEB_VM1@)" \
  '(^|[^0-9.])(10\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}|192\.168\.[0-9]{1,3}\.[0-9]{1,3}|172\.(1[6-9]|2[0-9]|3[01])\.[0-9]{1,3}\.[0-9]{1,3})([^0-9]|$)'
scan BLOCK hex-key "chaine de 64 caracteres hexadecimaux (cle ?)" \
  '[0-9a-fA-F]{64}' '' '0{64}|[fF]{64}'
scan BLOCK key-assign "affectation d'une cle ou d'un mot de passe de configuration" \
  '(LEDGER_KEY|HQ_ENC_KEY(_OLD)?|HQ_AUDIT_KEY|DB_PASS(WORD)?|MAIL_PASS(WORD)?|SMTP_PASS(WORD)?|APP_SECRET|SECRET_KEY)[[:space:]]*[:=][[:space:]]*["'"'"']?[A-Za-z0-9+/_-]{12,}' '' '' '-Ei'
scan BLOCK private-key "bloc de cle privee" '-----BEGIN [A-Z ]*PRIVATE KEY-----'
scan BLOCK sql-password "mot de passe SQL en clair (utiliser un marqueur @MOT_DE_PASSE@)" \
  "IDENTIFIED[[:space:]]+(VIA[[:space:]]+[a-z_]+[[:space:]]+USING|BY)[[:space:]]+'[^']{4,}'" '' \
  "CHANGE_?ME|@[A-Z_0-9]+@|\{\{|<[a-z_]+>|xxx|\\*\\*\\*" '-Ei'
scan WARN generic-password "valeur litterale suspecte (mot de passe, secret, jeton)" \
  "([Pp][Aa][Ss][Ss]([Ww][Oo][Rr][Dd])?|[Ss]ecret|[Tt]oken|[Aa]pi[_-]?[Kk]ey)[[:space:]]*[:=][[:space:]]*[\"'][^\"'\$<{%[:space:]]{12,}[\"']" \
  '(^|/)(database/tests|test)/'

# --- 4. Noms de fichiers
names_rule() { # NIVEAU REGLE MESSAGE ERE [EXCLUDE_ERE]
  local level=$1 rule=$2 msg=$3 re=$4 excl=${5:-} hits
  hits=$(printf '%s\n' "$NAMES" | grep -E -- "$re" | { if [ -n "$excl" ]; then grep -Ev -- "$excl"; else cat; fi; })
  [ -n "$hits" ] || return 0
  hits=$(printf '%s\n' "$hits" | awk '{ printf "-\t%s\t0\t-\n", $0 }' | ignored "$rule")
  [ -n "$hits" ] || return 0
  local n; n=$(printf '%s\n' "$hits" | wc -l | tr -d ' ')
  if [ "$level" = BLOCK ]; then BLOCKS=$((BLOCKS + n)); echo "  [BLOQUANT] $rule : $msg ($n)"; else WARNS=$((WARNS + n)); echo "  [ATTENTION] $rule : $msg ($n)"; fi
  printf '%s\n' "$hits" | cut -f2 | head -n 8 | sed 's/^/      /'
}
names_rule BLOCK file-secret "fichier de secrets, de cles, de sauvegarde ou de configuration locale" \
  '(^|/)\.env(\.[^/]*)?$|\.(enc|pem|key|pfx|p12|cnf|kdbx|ovpn|dump)$|(^|/)id_(rsa|dsa|ecdsa|ed25519)|\.avant-|\.(bak|orig|rej)$|\.bak-|(^|/)dummy\.hash$|(^|/)gitleaks-report|(^|/)void-keys-|\.sql\.gz$|(^|/)(secrets?|credentials?)\.(php|json|ya?ml|ini)$' \
  '\.env\.(example|sample|dist|template)$'
names_rule WARN file-archive "archive ou journal (rarement voulu dans un depot)" '\.(zip|tar|tgz|gz|7z|rar|log)$'

# --- 5. Fichiers volumineux et identites (mode range seulement)
if [ "$MODE" = range ]; then
  big=$(git rev-list --objects "${RANGE[@]}" 2>/dev/null \
        | git cat-file --batch-check='%(objecttype) %(objectsize) %(rest)' 2>/dev/null | awk '$1 == "blob" && $2 > 10485760 { print $3 }')
  if [ -n "$big" ]; then BLOCKS=$((BLOCKS + 1)); echo "  [BLOQUANT] big-file : fichier de plus de 10 Mo"; printf '%s\n' "$big" | head -n 5 | sed 's/^/      /'; fi

  ids=$(git log --no-merges --format='%ae%n%ce' "${RANGE[@]}" | sort -u)
  allow=$(git config --get-all pushcheck.allowedEmail 2>/dev/null)
  if [ -n "$allow" ]; then
    bad=$(printf '%s\n' "$ids" | grep -Fvx -f <(printf '%s\n' "$allow") | grep -v '^$')
    if [ -n "$bad" ]; then BLOCKS=$((BLOCKS + 1)); echo "  [BLOQUANT] identity : adresse e-mail non autorisee dans les commits a publier (pushcheck.allowedEmail)"; printf '%s\n' "$bad" | sed 's/^/      /'; fi
  else
    echo "  [INFO] identite publiee : $(printf '%s' "$ids" | tr '\n' ' ')(pour restreindre : git config pushcheck.allowedEmail ton@adresse)"
  fi
fi

if [ "$BLOCKS" -gt 0 ]; then
  echo "pushcheck : $BLOCKS point(s) BLOQUANT(S), $WARNS attention(s). Rien n'est envoye."
  echo "  Si c'est un faux positif : ajoute une ligne a .pushcheck-ignore (REGLE<TAB>fichier<TAB>contenu). Si c'est un vrai secret : NE PAS le publier, change-le d'abord."
  exit 1
fi
echo "pushcheck : OK ($WARNS attention(s) non bloquante(s))."
exit 0
