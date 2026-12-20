#!/bin/bash
# Lot 0.2-6 : outils du test de restauration de la base (export-chaines.sh, verify-export.php), eprouves sur la vraie base AVANT
# de s'en servir sur une copie restauree. Prouve que :
#   - l'export de la production se verifie hors ligne (aucune connexion a la base), avec le meme verdict que Ledger::verify ;
#   - une copie plus ancienne est reconnue comme le debut exact de la production (et les comptes de test supprimes depuis sont admis) ;
#   - une ecriture modifiee, supprimee ou une signature fausse est detectee, meme si l'export est reecrit de facon coherente ;
#   - un fichier d'export modifie apres coup est detecte (SHA256SUMS) ; un compte reel absent de la production aussi.
# A lancer en root sur web-vm-01 (PATH avec /usr/sbin, comme apres "su -") :
#   bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/test-24.sh)
# Lecture seule pour la production, sauf un compte zz_test_* (quelques ecritures au registre), supprime a la fin.
# Les exports (donnees du personnel dans le journal d'audit) sont ecrits sous /root/void-db et effaces a la fin.
set -u
V=/var/www/voidstation.shendow.fr
M="mariadb --defaults-extra-file=/root/.void-migrate.cnf"
LCLI="php $V/database/tests/ledger-cli.php"
EXP="$V/database/tests/export-chaines.sh"
VER="php $V/database/tests/verify-export.php"
mkdir -p /root/void-db && chmod 700 /root/void-db
T=$(mktemp -d /root/void-db/t.XXXXXX)
OK=0; KO=0

command -v runuser >/dev/null || { echo "runuser introuvable : ouvrez le shell root avec \"su -\" - STOP"; exit 1; }
LINT=$(find $V/app $V/hq $V/database/tests -name '*.php' -exec php -l {} \; 2>&1 | grep -v '^No syntax errors')
[ -z "$LINT" ] || { echo "ERREUR DE SYNTAXE DANS LE CODE DEPLOYE - STOP :"; echo "$LINT"; exit 1; }
[ "$(php $V/database/tests/check-load.php 2>&1)" = OK ] || { echo "UNE CLASSE NE SE CHARGE PAS - STOP"; exit 1; }
[ -s "$EXP" ] && bash -n "$EXP" && [ -s $V/database/tests/verify-export.php ] || { echo "export-chaines.sh ou verify-export.php absent ou invalide (lot 0.2-6 non deploye) - STOP"; exit 1; }
sql() { $M -N -e "SET time_zone = '+00:00'; $1"; }
[ "$(sql "SELECT 1")" = 1 ] || { echo "base injoignable - STOP"; exit 1; }

cleanup() {
  sql "DELETE FROM ledger_entries WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_x%');
       DELETE FROM wallets WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_x%');
       DELETE FROM stations WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'zz\_test\_x%');
       DELETE FROM users WHERE username LIKE 'zz\_test\_x%';"
  rm -rf "$T"
  echo "=== Resultat : $OK OK, $KO ECHEC"
  echo "--- nettoyage fait ; restes : comptes zz_test_x* $(sql "SELECT COUNT(*) FROM users WHERE username LIKE 'zz\_test\_x%'") ; exports effaces"
}
trap cleanup EXIT
cleanup >/dev/null 2>&1; mkdir -p "$T"; chmod 700 "$T"

yn() { if "$@"; then echo oui; else echo non; fi; }
check() {
  if [ "$2" = "$3" ]; then OK=$((OK+1)); printf 'OK     %s\n' "$1"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu : %s ; obtenu : %s)\n' "$1" "$2" "$3"; fi
}
export_to() { MYSQL_CMD="$M" bash "$EXP" "$1" > "$T/export-$(basename "$1").log" 2>&1; }
verdict() { $VER "$@" > "$T/v.out" 2>&1; echo $?; }
has() { grep -q -- "$1" "$T/v.out"; }
resum() { (cd "$1" && sha256sum ./*.jsonl ./meta.txt > SHA256SUMS); }   # reecrit les empreintes (falsification « coherente »)
# Modifie une ligne JSON d'un fichier d'export : jphp FICHIER 'condition sur $r' 'modification de $r'  (supprimer : $r = null)
jphp() {
  php -r '$f=$argv[1];$out=[];$n=0;foreach(file($f,FILE_IGNORE_NEW_LINES) as $l){$r=json_decode($l,true);
    if($n===0 && ('"$2"')){'"$3"';$n=1;} if($r!==null)$out[]=json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
    file_put_contents($f,$out===[]?"":implode("\n",$out)."\n");echo $n;' "$1"
}

echo "=== Lot 0.2-6 : verification hors ligne des chaines signees ($(hostname))"
HASH=$(php -r 'echo password_hash("Un-Mot-De-Passe-Solide-42", PASSWORD_ARGON2ID);')
sql "INSERT INTO users (username, email, password_hash, status, email_verified_at) VALUES ('zz_test_xa', 'zz_test_xa@example.com', '$HASH', 'active', UTC_TIMESTAMP()),
     ('zz_test_xb', 'zz_test_xb@example.com', '$HASH', 'active', UTC_TIMESTAMP())"
A=$(sql "SELECT id FROM users WHERE username='zz_test_xa'"); B=$(sql "SELECT id FROM users WHERE username='zz_test_xb'")
$LCLI open $A >/dev/null; $LCLI open $B >/dev/null
$LCLI apply $A 7 adjustment "zz-test-$A-x1" >/dev/null

# ===================================================== 1. Export de la production et verification hors ligne
export_to "$T/old"
check "export de la base : fait, empreintes ecrites, dossier en mode 700" "oui/oui/700" \
  "$(yn grep -q 'EXPORT FAIT' "$T/export-old.log")/$(yn test -s "$T/old/SHA256SUMS")/$(stat -c %a "$T/old")"
check "export refuse si le dossier existe deja (aucun ecrasement)" "1/oui" \
  "$(MYSQL_CMD="$M" bash "$EXP" "$T/old" >/dev/null 2>&1; echo $?)/$(yn test -s "$T/old/ledger.jsonl")"
RC=$(verdict "$T/old")
check "verification hors ligne de la production : conforme (code 0), 0 ECHEC" "0/oui" "$RC/$(yn has '=== Resultat : [0-9]* OK, 0 ECHEC')"
NREAL=$(sql "SELECT COUNT(*) FROM wallets")
check "... le verificateur a rejoue autant de chaines de joueurs qu'il y a de portefeuilles ($NREAL)" oui \
  "$(yn has "registre des joueurs : $NREAL chaine(s)")"
check "... meme verdict que Ledger::verify sur la vraie base (comptes de test du jour)" "CLEAN/CLEAN" "$($LCLI verify $A)/$($LCLI verify $B)"
check "... aucune connexion a la base : verify-export.php ne contient aucune requete" 0 \
  "$(grep -c -E 'Db::|new PDO|mysqli' $V/database/tests/verify-export.php)"

# ===================================================== 2. Copie plus ancienne : le debut exact de la production
$LCLI apply $A 5 adjustment "zz-test-$A-x2" >/dev/null; $LCLI apply $A -3 adjustment "zz-test-$A-x3" >/dev/null
sql "DELETE FROM ledger_entries WHERE user_id=$B; DELETE FROM wallets WHERE user_id=$B; DELETE FROM stations WHERE user_id=$B; DELETE FROM users WHERE id=$B"
export_to "$T/prod"
RC=$(verdict "$T/old" "$T/prod")
check "copie anterieure comparee a la production : conforme (code 0)" 0 "$RC"
check "... chaines de la copie identiques au debut de la production, dont au moins une qui a grandi (zz_test_xa)" oui \
  "$(yn grep -qE 'identiques au debut de la production \([1-9][0-9]* ont grandi' "$T/v.out")"
check "... compte de test supprime depuis la copie : admis et signale (« normal »)" oui "$(yn has 'compte(s) de test supprime(s) depuis : normal')"
check "... journal d'audit de la copie = debut exact de celui de la production" oui "$(yn has "journal d'audit : les [0-9]* entree(s) de la copie sont le debut exact")"

# ===================================================== 3. Falsifications detectees
cp -a "$T/old" "$T/m1"
check "falsification preparee : le montant d'une ecriture de zz_test_xa passe de 7 a 70" 1 \
  "$(jphp "$T/m1/ledger.jsonl" '(int)$r["user_id"]==='$A' && (int)$r["delta"]===7' '$r["delta"]=70;$r["balance_after"]=(int)$r["balance_after"]+63')"
RC=$(verdict "$T/m1")
check "... fichier modifie sans recalculer les empreintes : detecte (SHA256SUMS)" "1/oui" "$RC/$(yn has 'ECHEC  COPIE : fichiers de l.export intacts')"
resum "$T/m1"; RC=$(verdict "$T/m1")
check "... empreintes recalculees (falsification coherente) : signature fausse detectee (hmac@ du joueur)" "1/oui" "$RC/$(yn grep -qE "joueur $A : .*hmac@" "$T/v.out")"

cp -a "$T/prod" "$T/m2"
jphp "$T/m2/ledger.jsonl" '(int)$r["user_id"]==='$A' && (int)$r["seq"]===2' '$r=null' >/dev/null; resum "$T/m2"
RC=$(verdict "$T/m2")
check "ecriture supprimee au milieu d'une chaine : detectee (trou de numero et empreinte precedente)" "1/oui" \
  "$RC/$(yn grep -qE "joueur $A : .*(seq_gap|prev_hash)@3" "$T/v.out")"

cp -a "$T/old" "$T/m3"
jphp "$T/m3/wallets.jsonl" '(int)$r["user_id"]==='$A '$r["metal"]=(int)$r["metal"]+1' >/dev/null; resum "$T/m3"
RC=$(verdict "$T/m3")
check "portefeuille modifie hors registre (+1) : detecte (wallet_balance)" "1/oui" "$RC/$(yn grep -qE "joueur $A : .*wallet_balance" "$T/v.out")"

cp -a "$T/old" "$T/m4"
if [ "$(wc -l < "$T/m4/audit.jsonl")" -ge 1 ]; then
  jphp "$T/m4/audit.jsonl" 'true' '$r["action"]=$r["action"]."x"' >/dev/null; resum "$T/m4"
  RC=$(verdict "$T/m4")
  check "journal d'audit : une entree modifiee (action) est detectee (hmac@)" "1/oui" "$RC/$(yn grep -qE "ECHEC  COPIE : journal d'audit du HQ.*hmac@" "$T/v.out")"
else
  echo "       (journal d'audit vide : controle non joue)"
fi

cp -a "$T/prod" "$T/m5"
jphp "$T/m5/ledger.jsonl" '(int)$r["user_id"]==='$A' && (int)$r["seq"]===2' '$r["entry_hash"]=str_repeat("a",64)' >/dev/null; resum "$T/m5"
RC=$(verdict "$T/old" "$T/m5")
check "production qui ne prolonge pas la copie (empreinte differente au numero 2) : detectee a la comparaison" "1/oui" \
  "$RC/$(yn grep -qE "ECHEC  registre des joueurs : .*joueur $A @2" "$T/v.out")"

REAL=$(php -r '$t=[];foreach(file($argv[1]) as $l){$u=json_decode($l,true);$t[$u["id"]]=$u["test"];}foreach(file($argv[2]) as $l){$e=json_decode($l,true);if(($t[$e["user_id"]]??1)==0){echo $e["user_id"];break;}}' "$T/old/users.jsonl" "$T/old/ledger.jsonl")
if [ -n "$REAL" ]; then
  cp -a "$T/prod" "$T/m6"
  php -r '$f=$argv[1];$o=[];foreach(file($f,FILE_IGNORE_NEW_LINES) as $l){$e=json_decode($l,true);if((int)$e["user_id"]!==(int)$argv[2])$o[]=$l;}file_put_contents($f,$o?implode("\n",$o)."\n":"");' "$T/m6/ledger.jsonl" "$REAL"
  php -r '$f=$argv[1];$o=[];foreach(file($f,FILE_IGNORE_NEW_LINES) as $l){$e=json_decode($l,true);if((int)$e["user_id"]!==(int)$argv[2])$o[]=$l;}file_put_contents($f,$o?implode("\n",$o)."\n":"");' "$T/m6/wallets.jsonl" "$REAL"
  resum "$T/m6"
  RC=$(verdict "$T/old" "$T/m6")
  check "compte REEL de la copie absent de la production : detecte" "1/oui" "$RC/$(yn grep -qE "ECHEC  registre des joueurs : aucun compte reel.*absents : .*$REAL" "$T/v.out")"
else
  echo "       (aucun compte reel avec un registre : controle « compte reel absent » non joue)"
fi

# ===================================================== 4. Arret net
check "dossier inexistant : arret net (code 2), pas de verdict" "2/non" "$($VER "$T/inexistant" > "$T/v.out" 2>&1; echo $?)/$(yn has '=== Resultat')"
check "le code 0 n'est rendu qu'avec « 0 ECHEC » : l'export abime (JSON illisible) arrete net" 2 \
  "$(cp -a "$T/old" "$T/m7"; echo 'pas du json' >> "$T/m7/ledger.jsonl"; $VER "$T/m7" >/dev/null 2>&1; echo $?)"
