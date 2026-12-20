# Décisions du lot 0.2-4 (HQ des guildes et des réglages)

Quatrième lot de l'Alpha 0.2 (cahier V1.5, §8.3 et Prompt Admin). Migration 020 (statut « gelée », 3 actions d'historique,
table des demandes de réglage, 5 permissions), droits (`grants/020_hq_guilds.sql`, avec le déclencheur `guilds_guard_update`),
pages HQ « Guildes » et « Réglages », effets du gel dans le jeu, bandeau côté joueur. Il part de l'état après le lot 0.2-3
(commit `2d39898`, étiquette `v0.2-reacteur`).
Hors lot : la succession, la dissolution par la modération et le choix des emblèmes (0.2-5).

## DEC-158 : modération des guildes, classe B
Renommer, geler et dégeler une guilde sont des actions de classe B : ressaisie du mot de passe et du code 2FA, motif d'au moins
5 caractères, inscription dans l'audit signé (`guild.rename`, `guild.freeze`, `guild.unfreeze`, avec l'ancien et le nouveau nom pour
un renommage). Les refus (motif, nom réservé, nom pris) sont audités `denied` ; un échec de ressaisie l'est déjà par `StepUp`.
Permissions : `hq.guild.view` (A) et `hq.guild.moderate` (B). Moderateur, administrateur et fondateur modèrent ; l'auditeur consulte.
Le nom suit les mêmes règles que pour un joueur (`GuildRules::validName` : longueur, caractères, noms réservés, unicité sans casse).

## DEC-159 : la modération reste anonyme pour les joueurs
L'historique de la guilde reçoit `renamed`, `frozen` ou `unfrozen` sans acteur (détail `hq`) : le joueur lit « La modération a
renommé la guilde. », jamais le pseudo d'un membre du personnel. Le nom du modérateur et le motif restent dans l'audit du HQ.

## DEC-160 : ce que fait le gel
Une guilde gelée reste lisible par ses membres (bandeau en tête du bloc Guilde et de la station de guilde) mais refuse toute action
(`guild_frozen`, 409) : don, invitation, entrée, demande, rôle, mode, analyse, installation. Elle n'apparaît plus dans la recherche et
aucun événement ne s'y ouvre. **Quitter reste possible** pour un membre ou un officier. Le fondateur d'une guilde gelée qui a
d'autres membres ne peut pas transmettre son rôle, donc ne peut pas partir avant le dégel : c'est voulu, le gel est une mesure de
modération temporaire. Le stock et les registres ne bougent pas pendant le gel. Les invitations et demandes en cours vers une
guilde gelée sont masquées et ne peuvent pas être traitées ; elles reprennent au dégel ou expirent à leur échéance habituelle.

## DEC-161 : garde-fous en base
Le déclencheur `guilds_guard_update` (BEFORE UPDATE) refuse :
- côté jeu (`void_app`) : sortir une guilde du gel, sauf vers « dissoute » (dernier membre parti) ;
- côté HQ (`void_hq`) : modifier une guilde dissoute, ou la dissoudre.
La contrainte `ck_guilds_state` interdit une guilde gelée sans nom normalisé ou avec une date de dissolution.
Le HQ n'a que les droits nécessaires : UPDATE (name, name_key, status) sur `guilds`, INSERT (guild_id, action, detail) sur
`guild_log` (pas `actor_id`), aucune écriture sur les membres, les stocks ou les registres. Tout est testé par `test-grants-020`.

## DEC-162 : réglages du jeu, classe C
Les 10 réglages de `game_tunables` (coût de fondation, taille maximale, dons, stock, réacteur…) se changent depuis la page
« Réglages » du HQ en deux temps :
1. un compte **demande** (`hq.settings.request`, ressaisie et motif) : la valeur doit être un entier, dans les bornes du réglage, et
   différente de l'actuelle ; une seule demande en attente par réglage ; elle expire au bout de 24 heures ;
2. un **autre** compte **approuve** ou refuse (`hq.settings.approve`, ressaisie). Le contrôleur et le service refusent tous deux que le
   demandeur décide (testé séparément).
L'écriture est conditionnelle : `UPDATE … WHERE int_value = ancienne valeur AND nouvelle valeur dans les bornes`. Si la valeur a changé
depuis la demande, rien n'est écrit, la demande passe « périmée » (`settings.stale`) et le HQ le signale avant l'examen.
La contrainte CHECK de `game_tunables` refuse en plus une valeur hors bornes, même en SQL direct.
Le jeu lit la nouvelle valeur à la requête suivante. Pour les réglages du réacteur, seuls les événements **futurs** changent : un
objectif déjà ouvert reste figé (DEC-153). Le coût de fondation demandé par le propriétaire (« plus cher plus tard ») se règle ici.

## DEC-163 : une approbation est toujours explicite (correctif sur tout le HQ)
Jusqu'ici, les cinq écrans de décision cochaient « Approuver » par défaut, et les contrôleurs traitaient toute valeur autre que
« reject », y compris un champ absent, comme une approbation. Désormais le choix est obligatoire (`required`, rien de coché) et un
champ vide ou inconnu est refusé (422, « Choisissez « Approuver » ou « Refuser ». »), sans ressaisie consommée ni écriture.
Concerne les réglages (nouveau), les ajustements d'économie, les pannes, les changements de rôle et les réinitialisations.
La ressaisie protégeait déjà ces actions ; c'est une défense en plus, sans changement pour un usage normal.

## DEC-164 : vérifications
`test-21.sh` (intégration HTTP du HQ et effets dans le jeu) et `test-grants-020.php`. Mutations détectées : demandeur qui approuve
(service), approbation sans contrôle de l'ancienne valeur, don dans une guilde gelée, verrou de guilde qui ignore le gel, événement
ouvert sur une guilde gelée, motif non exigé, erreur de syntaxe (arrêt net), déclencheur supprimé (arrêt net). Côté joueur : bandeau
absent, don ou événement visibles malgré le gel, historique de modération affiché en texte générique.
Décisions explicites : mutations « champ vide = approbation », « ancien raccourci remis », « Approuver coché » détectées.
Le test change deux réglages du réacteur et les remet à leur valeur de départ à la fin, même en cas d'arrêt.
