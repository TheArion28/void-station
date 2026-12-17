# Travailler avec Git local et GitHub

Ce document décrit comment un lot de développement passe du poste de travail à GitHub, sans jamais publier de secret.

## Principe

- **Un seul dépôt de travail** (le dossier de développement). Sa branche `main` suit `origin/main` sur GitHub.
- **L'historique publié ne se réécrit jamais.** Une erreur se corrige par un nouveau commit, jamais par `--force`.
- **Deux contrôles automatiques** (hooks Git) vérifient ce qui part : `pre-commit` avant chaque commit, `pre-push` avant chaque envoi.
- **Les valeurs propres à l'infrastructure** (adresses, clés, mots de passe) ne sont jamais dans le dépôt. Elles vivent sur les serveurs, dans des fichiers hors Git.

## Activation (une seule fois par copie du dépôt)

```powershell
git config core.hooksPath .githooks
git config pushcheck.urlPattern "github\.com[:/]TheArion28/void-station"
git log --format=%ae -n 5          # repérer l'adresse e-mail qui signe tes commits
git config --add pushcheck.allowedEmail "ADRESSE_DES_COMMITS"
git update-index --chmod=+x tools/pushcheck.sh .githooks/pre-commit .githooks/pre-push
bash tools/test-pushcheck.sh       # auto-test : doit finir par « 57 OK, 0 ECHEC »
```

Les réglages `pushcheck.*` sont **locaux** : ils ne sont pas versionnés. À refaire dans chaque nouveau clone.

## Pour chaque lot

```powershell
git status --short                  # attendu : rien (sinon, comprendre pourquoi avant d'aller plus loin)
git pull --ff-only                  # récupérer GitHub s'il a changé ailleurs
# ... extraire le lot, lancer les tests, déployer, valider ...
git add -A
git commit -m "0.1b-8 : description courte"       # pre-commit : contrôle des fichiers préparés
git tag -a v0.1b-8 -m "description"               # facultatif : une étiquette ANNOTÉE par jalon
git push origin main --follow-tags                # pre-push : contrôle de TOUS les commits publiés
git status -sb                                    # attendu : « ## main...origin/main » sans [ahead N]
```

Ne jamais utiliser `git push --tags` : il publie aussi les étiquettes locales. `--follow-tags` n'envoie que les étiquettes annotées des commits publiés.

## Savoir quoi envoyer sur les serveurs

Le dépôt est la source de vérité, mais **un serveur ne doit recevoir que les fichiers modifiés par le lot**, jamais un dossier entier. Après chaque déploiement validé, on mémorise le point atteint :

```powershell
git update-ref refs/deployed/prod HEAD                 # une référence locale, jamais publiée
```

Au lot suivant, la liste exacte des fichiers à envoyer est :

```powershell
git diff --name-only refs/deployed/prod HEAD -- server
```

## Adresses et fichiers de droits

- Les fichiers de droits MariaDB utilisent des **marqueurs** : `@WEB_VM1@` et `@WEB_VM2@`.
- Les vraies adresses sont dans `/root/.void-infra.env` sur le serveur (modèle : `docs/infra.env.example`), propriétaire root, mode 600.
- Application d'un fichier de droits : `server/bin/apply-grants.sh database/grants/NNN_nom.sql` (ajouter `--dry-run` pour voir le SQL rendu sans l'envoyer).
- Dans un exemple ou un test, utiliser les adresses de documentation `192.0.2.x`.
- Les scripts de test lisent `/root/.void-infra.env` s'il existe et ignorent les contrôles de la deuxième machine s'il manque.

## Ce que le contrôle refuse

| Règle | Exemple |
|---|---|
| Adresse IP privée | `10.x.x.x`, `172.16-31.x.x`, `192.168.x.x` |
| Chaîne de 64 caractères hexadécimaux | une clé du registre ou du journal |
| Affectation d'une clé de configuration | `LEDGER_KEY=...`, `HQ_ENC_KEY=...`, `DB_PASS=...` |
| Bloc de clé privée | `-----BEGIN ... PRIVATE KEY-----` |
| Mot de passe SQL en clair | la clause `IDENTIFIED BY` suivie d'une vraie valeur entre apostrophes (les marqueurs sont acceptés) |
| Fichier de secrets ou de sauvegarde | `.env`, `*.enc`, `*.pem`, `*.cnf`, `*.avant-*`, `*.sql.gz` |
| Fichier de plus de 10 Mo | |
| Adresse e-mail non autorisée dans un commit | selon `pushcheck.allowedEmail` |
| Historique réécrit, suppression de branche, mauvais dépôt distant | |

Et il avertit, sans bloquer : valeur littérale suspecte (hors tests), archive ou journal ajouté.

Le contrôle ne lit que les lignes **ajoutées**, mais **dans tous les commits publiés** : une valeur ajoutée puis retirée plus tard est retrouvée, parce que l'historique entier devient public.

Un faux positif se déclare dans `.pushcheck-ignore` (une exception justifiée, limitée à un fichier). `git commit --no-verify` et `git push --no-verify` existent pour les cas exceptionnels : ils désactivent tout contrôle.

## Si un secret a quand même été publié

1. **Remplacer le secret d'abord** (nouvelle clé, nouveau mot de passe), sans attendre. Un secret publié est à considérer comme connu, même après suppression.
2. Retirer ensuite la valeur du code par un nouveau commit.
3. Ne réécrire l'historique publié qu'en dernier recours, et seulement après le point 1 : les copies déjà faites ne disparaissent pas.

## Livrer un lot sur les serveurs (depuis 0.1b-8B)

1. **Poste** : appliquer le lot et compiler le front s'il a changé (`npm run build`, puis copier `dist\assets` et `dist\index.html` vers `server\public`).
2. **Poste** : `node tools/preparer-lot.mjs NOM`.
   - Il retient tout ce qui, sous `server/`, diffère de `refs/deployed/prod`, dans un ordre sûr.
   - Il produit `lot-NOM.tar` et `lot-NOM.sha256` dans `Téléchargements\void-lots`.
3. **WinSCP** : envoyer les deux fichiers dans `/home/admddurand/lot/`. L'archive part en mode **Binaire**.
4. **web-vm-01, root** : base d'abord (`bin/migrate.sh`, `bin/apply-grants.sh`), puis le code.
   - D'abord `bin/deploy-lot.sh …/lot-NOM.tar …/lot-NOM.sha256 --dry-run`, puis la même commande sans `--dry-run`.
   - Le script vérifie, sauvegarde, installe, contrôle, et affiche la commande de retour arrière.
5. **web-vm-01, root** : `bash <(sed 's/\r$//' /var/www/voidstation.shendow.fr/database/tests/run-all.sh)`.
6. **Poste** : commit, étiquette annotée, `git push origin main --follow-tags`, puis `git update-ref refs/deployed/prod HEAD`.

## Limites

- Le contrôle repose sur des motifs : il ne remplace pas un outil dédié (par exemple gitleaks) avant d'ouvrir le dépôt au public.
- Il ne comprend pas le sens d'un fichier : une information sensible écrite en clair dans une documentation passe si elle ne ressemble à aucun motif.
