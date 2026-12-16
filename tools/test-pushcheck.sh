#!/bin/bash
# Tests de tools/pushcheck.sh et des hooks, sur un depot jetable et un faux GitHub (depot nu local).
set -u
SRC=$(cd "$(dirname "$0")/.." && pwd)
W=$(mktemp -d); trap 'rm -rf "$W"' EXIT
OK=0; KO=0
t() { # description attendu(0|1) commande...
  local d=$1 exp=$2; shift 2
  local out rc; out=$("$@" 2>&1); rc=$?
  if { [ "$exp" = 0 ] && [ $rc -eq 0 ]; } || { [ "$exp" = 1 ] && [ $rc -ne 0 ]; }; then OK=$((OK+1)); printf 'OK     %s\n' "$d"
  else KO=$((KO+1)); printf 'ECHEC  %s (attendu code %s, obtenu %s)\n%s\n' "$d" "$exp" "$rc" "$(printf '%s' "$out" | head -n 8 | sed 's/^/        /')"; fi
}
leak() { # description motif  commande... : la sortie ne doit PAS contenir le motif (jamais de valeur secrete affichee)
  local d=$1 pat=$2; shift 2
  local out; out=$("$@" 2>&1)
  if printf '%s' "$out" | grep -q -- "$pat"; then KO=$((KO+1)); printf 'ECHEC  %s : la valeur est affichee !\n' "$d"; else OK=$((OK+1)); printf 'OK     %s\n' "$d"; fi
}
has() { local d=$1 pat=$2; shift 2; local out; out=$("$@" 2>&1); if printf '%s' "$out" | grep -q -- "$pat"; then OK=$((OK+1)); printf 'OK     %s\n' "$d"; else KO=$((KO+1)); printf 'ECHEC  %s (motif absent : %s)\n%s\n' "$d" "$pat" "$(printf '%s' "$out" | head -n 6 | sed 's/^/        /')"; fi; }

# depot de travail + faux GitHub
git init -q --bare "$W/github.git"
git init -q -b main "$W/repo"; cd "$W/repo"
git config user.name "Test"; git config user.email "dorian@exemple.test"
mkdir -p tools .githooks server/app server/database/tests server/public/assets
cp "$SRC/tools/pushcheck.sh" tools/; cp "$SRC/.githooks/"* .githooks/; cp "$SRC/.pushcheck-ignore" .
git config core.hooksPath .githooks
git remote add origin "$W/github.git"
echo "# base" > README.md; git add -A
t "commit initial propre : accepte" 0 git commit -q -m "base"
t "premier envoi propre : accepte" 0 git push -q -u origin main

K64=$(printf 'ab12cd34%.0s' 1 2 3 4 5 6 7 8)   # 64 caracteres hexadecimaux
stage() { mkdir -p "$(dirname "$1")"; printf '%s\n' "$2" > "$1"; git add -f "$1"; }
unstage() { git reset -q HEAD -- "$1" 2>/dev/null; rm -f "$1"; }

echo "=== regles de contenu (commit)"
stage server/app/a.php '<?php $db = "10.72.20.101";'
t "IP privee 10.x : bloquee" 1 bash tools/pushcheck.sh staged
leak "IP privee : la valeur n'est pas affichee" "10.72.20.101" bash tools/pushcheck.sh staged
t "hook pre-commit : bloque le commit" 1 git commit -q -m "ip"
unstage server/app/a.php
stage server/app/a.php '<?php $db = "192.0.2.10"; // plage de documentation'; t "IP de documentation 192.0.2.x : acceptee" 0 bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/a.php 'host 192.168.1.20'; t "IP 192.168.x : bloquee" 1 bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/a.php 'host 172.20.5.9'; t "IP 172.20.x : bloquee" 1 bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/a.php 'host 172.15.5.9 version 3.10.72.20.1'; t "172.15.x et suite de chiffres qui n'est pas une IP : acceptees" 0 bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/a.php "const k = '$K64';"; t "cle de 64 hexadecimaux : bloquee" 1 bash tools/pushcheck.sh staged
leak "cle hexadecimale : la valeur n'est pas affichee" "ab12cd34" bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/a.php "GENESIS = '$(printf '0%.0s' $(seq 1 64))';"; t "constante de 64 zeros (genese de l'audit) : acceptee" 0 bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/a.php 'LEDGER_KEY=abcdef0123456789abcdef'; t "LEDGER_KEY avec valeur : bloquee" 1 bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/a.php "grep -q '^LEDGER_KEY=[a-f0-9]\\{64\\}\$' \$V/config/.env; printf 'HQ_ENC_KEY=%s\\n' \"\$K\"; LEDGER_KEY=\$K1"
t "LEDGER_KEY dans une expression de test (motif, %s, variable) : acceptee" 0 bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/a.php 'HQ_AUDIT_KEY = "zzzzzzzzzzzzzzzzzzzz"'; t "HQ_AUDIT_KEY avec espaces autour du = : bloquee" 1 bash tools/pushcheck.sh staged; unstage server/app/a.php
stage server/app/k.txt '-----BEGIN OPENSSH PRIVATE KEY-----'; t "bloc de cle privee : bloque" 1 bash tools/pushcheck.sh staged; unstage server/app/k.txt
stage server/database/g.sql "CREATE USER 'a'@'h' IDENTIFIED BY 'S3cretPassw0rd';"; t "mot de passe SQL en clair : bloque" 1 bash tools/pushcheck.sh staged
leak "mot de passe SQL : la valeur n'est pas affichee" "S3cretPassw0rd" bash tools/pushcheck.sh staged; unstage server/database/g.sql
stage server/database/g.sql "CREATE USER 'a'@'@WEB_VM1@' IDENTIFIED BY '@DB_PASS@';"; t "mot de passe SQL remplace par un marqueur : accepte" 0 bash tools/pushcheck.sh staged; unstage server/database/g.sql
stage server/database/g.sql "ALTER USER 'a'@'h' IDENTIFIED BY 'CHANGE_ME';"; t "mot de passe SQL « CHANGE_ME » : accepte" 0 bash tools/pushcheck.sh staged; unstage server/database/g.sql
stage server/app/b.js 'const token = "abcdefghijkl1234";'; has "valeur litterale suspecte hors tests : avertissement" "ATTENTION" bash tools/pushcheck.sh staged
t "avertissement : non bloquant" 0 bash tools/pushcheck.sh staged; unstage server/app/b.js
stage server/database/tests/t.sh 'req POST /x "password=mauvais-mot-de-passe-xx"; PW="abcdefghijklmnop"; token="abcdefghijkl1234"'; t "valeurs de test dans database/tests : acceptees, sans avertissement" 0 bash tools/pushcheck.sh staged
has "tests : aucun avertissement" "0 attention" bash tools/pushcheck.sh staged; unstage server/database/tests/t.sh
stage server/public/assets/index-abc.js "var x='$K64'; var ip='10.1.2.3';"; t "fichiers generes (assets) : non analyses" 0 bash tools/pushcheck.sh staged; unstage server/public/assets/index-abc.js

echo "=== regles sur les noms de fichiers"
stage config/game/.env 'A=1';            t ".env : bloque" 1 bash tools/pushcheck.sh staged; unstage config/game/.env
stage .env.example 'A=';                  t ".env.example : accepte" 0 bash tools/pushcheck.sh staged; unstage .env.example
stage void-keys-20261215-1619.enc 'x';    t "sauvegarde chiffree des cles : bloquee" 1 bash tools/pushcheck.sh staged; unstage void-keys-20261215-1619.enc
stage server/app/cron.php.avant-0.1b 'x'; t "copie .avant-* : bloquee" 1 bash tools/pushcheck.sh staged; unstage server/app/cron.php.avant-0.1b
stage backup.sql.gz 'x';                  t "dump .sql.gz : bloque" 1 bash tools/pushcheck.sh staged; unstage backup.sql.gz
stage .void-migrate.cnf 'x';              t "fichier .cnf (identifiants MariaDB) : bloque" 1 bash tools/pushcheck.sh staged; unstage .void-migrate.cnf
stage void-source.zip 'x';                has "archive .zip : avertissement" "ATTENTION" bash tools/pushcheck.sh staged
t "archive : non bloquante" 0 bash tools/pushcheck.sh staged; unstage void-source.zip

echo "=== exceptions versionnees"
stage docs/vecteur.md "vecteur de test : $K64"; t "cle hex dans la doc : bloquee" 1 bash tools/pushcheck.sh staged
printf 'hex-key\t^docs/vecteur\\.md$\tvecteur de test\n' >> .pushcheck-ignore
t "exception ciblee (fichier + contenu) : acceptee" 0 bash tools/pushcheck.sh staged
stage docs/autre.md "vecteur de test : $K64"; t "meme contenu dans un AUTRE fichier : toujours bloque" 1 bash tools/pushcheck.sh staged
unstage docs/autre.md; unstage docs/vecteur.md; git checkout -q -- .pushcheck-ignore 2>/dev/null || cp "$SRC/.pushcheck-ignore" .pushcheck-ignore

echo "=== hook pre-commit"
echo "ok" > clean.txt; git add clean.txt; t "commit propre : accepte" 0 git commit -q -m "propre"
stage server/app/a.php '$ip = "10.9.9.9";'
t "commit avec IP privee : refuse" 1 git commit -q -m "ip"
t "contournement explicite --no-verify : possible (dernier recours)" 0 git commit -q --no-verify -m "ip force"

echo "=== hook pre-push (le commit force plus haut contient une IP privee)"
has "push : le commit force est rattrape avant publication" "BLOQUANT" git push origin main
t "push bloque : rien n'est parti" 1 git push -q origin main
[ "$(git -C "$W/github.git" rev-list --count main)" = 1 ] && { OK=$((OK+1)); echo "OK     le faux GitHub n'a recu aucun commit en plus"; } || { KO=$((KO+1)); echo "ECHEC  le faux GitHub a recu des commits"; }
# on corrige par un NOUVEAU commit : mais l'ancien commit reste dans l'historique et doit toujours bloquer
printf '$ip = "192.0.2.9";\n' > server/app/a.php; git add -f server/app/a.php; git commit -q -m "corrige"
t "secret ajoute puis retire dans un commit suivant : toujours bloque (historique public)" 1 git push -q origin main
# reecriture locale (non publiee) : on peut nettoyer avant l'envoi
git reset -q --hard HEAD~2; echo "x" > clean2.txt; git add clean2.txt; git commit -q -m "apres reset"
t "apres nettoyage local (reset), l'envoi passe" 0 git push -q origin main
[ "$(git -C "$W/github.git" rev-list --count main)" = 3 ] && { OK=$((OK+1)); echo "OK     le faux GitHub a bien 3 commits"; } || { KO=$((KO+1)); echo "ECHEC  nombre de commits inattendu sur le faux GitHub : $(git -C "$W/github.git" rev-list --count main)"; }

echo "=== protections de l'historique public"
git commit -q --allow-empty -m "A"; git push -q origin main
git reset -q --hard HEAD~1; git commit -q --allow-empty -m "B (histoire differente)"
t "push force (historique reecrit) : refuse" 1 git push -q --force origin main
has "push force : message explicite" "REECRITE" git push --force origin main
t "suppression de la branche distante : refusee" 1 git push -q origin :main
git fetch -q origin; git reset -q --hard origin/main
echo "$W" > /dev/null
git tag -a v0.1x -m "etiquette annotee"; t "push avec --follow-tags : accepte" 0 git push -q origin main --follow-tags
[ -n "$(git -C "$W/github.git" tag -l v0.1x)" ] && { OK=$((OK+1)); echo "OK     l'etiquette annotee est partie avec le push"; } || { KO=$((KO+1)); echo "ECHEC  etiquette absente du distant"; }

echo "=== depot distant attendu et identite"
git config pushcheck.urlPattern 'github\.com[:/]TheArion28/void-station'
echo "y" > y.txt; git add y.txt; git commit -q -m "y"
t "depot distant different de pushcheck.urlPattern : refuse" 1 git push -q origin main
git config --unset pushcheck.urlPattern
has "sans liste d'adresses : l'identite publiee est affichee" "identite publiee" git push origin main
git commit -q --allow-empty -m "z"; git config pushcheck.allowedEmail "autre@exemple.test"
t "adresse e-mail hors liste : refusee" 1 git push -q origin main
git config --add pushcheck.allowedEmail "dorian@exemple.test"
t "adresse e-mail dans la liste : acceptee" 0 git push -q origin main
git config --unset-all pushcheck.allowedEmail

echo "=== fichier volumineux"
head -c 11000000 /dev/urandom > big.bin; git add big.bin; git commit -q -m "gros" --no-verify
t "fichier de plus de 10 Mo : refuse a l'envoi" 1 git push -q origin main
git reset -q --hard HEAD~1

echo "=== plusieurs commits : chacun est controle"
echo "1" > m1.txt; git add m1.txt; git commit -q -m m1
printf 'k="%s"\n' "$K64" > m2.txt; git add -f m2.txt; git commit -q --no-verify -m m2
git rm -q -f m2.txt; git commit -q -m m3
echo "2" > m4.txt; git add m4.txt; git commit -q -m m4
has "cle ajoutee au milieu d'une serie, retiree ensuite : retrouvee" "hex-key" git push origin main
t "la serie est refusee en entier" 1 git push -q origin main

echo; echo "=== Resultat : $OK OK, $KO ECHEC"
[ $KO -eq 0 ]
