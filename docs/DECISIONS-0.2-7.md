# Décisions du lot 0.2-7 (stock et titres)

Premier lot de l'étape « progression » du cahier : niveaux du stock de métal (première dépense qui fait grandir la station), titres des grades de guilde et titre du joueur seul, deux scripts pour livrer un lot en un seul copier-coller.

Une migration (022, base d'abord), un fichier de droits (un déclencheur de garde, aucun droit nouveau). Le lot part de l'état après 0.2-6 : commit `34be291`, étiquette `v0.2-consolidation`.

## DEC-173 : clôture de l'Alpha 0.2 (VALIDÉE le 20/12)

Les trois reports proposés en 0.2-6 (missions de guilde, PWA et Web Push, signalement par les joueurs) n'ont pas été contestés par Dorian : ils sont retenus. Le point « Opérateur / Commandant » est tranché par DEC-182 ci-dessous.

## DEC-182 : titres des grades, et « Opérateur » pour tout joueur

Choix de Dorian (remplace DEC-004 et son passage à « Commandant » au stade 4 de N.O.V.A.) :

- **Guilde** : Commandant (fondateur), Capitaine (officier), Opérateur (membre). Ce sont des noms d'affichage : les droits ne changent pas, la base garde `founder`, `officer`, `member`, donc aucune migration.
- **Joueur** : « Opérateur {pseudo} » dans le panneau de la station ; N.O.V.A. dit « Opérateur » ; les e-mails aussi, quand le pseudo manque.
- **HQ** : « Commandant (fondateur) », « Capitaine (officier) », « Opérateur (membre) » : le personnel lit le titre du jeu et le rôle technique, pour qu'aucun échange avec un joueur ne prête à confusion. « Fondateur vu » devient « Commandant vu ».
- Les grades du personnel du HQ (Fondateur, Administrateur, Modérateur, Auditeur) ne changent pas : ce sont d'autres rôles.

## DEC-183 : la capacité du stock dépend du niveau de chaque joueur

- Quatre niveaux, **valeurs de test** (§21.2, à régler après mesures) : 200, 400 (150 métal, 30 min), 700 (350 métal, 2 h), 1 000 (650 métal, 6 h). Elles sont dans le code (`App\Game\StorageRules`), comme les autres règles de l'Alpha.
- `METAL_CAP` n'est plus lu. Le niveau 1 vaut 200, l'ancienne valeur : à la migration, aucun joueur ne change de capacité.
- `Ledger::capacity($joueur)` remplace `Ledger::capacity()`. Tout ce qui plafonne le stock suit le niveau **du joueur concerné** : extraction et veille, ajustements du personnel, prime d'un événement d'instabilité, part d'une guilde dissoute, `/api/wallet`.
- La capacité est celle du **niveau effectif** : des travaux finis comptent dès leur fin, même si personne n'a encore relu la station (un ajustement approuvé pendant la nuit n'est pas refusé à tort). La lecture se fait sans verrou : le niveau ne fait que monter, une lecture en retard donne au pire une capacité plus petite.

## DEC-184 : un agrandissement à la fois, payé d'avance, effet à la fin des travaux

- Le joueur ne demande que « agrandir » : `POST /api/station/storage`, **sans corps**. Le serveur choisit le niveau visé (le suivant), le coût et la durée.
- Relais réparé exigé, comme pour l'extracteur. Un seul agrandissement à la fois ; au niveau 4, refus `storage_max`.
- Le paiement passe par le registre, dans la transaction de la station, après l'extraction due : motif `storage_upgrade`, clé `stor:<joueur>:<niveau visé>`, référence `station/storage`. Solde insuffisant : rien n'est débité ni commencé.
- Double clic ou deuxième onglet : la deuxième demande attend le verrou de la station, trouve les travaux commencés et répond `already: true`. La clé du registre protège en plus : même sans ce contrôle, un second débit est impossible (vérifié en retirant le contrôle au banc).
- La capacité ne change qu'**à la fin des travaux**. Payer libère pourtant de la place tout de suite : un stock plein en veille repart dès le paiement.
- Fin des travaux constatée à la lecture (comme la réparation du relais) **ou par le cron** (nouvelle étape indépendante, au plus 200 stations par passage, une transaction chacune, résumé `stocks=N`). Le fait et la notification sont datés de la fin exacte des travaux, pas de la lecture.
- La veille de l'extracteur n'est pas rétroactive (règle de 0.1b-4) : si le stock était plein, l'extracteur repart au premier réglage après la fin des travaux, soit dans la minute grâce au cron.

## DEC-185 : base, droits et contrôles

- Migration 022 : trois colonnes dans `stations` (`storage_level` 1 à 4, `storage_target`, `storage_ready_at`), une contrainte (travaux vers le niveau suivant seulement, cible et date ensemble ; `IS NOT NULL` explicites, piège connu) et un index pour le cron.
- **Aucun droit nouveau** : le jeu a déjà `UPDATE` sur `stations` (006), le HQ seulement `SELECT`. Les colonnes du stock sont donc écrites par le jeu seul et lues par le HQ.
- Défense en profondeur : le déclencheur `stations_guard_storage` empêche le compte du jeu de baisser le niveau ou de le monter sans travaux commencés. Les comptes d'administration (scripts de test, reprise) ne sont pas concernés.
- `cli_journal.php verify` contrôle aussi le stock : chaque débit `storage_upgrade` a le bon montant et correspond à un niveau atteint ou en travaux, et chaque station au-dessus du niveau 1 a exactement ses débits. test-25 vérifie que ce contrôle détecte un niveau monté sans paiement.
- Retour arrière : `grants/022_storage_levels_revoke.sql`, puis le DOWN en commentaire à la fin de la migration, **après** avoir redéployé le code de 0.2-6. Les débits déjà payés restent au registre (écritures signées).

## DEC-186 : affichage

- Bloc « Stock » dans le panneau de la station : niveau, palier suivant (capacité, coût, durée), bouton à **deux clics** (le second paie), « Annuler ». Pendant les travaux : compte à rebours, et rappel que la capacité change à la fin.
- Le bloc est remonté à chaque réponse du serveur : une confirmation armée ne survit jamais à un nouvel état (le prix ou le solde ont pu changer).
- Journal : fait `storage_upgrade` (paiement), fait et notification `storage_upgraded` (fin) ; une ligne dans le rapport de retour.
- HQ, fiche du joueur : « Stock (lecture seule) : niveau N sur 4, capacité C métal ; travaux vers le niveau N+1, fin le … ». Le motif `storage_upgrade` et le motif `guild_dissolve_share` (oublié en 0.2-5) ont maintenant un libellé dans le registre affiché.

## DEC-187 : livrer un lot en deux commandes

- **Poste** : `node tools/lot.mjs NOM` applique le paquet (tout ou rien), lance tsc, eslint, vitest et le build, copie le front dans `server/public` (index.html en dernier) et prépare l'archive. Arrêt net à la première erreur, résumé à la fin.
- **web-vm-01** : `bash /var/www/voidstation.shendow.fr/bin/livrer.sh NOM` fait la base d'abord si le lot en contient (déploiement `--base`, migrate.sh, apply-grants.sh, tests des droits du lot), puis le code (à blanc, puis pour de bon), run-all, et compare les empreintes de chaque fichier sur web-vm-01 **et** web-vm-02 avec le paquet. Il finit par « LIVRAISON VERTE » ou par l'étape qui a échoué ; journal dans `/root/void-db/`.
- `livrer.sh` exige `VM2_SSH` dans `/root/.void-infra.env` : la comparaison avec web-vm-02 n'est plus facultative.
- Les scripts n'annulent rien d'eux-mêmes et ne publient rien : le commit, l'étiquette et le push restent une étape à part, après la livraison verte.
- run-all ne compte plus comme vert un test des droits qui n'a pas démarré (code 2, `ARRET`) ou qui a planté.
