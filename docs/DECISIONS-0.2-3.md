# Décisions du lot 0.2-3 (premier événement de guilde : la restauration du réacteur)

Troisième lot de l'Alpha 0.2 (cahier V1.5, §7.2 et §8.3). Migration 019 (3 tables, 3 actions d'historique, 6 réglages),
droits (`grants/019_guild_events.sql`), code serveur (`GuildEvents`, cron, 2 routes), bloc « Restauration du réacteur » dans le
panneau de la station de guilde. Il part de l'état après le lot 0.2-2 (commit `9fee95b`, étiquette `v0.2-citadelle`).
Hors lot : la page HQ des réglages et de la modération (0.2-4) ; la succession, la dissolution et le choix des emblèmes (0.2-5).

## DEC-152 : décisions du propriétaire (19/12)
- Ouverture **automatique** par le cron, pour une guilde d'au moins 7 jours (`guild_reactor_min_age_days`).
- Objectif : **300 métal + 100 par membre actif en plus**, plafond à 20 actifs (`guild_reactor_base`, `guild_reactor_step`).
- **7 jours** pour réussir (`guild_reactor_days`).
- Récompenses : **premier emblème collectif** et **stock agrandi** (+2 500, `guild_reactor_storage_bonus`).
Tous ces chiffres sont des réglages de `game_tunables` : le HQ pourra les changer au lot 0.2-4.

## DEC-153 : objectif figé à l'ouverture (cahier §7.2)
À l'ouverture sont enregistrés : le nombre de membres actifs des 7 jours précédents (`active_snapshot`), les membres retenus
(`effective_members = max(1, min(actifs, 20))`), le métal (`base + pas × (retenus − 1)`), les analyses (`min(retenus, 3)`), la version
de la formule (`reactor-v1`) et l'échéance. Le jeu ne peut modifier AUCUNE de ces colonnes (droits par colonne ; testé par
`test-grants-019`). Trois entrées et une exclusion après l'ouverture ne changent rien (testé). La vue lit l'objectif enregistré :
le recalculer à la volée (mutation) est détecté.

## DEC-154 : membre actif
Membre de la guilde à l'ouverture, compte `active` (un compte suspendu ne compte pas), et au moins une action **de sa propre
initiative** dans les 7 jours précédents : calibration, don à la guilde, réparation du relais (débit ou fait), fondation d'une guilde,
action de gestion de la guilde (inviter, accepter, rejoindre, changer un rôle, etc.), analyse d'un événement.
Ne comptent pas : une connexion, une extraction inscrite automatiquement, une notification, un événement ouvert ou clos par le cron.
Une guilde sans aucun membre actif n'a pas d'événement, et elle n'est pas détruite pour autant (cahier §3.3).

## DEC-155 : trois étapes, l'installation consomme le métal
1. **Extraction** : le métal est réuni dans le stock de la guilde, par les dons du lot 0.2-2 (100 par jour et par joueur).
2. **Recherche simplifiée** : une analyse par membre et par événement (clé primaire). Tout membre peut analyser, même un membre
   non compté à l'ouverture.
3. **Installation** : le fondateur ou un officier la lance quand les analyses et le métal sont réunis. Elle débite l'objectif du
   registre signé de la guilde (motif `reactor_install`, clé `greactor:<événement>`, une seule fois), clôt l'événement et
   débloque l'emblème collectif « Cœur rallumé » et le stock agrandi. La capacité du stock devient `guild_metal_cap` + le bonus.
   Côté front, un second clic de confirmation redit le métal consommé.
`cli_journal.php verify` vérifie que chaque installation correspond à un événement réussi, avec le même montant, et inversement.

## DEC-156 : échec, nouvel essai, pas de répétition après une réussite
À l'échéance, le cron clôt l'événement en échec : **rien n'est pris** (le métal réuni reste à la guilde), aucun déblocage. Un nouvel essai
s'ouvre automatiquement `guild_reactor_retry_hours` après la fin (24 h). Après une réussite, l'événement de restauration ne revient
jamais. Un événement échu mais pas encore clos refuse les analyses et l'installation (`guild_event_expired`).
Notifications : ouverture (importante), réussite (informative), échec (importante), à chaque membre présent ; historique
`event_opened`, `event_succeeded`, `event_failed`.

## DEC-157 : droits MariaDB
Jeu : `guild_events` lecture, ajout, modification de la clôture seulement (`status`, `is_open`, `closed_at`, `installed_by`) ;
`guild_event_analyses` et `guild_unlocks` lecture et ajout seulement. Aucune suppression. HQ : aucun droit (lot 0.2-4).
La liste des actions de `guild_log` est allongée par la migration (trois valeurs ajoutées à la fin, les existantes ne changent pas).

## Limites connues
- Le test ouvre l'événement de ses seules guildes de test (`openOne`). La clôture des échus est celle du cron : en production, si un
  vrai événement est échu au moment du test, le test le clôt comme le cron l'aurait fait.
- Le temps est simulé en reculant des dates de lignes de test ; les 7 jours réels n'ont pas été attendus.
- Les analyses n'ont pas encore de micro-action propre (un clic) : un jeu d'analyse viendra avec la direction artistique.
