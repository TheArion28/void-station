#!/bin/bash
# diag-config.sh - diagnostic de la configuration hors depot (lot 0.2-6). LECTURE SEULE : ne modifie rien, n'affiche aucune
# adresse de BAN_ALLOW ni aucun secret. A lancer en root sur web-vm-01 (shell ouvert avec « su - ») :
#
#   bash /var/www/voidstation.shendow.fr/bin/diag-config.sh [--ip ADRESSE] [--vm2 ADRESSE]
#
#   --ip ADRESSE   dit si cette adresse (la votre, vue par le serveur) est exemptee du blocage automatique, jeu et HQ
#   --vm2 ADRESSE  adresse de web-vm-02 (sinon : VM2_SSH de /root/.void-infra.env ; sans les deux, les controles de la VM2 sont sautes)
#
# 1. BAN_ALLOW : presente et lisible dans config/game/.env ET config/hq/.env (le blocage vaut pour les deux profils : un blocage
#    obtenu sur le HQ coupe aussi le jeu), et l'adresse de derniere connexion de chaque compte actif du HQ y figure-t-elle ?
# 2. X-Content-Type-Options: nosniff, exactement UNE fois, sur chaque type de reponse (page, API, fichiers statiques du jeu et du
#    HQ), pour web-vm-01 et web-vm-02. Les reponses PHP l'ont deja (Headers.php) ; les fichiers statiques dependent du vhost Apache.
# 3. Apache : module headers charge, fichiers de vhost des deux sites (pour savoir ou corriger).
# 4. storage/ : sous-dossiers des journaux et du cache, ecrivables par le bon compte (vs-game, vs-hq), sur les deux machines.
# Corrections : docs/DIAGNOSTIC-CONFIG.md. Sortie : OK / ECHEC / NON JOUE, puis « === Resultat : N OK, M ECHEC ».
set -u
export PATH="/usr/local/sbin:/usr/sbin:/sbin:$PATH"
V=${VOID_ROOT:-/var/www/voidstation.shendow.fr}
HOSTG=voidstation.shendow.fr
HOSTH=hq-voidstation.shendow.fr
INFRA=${VOID_INFRA_ENV:-/root/.void-infra.env}
OK=0; KO=0
die() { echo "ARRET : $*" >&2; exit 2; }
[ "$(id -u)" = 0 ] || die "a lancer en root"
command -v runuser >/dev/null || die "runuser introuvable : ouvrez le shell root avec \"su -\""
[ -d "$V/app" ] && [ -d "$V/config/game" ] && [ -d "$V/config/hq" ] || die "$V ne ressemble pas a l'installation de VOID STATION"

MYIP=""; VM2=""
while [ $# -gt 0 ]; do
  case "$1" in
    --ip) MYIP=${2:-}; shift 2 ;;
    --vm2) VM2=${2:-}; shift 2 ;;
    *) die "option inconnue : $1" ;;
  esac
done
[ -z "$MYIP" ] || [[ "$MYIP" =~ ^[0-9A-Fa-f.:]{2,45}$ ]] || die "adresse --ip invalide"
if [ -z "$VM2" ] && [ -r "$INFRA" ]; then
  VM2=$(grep -E '^VM2_SSH=' "$INFRA" | tail -n 1 | cut -d= -f2- | sed -E 's/[[:space:]]*#.*$//; s/^[^@]*@//' | tr -d '"'"'"' ')
fi
[ -z "$VM2" ] || [[ "$VM2" =~ ^[A-Za-z0-9._-]+$ ]] || die "adresse de web-vm-02 invalide"

T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
check() { # libelle bon(0|1) [precision]
  if [ "$2" = 1 ]; then OK=$((OK+1)); printf 'OK       %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC    %s%s\n' "$1" "${3:+ ($3)}"; fi
}
skip() { printf 'NON JOUE %s\n' "$1"; }
yes01() { if "$@"; then echo 1; else echo 0; fi; }

echo "=== Diagnostic de configuration ($(hostname), $(date -u '+%Y-%m-%d %H:%M') UTC)"

# ===================================================== 1. BAN_ALLOW
php_ban() { # profil -> « N » entrees lisibles ; avec une adresse : « N oui|non »
  php -r '
    define("BASE_PATH", $argv[1]); define("APP_PROFILE", $argv[2]); define("LOG_CHANNEL", "cli");
    require BASE_PATH . "/app/bootstrap.php";
    App\Core\Config::load(BASE_PATH . "/config/" . $argv[2] . "/.env");
    $raw = App\Core\Config::get("BAN_ALLOW", null);
    $list = App\Security\BanRules::parseAllow((string) ($raw ?? ""));
    $out = ($raw === null ? "absente" : (string) count($list));
    if (($argv[3] ?? "") !== "") { $b = @inet_pton($argv[3]); $out .= " " . ($b !== false && App\Security\BanRules::exempt($b, $list) ? "oui" : "non"); }
    echo $out;' "$V" "$1" "${2:-}" 2>/dev/null
}
for p in game hq; do
  r=$(php_ban "$p")
  case "$r" in
    absente) check "BAN_ALLOW dans config/$p/.env" 0 "ligne absente" ;;
    0) check "BAN_ALLOW dans config/$p/.env" 0 "presente mais aucune adresse lisible (adresse exacte, pas de plage)" ;;
    [0-9]*) check "BAN_ALLOW dans config/$p/.env : $r adresse(s) lisible(s)" 1 ;;
    *) check "BAN_ALLOW dans config/$p/.env" 0 "lecture impossible" ;;
  esac
done
G=$(php_ban game); H=$(php_ban hq)
if [ "${G:-x}" != absente ] && [ "${H:-x}" != absente ]; then
  # La meme liste des deux cotes : comparaison des listes canoniques par empreinte (aucune adresse affichee)
  fp() { php -r 'define("BASE_PATH",$argv[1]);define("APP_PROFILE",$argv[2]);define("LOG_CHANNEL","cli");require BASE_PATH."/app/bootstrap.php";
    App\Core\Config::load(BASE_PATH."/config/".$argv[2]."/.env");$l=App\Security\BanRules::parseAllow((string)App\Core\Config::get("BAN_ALLOW",""));
    sort($l);echo hash("sha256",implode("|",$l));' "$V" "$1" 2>/dev/null; }
  check "BAN_ALLOW : meme liste dans les deux fichiers" "$(yes01 test "$(fp game)" = "$(fp hq)")" "les listes different"
fi
if [ -n "$MYIP" ]; then
  for p in game hq; do
    r=$(php_ban "$p" "$MYIP"); check "l'adresse donnee (--ip) est exemptee pour le profil $p" "$(yes01 test "${r##* }" = oui)" "non exemptee"
  done
fi
# Derniere adresse de connexion de chaque compte ACTIF du HQ (celle que le blocage voit) : exemptee ?
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
if $M -N -e "SELECT 1" >/dev/null 2>&1; then
  while IFS=$'\t' read -r who ip; do
    [ -n "$who" ] || continue
    if [ "$ip" = NULL ] || [ -z "$ip" ]; then skip "compte du HQ $who : jamais connecte"; continue; fi
    rg=$(php_ban game "$ip"); rh=$(php_ban hq "$ip")
    check "compte du HQ $who : sa derniere adresse de connexion est exemptee (jeu et HQ)" "$(yes01 test "${rg##* }/${rh##* }" = oui/oui)" \
      "jeu : ${rg##* }, HQ : ${rh##* }"
  done < <($M -N -e "SELECT username, IFNULL(INET6_NTOA(last_login_ip), 'NULL') FROM hq_staff WHERE status = 'active' AND username NOT LIKE 'zz\_test\_%' ORDER BY id" 2>/dev/null)
else
  skip "comptes du HQ : base injoignable avec /root/.void-migrate.cnf"
fi

# ===================================================== 2. nosniff
# Meme methode que test-9a : HTTP sur le port 80 de la machine, avec X-Forwarded-Proto (le TLS est termine en amont)
probe() { # ip hote chemin -> code|nombre d'en-tetes nosniff|valeur
  local code n v
  code=$(curl -s -m 15 -D "$T/h" -o "$T/b" -w '%{http_code}' --resolve "$2:80:$1" -H 'X-Forwarded-Proto: https' "http://$2$3" 2>/dev/null)
  n=$(grep -ci '^x-content-type-options:' "$T/h" 2>/dev/null); v=$(grep -i '^x-content-type-options:' "$T/h" 2>/dev/null | head -n1 | tr -d '\r' | sed -E 's/^[^:]+: *//')
  echo "$code|$n|$v"
}
GAME_ASSET=$(find "$V/public/assets" -maxdepth 1 -type f -name '*.js' -printf '/assets/%f\n' 2>/dev/null | head -n 1)
HQ_ASSET=$(find "$V/public-hq/assets" -maxdepth 1 -type f -printf '/assets/%f\n' 2>/dev/null | head -n 1)
vm_nosniff() { # nom ip
  local name=$1 ip=$2 r what host path
  for what in "page du jeu|$HOSTG|/" "API du jeu|$HOSTG|/api/session" "fichier JS du jeu|$HOSTG|$GAME_ASSET" "icone du jeu (SVG)|$HOSTG|/favicon.svg" \
              "page du HQ|$HOSTH|/connexion" "fichier statique du HQ|$HOSTH|$HQ_ASSET"; do
    IFS='|' read -r label host path <<<"$what"
    [ -n "$path" ] || { skip "$name : $label (aucun fichier a essayer)"; continue; }
    r=$(probe "$ip" "$host" "$path")
    IFS='|' read -r code n v <<<"$r"
    if [ "$code" != 200 ]; then check "$name : $label ($path) repond" 0 "code HTTP $code"; continue; fi
    check "$name : $label ($path) : nosniff present une seule fois" "$(yes01 test "$n/$(tr 'A-Z' 'a-z' <<<"$v")" = 1/nosniff)" \
      "$( [ "$n" = 0 ] && echo absent || echo "$n en-tete(s), valeur « $v »")"
  done
}
vm_nosniff web-vm-01 127.0.0.1
if [ -n "$VM2" ]; then vm_nosniff web-vm-02 "$VM2"; else skip "web-vm-02 : nosniff (adresse inconnue : --vm2 ADRESSE ou VM2_SSH dans $INFRA)"; fi

# ===================================================== 3. Apache (pour savoir ou corriger)
apache_info() { # prefixe de commande (vide = local)
  local run=("$@")
  "${run[@]}" apachectl -M 2>/dev/null | grep -q headers_module && echo "headers=oui" || echo "headers=non"
  "${run[@]}" apachectl -S 2>/dev/null | grep -E "$HOSTG|$HOSTH" | sed -E 's/^[[:space:]]+//' | sort -u | sed 's/^/vhost=/'
}
apache_info > "$T/a1"
check "web-vm-01 : module Apache « headers » charge (necessaire a la directive Header)" "$(yes01 grep -q '^headers=oui' "$T/a1")" "a2enmod headers"
grep '^vhost=' "$T/a1" | sed 's/^vhost=/         vhost : /'
if [ -n "$VM2" ]; then
  if ssh -o BatchMode=yes -o ConnectTimeout=8 "root@$VM2" true 2>/dev/null; then
    apache_info ssh -o BatchMode=yes "root@$VM2" > "$T/a2"
    check "web-vm-02 : module Apache « headers » charge" "$(yes01 grep -q '^headers=oui' "$T/a2")" "a2enmod headers"
    grep '^vhost=' "$T/a2" | sed 's/^vhost=/         vhost : /'
  else
    skip "web-vm-02 : Apache et storage/ (ssh root@$VM2 sans mot de passe impossible)"; VM2_SSH_OK=0
  fi
fi

# BAN_ALLOW sur web-vm-02 : la VM de bascule sert les requetes si web-vm-01 tombe ; ses .env doivent avoir la meme ligne.
# Comparaison par empreinte de la ligne (aucune adresse affichee ni transmise).
if [ -n "$VM2" ] && [ "${VM2_SSH_OK:-1}" = 1 ]; then
  for p in game hq; do
    grep -qE '^BAN_ALLOW=' "$V/config/$p/.env" 2>/dev/null || { skip "web-vm-02 : BAN_ALLOW de config/$p/.env (absente sur web-vm-01 : voir plus haut)"; continue; }
    l1=$(grep -E '^BAN_ALLOW=' "$V/config/$p/.env" 2>/dev/null | tail -n 1 | sha256sum | cut -c1-16)
    l2=$(ssh -o BatchMode=yes "root@$VM2" "grep -E '^BAN_ALLOW=' $V/config/$p/.env 2>/dev/null | tail -n 1 | sha256sum | cut -c1-16" 2>/dev/null)
    check "web-vm-02 : meme ligne BAN_ALLOW que web-vm-01 dans config/$p/.env" "$(yes01 test -n "$l2" -a "$l1" = "$l2")" "differente ou absente"
  done
fi

# ===================================================== 4. storage/
DIRS="logs/game:vs-game logs/hq:vs-hq cache/game:vs-game cache/hq:vs-hq"
st_check() { # nom prefixe...
  local name=$1; shift
  local d u
  for e in $DIRS; do
    d=${e%%:*}; u=${e##*:}
    check "$name : storage/$d existe et $u peut y ecrire" "$("$@" runuser -u "$u" -- test -w "$V/storage/$d" 2>/dev/null && echo 1 || echo 0)" \
      "a creer comme sur web-vm-01 : $(stat -c '%U:%G %a' "$V/storage/$d" 2>/dev/null || echo 'absent aussi sur web-vm-01')"
  done
}
st_check web-vm-01
if [ -n "$VM2" ] && [ "${VM2_SSH_OK:-1}" = 1 ]; then st_check web-vm-02 ssh -o BatchMode=yes "root@$VM2"; fi

echo "=== Resultat : $OK OK, $KO ECHEC"
[ "$KO" -eq 0 ]
