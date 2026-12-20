# Test de restauration de la base (lot 0.2-6)

**But.** Prouver qu'une sauvegarde vzdump du conteneur de la base (101) se restaure, que MariaDB y redémarre après une copie à chaud, et que les données restaurées sont intègres. Cela couvre le critère « sauvegarde et restauration testées » du cahier V1.5 (§14 Alpha 0.1a, §17.10).

Les données intègres, ce sont les trois chaînes signées :
- le registre du métal des joueurs ;
- le registre des guildes ;
- le journal d'audit du HQ.

Chacune doit se vérifier et être exactement le début de celle de la production.

**Ce que ce test ne change pas.** Aucune sauvegarde n'est ajoutée : le vzdump du samedi reste la seule sauvegarde de la base, comme décidé le 19/12. Le conteneur de production n'est ni arrêté, ni modifié, ni redémarré.

**Principe de sécurité.** La copie est restaurée sous un numéro de test (9000 à 9999). Toutes ses interfaces réseau sont retirées **avant** son premier démarrage. Sans cela, elle démarrerait avec l'adresse et l'identité réseau de la production. Les données sortent par `pct pull` (copie du conteneur vers l’hôte, sans réseau), puis sont vérifiées hors ligne sur web-vm-01 avec les clés de la production. Ces clés ne quittent jamais web-vm-01.

**Prérequis vérifié.** La sauvegarde des trois clés a été faite et vérifiée le 17/12 (`void-keys.sh verify` : 3 × identique). Sans `LEDGER_KEY` ni `HQ_AUDIT_KEY`, une base restaurée ne se vérifierait pas.

**Quand.** Hors des samedis 10:00 et 21:00 : la restauration lit le stockage des sauvegardes.

## Outils

| Fichier du dépôt | Où il sert |
|---|---|
| `tools/restauration/pve-restore-test.sh` | hôte Proxmox (pve-gen8), root |
| `server/database/tests/export-chaines.sh` | dans la copie restaurée (poussé par le script), puis sur web-vm-01 pour la production |
| `server/database/tests/verify-export.php` | web-vm-01, root : vérification hors ligne, aucune connexion à la base |
| `server/database/tests/test-24.sh` | web-vm-01 : éprouve ces outils sur la vraie base (fait partie de `run-all.sh`) |

**Avant de commencer, `test-24` doit être vert** : il prouve que l'export et la vérification fonctionnent sur la production elle-même.

## Étape 1. Poste : copier les deux scripts sur l'hôte Proxmox

WinSCP, connexion root à pve-gen8. Créez le dossier `/root/void-restore`, puis copiez-y :
- `C:\Dev\void-station\tools\restauration\pve-restore-test.sh`
- `C:\Dev\void-station\server\database\tests\export-chaines.sh`

## Étape 2. pve-gen8 (root) : choisir la sauvegarde

```
chmod 700 /root/void-restore /root/void-restore/*.sh
bash /root/void-restore/pve-restore-test.sh sauvegardes 101
```

- **Attendu :** la liste des sauvegardes du conteneur 101, avec leur volume (`NAS-Backup:backup/vzdump-lxc-101-…` ou `Sauvegardes-HDD2To:…`), puis les stockages qui acceptent un conteneur, avec leur place libre.
- **Arrêt :** aucune sauvegarde listée.

Prenez la plus récente, puis examinez sa configuration :

```
bash /root/void-restore/pve-restore-test.sh examiner VOLUME
```

- **Attendu :** `=== RESTAURABLE`. Les interfaces `net0…` sont annoncées « sera RETIRE ».
- **Arrêt :** une ligne `REFUS` (point de montage lié à l'hôte, ligne `lxc.` brute, périphérique). Ne restaurez pas : envoyez-moi la sortie.

## Étape 3. pve-gen8 : restaurer sans réseau

```
bash /root/void-restore/pve-restore-test.sh restaurer VOLUME 9101 STOCKAGE
pct config 9101
```

- `STOCKAGE` : celui du disque d'origine, affiché par l'étape 2 (probablement `local-zfs`).
- **Attendu :** `=== RESTAURE : conteneur 9101, sans reseau, arrete`. Dans `pct config 9101` : aucune ligne `net`, `onboot: 0`, `hostname: void-restore-test`, une description qui commence par `VOID-RESTORE-TEST`.
- **Arrêt :** tout autre message. Ne démarrez pas le conteneur. Supprimez-le avec `pct destroy 9101 --purge 1` et envoyez-moi la sortie.

## Étape 4. pve-gen8 : démarrer la copie, contrôler MariaDB, exporter

```
bash /root/void-restore/pve-restore-test.sh verifier 9101
```

**Attendu :**
- `aucune interface reseau dans la copie (seulement lo)` ;
- `MariaDB demarre dans la copie` ;
- les lignes de reprise d'InnoDB (« crash recovery » est normal après une copie à chaud) ;
- `aucune erreur ni corruption` ;
- le résumé de l'export, dont `check_tables=… 0 statut(s) non OK, 0 erreur(s)` ;
- `=== VERIFIEE ET EXPORTEE : /root/void-restore/export-restaure-9101-….tar` et son sha256.

La copie est arrêtée à la fin.

**Arrêt :** `MariaDB ne demarre pas`, `ATTENTION erreur ou corruption`, ou des tables non OK. Envoyez-moi la sortie et `/root/void-restore/verif-9101-…/mariadb.log`. La copie reste là pour examen.

**À noter pour le compte rendu** (temps et point de retour réels) :
- dans la sortie, la `derniere_migration` (probablement `016_security` pour la sauvegarde de 21:00 du 19/12) ;
- les dates `dernier_mouvement_registre` et `derniere_entree_audit` ;
- la durée des étapes 3 et 4.

## Étape 5. Poste : porter l'export sur web-vm-01

WinSCP, en mode **binaire** :
1. de pve-gen8 `/root/void-restore/export-restaure-9101-….tar` vers le poste ;
2. du poste vers web-vm-01 `/home/admddurand/lot/`.

Comparez le sha256 (`Get-FileHash`) avec celui de l'étape 4.

## Étape 6. web-vm-01 (`su -`) : vérifier la copie et la comparer à la production

```
install -d -m 700 /root/void-restore
tar -xf /home/admddurand/lot/export-restaure-9101-*.tar -C /root/void-restore && mv /root/void-restore/void-export /root/void-restore/restaure
MYSQL_CMD="mariadb --defaults-extra-file=/root/.void-migrate.cnf" bash /var/www/voidstation.shendow.fr/database/tests/export-chaines.sh /root/void-restore/prod
php /var/www/voidstation.shendow.fr/database/tests/verify-export.php /root/void-restore/restaure /root/void-restore/prod
```

**Attendu :**
- pour la COPIE : `fichiers de l'export intacts`, `registre des joueurs : N chaine(s) … conformes`, `aucun solde negatif` et `journal d'audit du HQ : … conformes`. Un `INFO … pas de registre des guildes` est normal si la sauvegarde est antérieure à la migration 018 ;
- les mêmes lignes pour la PRODUCTION ;
- pour la comparaison : `identiques au debut de la production`, `aucun compte reel de la copie absent de la production` (les comptes de test supprimés depuis sont admis) et `journal d'audit : les N entree(s) de la copie sont le debut exact de la production` ;
- `=== Resultat : N OK, 0 ECHEC`.

**Arrêt :** un `ECHEC`, ou un `ARRET`. Ne supprimez rien et envoyez-moi la sortie complète.

## Étape 7. Nettoyage (après un résultat vert)

pve-gen8 :

```
bash /root/void-restore/pve-restore-test.sh nettoyer 9101    # demande de taper 9101 : suppression définitive de la copie de test
rm -f /root/void-restore/export-restaure-9101-*.tar
rm -rf /root/void-restore/verif-9101-*
```

web-vm-01 :

```
rm -rf /root/void-restore
rm -f /home/admddurand/lot/export-restaure-9101-*.tar
```

Les exports contiennent le journal d'audit du HQ : pseudos du personnel, adresses IP et navigateurs. Ils ne doivent rester sur aucune machine, ni sur le poste. Supprimez aussi la copie de l'étape 5 sur le poste.

## Retour arrière

Rien n'est modifié en production. En cas de doute à n'importe quelle étape : `pct stop 9101`, puis `pct destroy 9101 --purge 1`. Le conteneur 101 n'est jamais touché par ces commandes. Le script ne lit que la liste de ses sauvegardes.

## Ce que le test prouve, et ce qu'il ne prouve pas

**Prouvé** (après une sortie verte) :
- la sauvegarde se restaure ;
- MariaDB redémarre après la copie à chaud ;
- toutes les tables passent CHECK TABLE ;
- les trois chaînes signées sont intègres et identiques au début de la production ;
- on connaît le point de retour réel (date de la sauvegarde) et la durée de l'opération.

**Non prouvé :**
- une bascule réelle de la production sur la copie (ce test n'en fait pas) ;
- les fichiers hors base (code : Git et `deploy-lot` ; `.env` et clés : `void-keys.sh`) ;
- les données écrites depuis la sauvegarde : jusqu'à une semaine, limite connue et acceptée le 19/12.
