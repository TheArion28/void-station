# Décisions du lot 0.2-1 (fondations des guildes)

Premier lot de l'Alpha 0.2 (cahier V1.5, §3.3, §3.4 et §14). Migration 017 (5 tables), droits (`grants/017_guilds.sql`), code serveur,
panneau « Guilde » dans le jeu. Il part de l'état après le lot 0.1b-10 (commit `234f2ca`, étiquette `v0.1b-securite`).
Hors lot : la CITADEL persistante, le sélecteur et les dons (0.2-2), l'instantané J-7 et l'événement de guilde (0.2-3),
la modération et la page des réglages du HQ (0.2-4), la succession après inactivité, la dissolution avec délai et les emblèmes (0.2-5).

## DEC-137 : décisions du propriétaire (19/12) sur les points ouverts du cahier
- Taille : **20 membres** au plus (la formule d'objectif du cahier §7.2 plafonne déjà à 20).
- Création : **150 métal et relais réparé**, débités par le registre signé. Le prix montera plus tard : il doit être réglable depuis le HQ.
- Entrée : le fondateur choisit **libre**, **sur invitation** ou **sur demande**. Les invitations restent possibles dans les trois modes.
- Dons de métal (lot 0.2-2) : **plafond par jour, sans frais**.

## DEC-138 : réglages modifiables, table `game_tunables` (distincte de `game_settings`)
`game_settings` (014) garde des valeurs posées UNE fois par le jeu (date de coupure du journal) : le jeu n'a pas le droit de les modifier.
Les réglages qui changeront par le HQ vont dans une table à part, `game_tunables`, avec des bornes en base (`min_value`, `max_value`, CHECK).
Le jeu la lit seulement ; le HQ n'a encore aucun droit dessus (page et audit au lot 0.2-4). Une ligne absente ou une valeur hors bornes
donne la valeur par défaut (`GuildRules::setting`), jamais une valeur folle.
Lignes posées par la migration : `guild_create_cost` = 150 (0 à 100 000), `guild_max_members` = 20 (2 à 100).

## DEC-139 : création dans la transaction de la station
`Station::run('guild_create')` : sous le verrou de la station, l'extraction due est d'abord inscrite, le relais est vérifié, puis la guilde
et son fondateur sont écrits et le coût est débité du registre, tout dans UNE transaction. Un solde insuffisant annule tout : ni guilde, ni débit.
Le client n'envoie que `{name, mode}` ; un `cost` envoyé est ignoré (testé). `guilds.create_cost` garde le prix payé : `cli_journal.php verify`
contrôle que chaque débit `guild_create` a sa guilde (même créateur, même montant) et chaque guilde payante exactement un débit.
Quitter, être exclu ou dissoudre ne rembourse rien (cahier §3.4).

## DEC-140 : une guilde par joueur, un fondateur par guilde, limite tenue sous accès simultanés
- Une guilde par joueur : clé primaire `guild_members.user_id`. Un fondateur par guilde : colonne calculée `founder_mark` + index unique.
- Toute entrée (libre, invitation, demande) verrouille d'abord la ligne de la guilde, puis compte ses membres : deux entrées simultanées
  ne dépassent jamais la limite. Ordre de verrouillage unique : guilde, membres, demandes. Interblocage : la transaction est rejouée (3 fois).
- Preuve sur le banc : 23 entrées simultanées dans une guilde de 2 membres donnent exactement 20 membres et 5 refus « complète ».
  Sans le verrou (mutation), on obtient 21 membres. Cette mutation dépend d'une course : elle a été détectée, mais elle pourrait passer par chance.

## DEC-141 : nom des guildes
3 à 24 caractères : lettres (accents compris), chiffres, espaces simples, apostrophe, trait d'union, au moins 2 lettres ou chiffres.
Unicité sur la forme normalisée (`name_key` : minuscules, sans accents, séparateurs simplifiés) : « Ordre du Vide » = « ordre-du-vide ».
Mots réservés : hq, nova, modo, staff, support, officiel, void station, equipe void (mots entiers) et admin…, moderat… (débuts de mot).
Une guilde dissoute libère son nom (`name_key` NULL). Le renommage et la modération des noms viendront avec le HQ (0.2-4).

## DEC-142 : rôles et droits (table fermée, `GuildRules::CAN`)
- Fondateur : tout (inviter, traiter les demandes, annuler une invitation, exclure officier et membre, nommer ou rétrograder,
  transmettre son rôle, changer le mode).
- Officier : inviter, traiter les demandes, annuler une invitation, exclure un simple membre.
- Membre : quitter seulement.
Personne n'exclut le fondateur. Le fondateur ne transmet son rôle qu'à un officier. Il ne quitte une guilde peuplée qu'après l'avoir transmis ;
seul, il la quitte et elle est dissoute (statut `dissolved`, historique conservé). La succession après inactivité (30 + 7 jours, cahier §3.4)
viendra au lot 0.2-5.
Le front n'affiche que les boutons permis par la liste `can` du serveur ; exclure, transmettre et quitter demandent un second clic.

## DEC-143 : invitations et demandes
Valables 7 jours. Une invitation ou demande en attente par couple guilde-joueur (index unique sur `is_pending`). Au plus 5 demandes en
attente envoyées par un joueur et 20 invitations en attente par guilde (anti-spam). Entrer dans une guilde annule les autres invitations
et demandes du joueur. Quitter le mode « sur demande » annule les demandes en attente. Une demande échue est marquée « expirée » à la
réponse (puis le refus est signalé) et par le cron (toutes les 10 minutes). Accepter l'invitation d'un autre joueur répond « introuvable » :
on ne confirme pas qu'elle existe.

## DEC-144 : notifications et historique
Quatre notifications internes : `guild_invite` (importante, pour l'invité), `guild_request` (informative, pour le fondateur et les
officiers), `guild_accepted` (importante, pour le demandeur accepté), `guild_kicked` (importante, pour l'exclu). Le serveur n'envoie que
le type et le numéro de la guilde ; le texte vient du front. `guild_log` garde l'historique en ajout seul (le jeu n'a ni UPDATE ni DELETE).

## DEC-145 : droits MariaDB
Jeu : `game_tunables` lecture ; `guilds` lecture, ajout, modification de `join_mode`, `status`, `name_key`, `dissolved_at` seulement
(jamais le nom, le créateur, le prix payé) ; `guild_members` lecture, ajout, suppression, modification du rôle ; `guild_requests` lecture,
ajout, modification de la décision ; `guild_log` lecture et ajout. Aucune suppression de guilde, de demande ni d'historique.
HQ : aucun droit (lot 0.2-4). Les clés étrangères RESTRICT protègent les comptes membres d'une guilde (la purge des comptes jamais
activés ne peut pas les toucher ; elle ne touche de toute façon que des comptes `pending`).

## Limites connues
- Un membre ne voit pas qui l'a invité dans la notification (le panneau Guilde l'affiche).
- La recherche ne trouve une guilde que par le DÉBUT de son nom.
- Le fondateur inactif bloque la guilde jusqu'au lot 0.2-5 (succession) : seule parade aujourd'hui, transmettre avant de partir.
