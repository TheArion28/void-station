# Diagnostic de la configuration hors dépôt (lot 0.2-6)

`server/bin/diag-config.sh` vérifie ce que le dépôt ne contient pas : les fichiers `.env`, le vhost Apache et les dossiers `storage/`.
Il est en **lecture seule** : il ne modifie rien et n'affiche aucune adresse de `BAN_ALLOW` ni aucun secret.

## Lancer

Sur web-vm-01, en root (shell ouvert avec `su -`) :

```
bash /var/www/voidstation.shendow.fr/bin/diag-config.sh
bash /var/www/voidstation.shendow.fr/bin/diag-config.sh --vm2 ADRESSE_DE_WEB_VM_02
bash /var/www/voidstation.shendow.fr/bin/diag-config.sh --ip VOTRE_ADRESSE
```

- Sans `--vm2`, l'adresse de web-vm-02 est lue dans `VM2_SSH` de `/root/.void-infra.env`. Sans les deux, les contrôles de web-vm-02 sont « NON JOUE ».
- Les contrôles de web-vm-02 passent par `ssh root@web-vm-02` sans mot de passe, comme `test-9a.sh`.
- Résultat attendu : `=== Resultat : N OK, 0 ECHEC`. Code de sortie 0 si tout est vert, 1 s'il y a un échec, 2 en cas d'arrêt.

## Ce qui est vérifié, et comment corriger

### 1. `BAN_ALLOW` (adresses jamais bloquées par le blocage automatique)

Un blocage obtenu sur le HQ coupe aussi le jeu : la même adresse est refusée par les deux profils (`IpBan::secondsLeft` ne regarde pas le profil). La ligne doit donc figurer dans **les deux** fichiers, et sur **les deux** machines si `config/` n'est pas copié par lsyncd.

Le diagnostic indique, pour chaque compte actif du HQ, si l'adresse de sa dernière connexion est exemptée. C'est l'adresse que voit le serveur, après `mod_remoteip`. Pour la lire :

```
mariadb --defaults-extra-file=/root/.void-migrate.cnf -N -e "SELECT username, INET6_NTOA(last_login_ip) FROM hq_staff WHERE status='active'"
```

Correction, sur web-vm-01 en root (puis sur web-vm-02 si le diagnostic signale une ligne différente là-bas) :

```
nano /var/www/voidstation.shendow.fr/config/game/.env      # ajouter : BAN_ALLOW=ADRESSE
nano /var/www/voidstation.shendow.fr/config/hq/.env        # la même ligne
```

- Mettez des adresses exactes, séparées par des virgules (50 au plus). Une plage `/24` est ignorée.
- Le `.env` est relu à chaque requête : il n'y a rien à redémarrer. Relancez ensuite le diagnostic.
- Ne mettez jamais ces fichiers dans Git.

### 2. `X-Content-Type-Options: nosniff`

Les réponses PHP l'envoient déjà (`Headers.php`). Les fichiers statiques (`/assets/*.js`, `/favicon.svg`, la feuille de style du HQ) sont servis directement par Apache : il faut l'en-tête dans le vhost. Le diagnostic exige **un seul** en-tête par réponse.

Correction : dans **chaque** `<VirtualHost>` du jeu et du HQ, sur **les deux** machines, ajouter les deux lignes suivantes. Le diagnostic affiche les fichiers de vhost concernés.

```
  Header unset X-Content-Type-Options
  Header always set X-Content-Type-Options "nosniff"
```

Puis :

```
apachectl -M | grep headers_module     # sinon : a2enmod headers
apachectl configtest                   # attendu : Syntax OK
systemctl reload apache2
```

Pourquoi deux lignes, et pas `Header set` seul (DEC-177) :
- avec PHP-FPM, `Header set` donne deux en-têtes sur les réponses PHP (constaté au banc) ;
- avec mod_php, `Header always set` seul donnerait le même doublon ;
- les deux lignes ensemble donnent un seul en-tête dans les deux cas (vérifié au banc, Apache 2.4.58, PHP-FPM puis mod_php).

Retour arrière : retirer les deux lignes, puis `apachectl configtest` et `systemctl reload apache2`.

### 3. `storage/`

Les dossiers `logs/game`, `logs/hq`, `cache/game` et `cache/hq` doivent exister et être accessibles en écriture par `vs-game` ou `vs-hq`. Sur web-vm-02, ils ne sont pas copiés par lsyncd.

En cas d'échec, le diagnostic affiche le propriétaire et le mode du même dossier sur web-vm-01. Recréez-le à l'identique sur web-vm-02 avec `install -d -o PROPRIETAIRE -g GROUPE -m MODE CHEMIN`.
