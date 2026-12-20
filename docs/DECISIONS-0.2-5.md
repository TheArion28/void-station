# Décisions du lot 0.2-5 (succession, dissolution, emblèmes)

Cinquième lot de l'Alpha 0.2 (cahier V1.5, guildes). Migration 021 (présence des joueurs, statut « dissolving », emblème,
3 actions d'historique, table des demandes de dissolution, 2 réglages, 2 permissions), droits (`grants/021_guild_lifecycle.sql`,
qui remplace le déclencheur `guilds_guard_update`), code du jeu (`GuildLife`), HQ (`GuildDissolutions`), front (bandeau,
emblème, partage). Il part de l'état après le lot 0.2-4 (commit `6f34548`, étiquette `v0.2-hq-guildes`).

Décisions de Dorian (20/12) : succession après 14 jours sans connexion du fondateur ; stock partagé entre les membres à la
dissolution ; dissolution par la modération en double validation ; emblème choisi dans un catalogue fixe ; une part qui ne rentre
pas dans le stock du joueur est perdue, comme l'extraction quand le stock est plein.

## DEC-165 : présence d'un joueur
`users.last_seen_at` : mis à jour à la connexion, et par une requête du jeu au plus une fois par heure (une session peut durer
plus longtemps que la dernière connexion : `last_login_at` seul ne dit pas qu'un joueur est absent). Le cron ne la touche jamais.
Initialisée à `last_login_at` par la migration. Le HQ la lit (fiche de guilde : « Fondateur vu »).

## DEC-166 : succession automatique
Cron, une fois par minute, 50 guildes au plus : un fondateur absent depuis `guild_succession_days` jours (14, bornes 7 à 90), ou
dont le compte n'est plus actif, est remplacé par l'officier le plus ancien encore présent (vu dans ce même délai), sinon par le
membre le plus ancien encore présent. L'ancien fondateur devient officier. Personne de présent : rien ne change, la guilde attend.
Une guilde gelée ou en dissolution n'est jamais touchée. Historique `founder_succeeded` (sans acteur, détail `auto`) ; les deux
joueurs sont notifiés. Relue sous verrou : un fondateur revenu entre-temps garde sa place.

## DEC-167 : partage du stock à la dissolution
Le stock est partagé en parts égales arrondies vers le bas entre les membres présents depuis au moins `guild_share_min_days` jours
(7, bornes 0 à 90) ; le reste de la division est perdu ; aucun membre éligible : tout le stock est perdu. Chaque part n'est versée que
dans la place libre du stock du joueur (`METAL_CAP`) ; ce qui ne rentre pas est perdu et annoncé.
Écritures : le stock de la guilde est vidé en UNE écriture `dissolution` (clé `gdis:<guilde>`), chaque part est inscrite au registre
du joueur (`guild_dissolve_share`, clé `gdis:<guilde>:<joueur>`, avec un fait du journal de même clé). `cli_journal verify` contrôle
que chaque part vient d'une guilde dissoute et vidée, et qu'aucune guilde n'a versé plus que son stock.
L'extraction en attente de chaque membre est inscrite avant (transactions séparées), pour qu'une part ne prenne pas sa place.
Garde-fou de l'ancienneté : sans lui, créer une guilde, y donner depuis un compte puis la dissoudre ferait passer du métal d'un
compte à l'autre en une journée. Limite connue : sur plusieurs semaines, des dons d'un compte qui part ensuite restent partagés
entre ceux qui restent (borné par le plafond de dons par jour). La fiche HQ et l'audit permettent de le repérer.

## DEC-168 : une guilde gelée ne partage rien
Le fondateur seul d'une guilde gelée peut toujours partir (DEC-160) : la guilde est dissoute, son stock est perdu (détail
`player_noshare`). Même règle si le HQ approuve la dissolution d'une guilde gelée : l'état d'avant (« active » ou « frozen ») est
écrit dans l'historique avec le passage en « dissolving », et le cron le relit (détail `hq_noshare`). Pour partager le stock d'une
guilde gelée, la modération la dégèle d'abord.

## DEC-169 : dissolution par la modération, classe C
Un compte demande (`hq.guild.dissolve.request` : modérateur, administrateur, fondateur ; ressaisie, motif), un AUTRE approuve
(`hq.guild.dissolve.approve` : administrateur, fondateur ; ressaisie, décision explicite DEC-163). Une demande en attente par guilde,
24 heures. Le contrôleur et le service refusent tous deux que le demandeur décide.
Moindres privilèges : à l'approbation, le HQ ne fait que passer la guilde en « dissolving » et écrire l'historique. Le partage, les
registres et les membres restent l'affaire du cron du jeu, sous ses propres droits. Pendant la dissolution (une minute au plus),
aucune action n'est possible, pas même quitter, pour que la liste des parts ne change pas. Une guilde dissoute entre-temps par son
dernier membre rend la demande périmée (`guild.dissolve.stale`), sans rien écrire.
Déclencheur (021) : le jeu ne met jamais une guilde en « dissolving » et n'en sort que vers « dissolved » ; le HQ ne modifie plus
une guilde en « dissolving ».

## DEC-170 : emblème collectif
Débloqué par la restauration du réacteur (`emblem_reactor`, lot 0.2-3). Le fondateur choisit un symbole (12) et une couleur (8) dans
un catalogue fixe ; le serveur ne garde que deux entiers (contrainte CHECK, NULL compris) ; aucun texte ni image des joueurs. Il peut
le changer ensuite ; le même choix rejoué n'écrit rien. Affiché dans le bloc Guilde et à côté du titre de la station de guilde.
Dessin vectoriel prototype : la direction artistique viendra plus tard.

## DEC-171 : vérifications
`test-22.sh` (75 contrôles : présence, succession, emblème, partage par le dernier membre et par la modération, gel, place limitée,
refus, retrait, périmée, échue, déclencheur, registres, audit) et `test-grants-021.php`. `test-grants-020` et `test-21` comptent
désormais les permissions de 020 par leur nom et chaque page de décision du HQ (six depuis ce lot).
Mutations détectées : 19 côté serveur (ordre et présence du successeur, délai, compte suspendu, ancienneté, place, arrondi, gel côté
joueur et côté HQ, don pendant la dissolution, demandeur qui approuve, état non vérifié, décision vide, présence trop ou pas assez
écrite, emblème sans déblocage ou par un officier, stock non débité, erreur de syntaxe), déclencheur de 021 remplacé par celui de
020 ; 9 côté joueur. Trouvé en écrivant les tests : la contrainte de l'emblème laissait passer un symbole sans couleur (CHECK qui
vaut NULL), corrigée avant toute livraison.

## DEC-172 : correctif 0.2-5-bis, clé de dissolution trop courte
En production, toute dissolution échouait (`invalid_amount`, réponse 500 au départ du fondateur seul, guilde bloquée en
« dissolving » après l'approbation du HQ). Cause : la clé d'idempotence du stock, « gdis:<guilde> », fait moins de 8 caractères pour
les guildes numérotées en dessous de 1000 (« gdis:91 »), alors que les deux registres exigent 8 caractères au moins. Le banc ne le
voyait pas : ses guildes de test portaient des numéros à 4 chiffres. Rien n'était écrit à moitié (transaction annulée en entier).
Correction : clés centralisées dans `GuildRules::dissolveKey` (« gdis:<guilde>:guild ») et `GuildRules::shareKey`
(« gdis:<guilde>:<joueur> », 8 caractères au moins) ; `cli_journal verify` suit la nouvelle forme. Aucune dissolution n'avait réussi
avec l'ancienne clé, aucune donnée à reprendre.
Vérifications : test unitaire des deux clés avec les plus petits numéros (la mutation « ancienne clé » est détectée) ; test-22 rejoué
sur le banc avec des numéros de guilde ramenés à 50 : 17 échecs avec le code livré, comme en production, 75 OK avec le correctif.
