#!/bin/bash
# run-all.sh - lance toutes les suites de tests du serveur et affiche un tableau recapitulatif (root, web-vm-01).
#
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/run-all.sh)                  (toutes, sauf test-14)
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/run-all.sh) --avec-secours   (inclut test-14)
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/run-all.sh) test-15 unit-alerts  (suites choisies)
#
# test-14 n'est lance que sur demande : il joue le cycle du VRAI compte de secours et envoie une vingtaine d'alertes.
# Le PATH est pose ici (runuser est dans /usr/sbin) : le piege du shell ouvert avec "su" au lieu de "su -" ne revient plus.
# Sortie complete de chaque suite : /root/void-db/run-all-DATE/<suite>.txt. Code 0 si tout est vert, 1 sinon.
set -u
export PATH="/usr/local/sbin:/usr/sbin:/sbin:$PATH"
V=/var/www/voidstation.shendow.fr
D=$V/database/tests
command -v runuser >/dev/null || { echo "runuser introuvable - STOP"; exit 1; }
[ "$(id -u)" = 0 ] || { echo "a lancer en root - STOP"; exit 1; }
[ "$(php $D/check-load.php 2>&1)" = OK ] || { echo "check-load.php : une classe ne se charge pas - STOP"; exit 1; }

UNITS="unit-energy unit-energy-pause unit-economy unit-station unit-hq unit-alerts unit-instability unit-ban unit-guild unit-storage"
GRANTS="011 012h 013 014 015 016 017 018 019 020 021 022"
SUITES="test-8 test-9a test-10a test-10 test-10b test-11a test-11b test-12 test-12b test-12c test-12d test-13 test-15 test-16 test-17 test-18 test-19 test-20 test-21 test-22 test-23 test-24 test-25"
SECOURS=0; PICK=()
for a in "$@"; do case "$a" in --avec-secours) SECOURS=1 ;; *) PICK+=("$a") ;; esac; done
[ "$SECOURS" = 1 ] && SUITES="$SUITES test-14"

OUT=/root/void-db/run-all-$(date -u +%Y%m%d-%H%M%S); mkdir -p "$OUT"; chmod 700 /root/void-db "$OUT"
TOTAL_KO=0; RECAP=()
want() { [ "${#PICK[@]}" -eq 0 ] && return 0; local p; for p in "${PICK[@]}"; do [ "$p" = "$1" ] && return 0; done; return 1; }
record() { # nom fichier
  local res ok ko
  res=$(grep '=== Resultat' "$2" | tail -n 1)
  ok=$(sed -n 's/.*: \([0-9]*\) OK.*/\1/p' <<<"$res"); ko=$(sed -n 's/.*OK, \([0-9]*\) ECHEC.*/\1/p' <<<"$res")
  if [ -z "$res" ]; then
    RECAP+=("$(printf '%-22s %s' "$1" 'AUCUN RESULTAT (arret ?)')"); TOTAL_KO=$((TOTAL_KO + 1))
  else
    RECAP+=("$(printf '%-22s %4s OK %4s ECHEC' "$1" "$ok" "$ko")"); TOTAL_KO=$((TOTAL_KO + ko))
  fi
  printf '%-22s %s\n' "$1" "${res:-AUCUN RESULTAT}"
}

for u in $UNITS; do want "$u" || continue; php $D/$u.php > "$OUT/$u.txt" 2>&1; record "$u" "$OUT/$u.txt"; done
for g in $GRANTS; do
  want "grants-$g" || want "test-grants-$g" || [ "${#PICK[@]}" -eq 0 ] || continue
  for p in game hq; do
    php $D/test-grants-$g.php $p > "$OUT/grants-$g-$p.txt" 2>&1; rc=$?
    nok=$(grep -c -E '^\[(game|hq)\] .* OK$' "$OUT/grants-$g-$p.txt"); nko=$(grep -c -E '^\[(game|hq)\] .* ECHEC( |$)' "$OUT/grants-$g-$p.txt")
    # 0.2-7 : un test qui ne demarre pas (code 2, ARRET) ou qui plante n'est plus compte comme vert
    [ "$rc" -ge 2 ] && { echo "ECHEC  le test ne s'est pas execute jusqu'au bout (code $rc)" >> "$OUT/grants-$g-$p.txt"; nko=$((nko + 1)); }
    echo "=== Resultat : $nok OK, $nko ECHEC" >> "$OUT/grants-$g-$p.txt"; record "grants-$g ($p)" "$OUT/grants-$g-$p.txt"
  done
done
for s in $SUITES; do
  want "$s" || continue
  timeout 1200 bash <(sed 's/\r$//' $D/$s.sh) > "$OUT/$s.txt" 2>&1
  record "$s" "$OUT/$s.txt"
done

echo
echo "================ RECAPITULATIF ($(hostname), $(date -u '+%Y-%m-%d %H:%M') UTC)"
printf '%s\n' "${RECAP[@]}"
if [ "$TOTAL_KO" -eq 0 ]; then
  echo "=== TOUT EST VERT"
else
  echo "=== $TOTAL_KO ECHEC(S). Detail : grep -h '^ECHEC' $OUT/*.txt"
fi
echo "(sorties completes : $OUT)"
[ "$TOTAL_KO" -eq 0 ]
