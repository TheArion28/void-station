# Décisions du lot 0.2-2 (CITADEL persistante, sélecteur, dons plafonnés)

Deuxième lot de l'Alpha 0.2 (cahier V1.5, §3.3, §4.3, §14). Migration 018 (2 tables, 2 réglages), droits (`grants/018_citadel.sql`),
code serveur (registre de guilde, dons), panneau « Station de guilde » et HUD de guilde dans le jeu.
Il part de l'état après le lot 0.2-1 (commit `5a5f53a`, étiquette `v0.2-guildes-base`).
Hors lot : les dépenses de la guilde (projets, modules) et l'événement de guilde (0.2-3) ; la page HQ des réglages (0.2-4).

## DEC-146 : un registre signé par guilde, en miroir du registre des joueurs
`guild_wallets` (stock) et `guild_ledger_entries` (ajout seul, numéros continus, clé d'idempotence unique, chaîne HMAC-SHA256).
La clé est LEDGER_KEY, avec un domaine séparé (« guild| » en tête du message signé) : une écriture de guilde ne peut pas être
présentée comme une écriture de joueur, ni l'inverse. Le stock est créé à la fondation (et au premier don pour une guilde plus ancienne).
`cli_journal.php verify` vérifie chaque registre de guilde de bout en bout (chaîne, soldes, tête), et chaque paire de dons (voir DEC-147).
Preuve : un stock modifié hors procédure (+1) est signalé (code 1, « 1 en écart »), et redevient conforme une fois corrigé.

## DEC-147 : un don = deux écritures de même clé, dans la transaction de la station
`Station::run('guild_donate')` : sous le verrou de la station, l'extraction due est inscrite, puis la guilde est verrouillée,
l'appartenance est revérifiée, le plafond est contrôlé, le registre de la guilde est crédité, et le registre du joueur est débité
(motif `guild_donation`). La clé `gdon:<joueur>:<identifiant>` est la même dans les deux registres. Tout ou rien :
un solde insuffisant ou un stock de guilde plein annule les deux.
Le client choisit seulement la quantité de SON don et un identifiant de requête (16 à 40 caractères). Le serveur décide du plafond,
de la capacité et du solde. Rejouer le même identifiant ne donne pas deux fois (5 requêtes simultanées de même identifiant : un seul don).
Même identifiant avec une autre quantité : refus `idempotency_conflict`.
Côté front, un envoi en échec garde le MÊME identifiant pour la relance (testé) : une réponse perdue ne peut pas devenir un double don.

## DEC-148 : plafond de 100 métal par 24 heures glissantes, toutes guildes confondues, sans frais (décision du 19/12)
Le total est lu dans le registre du joueur (motif `guild_donation`, 24 h glissantes). Changer de guilde ne remet pas le compteur à zéro
(testé) : c'est la parade aux comptes « mules » du cahier §4.3. Réglage `guild_donation_daily_cap` (game_tunables, 1 à 100 000).
Stock d'une guilde : `guild_metal_cap` = 5 000 (100 à 10 000 000). Avec 20 membres et 100 par jour, il faut au moins 3 jours pour le remplir.

## DEC-149 : le métal donné appartient à la guilde
Pas de retour vers un joueur dans ce lot (aucun transfert implicite, cahier §3.3). Quitter la guilde ou en être exclu ne rembourse rien
et les contributions restent dans son registre. La vue n'affiche que les membres présents (avec leur total), plus les 10 derniers dons.

## DEC-150 : contexte toujours visible, aucun chiffre de démonstration sur la station de guilde
- Sur « Station de guilde », le panneau de droite remplace celui de ma station. Il affiche le stock de la guilde ET, à part,
  « Votre station : N métal (stock séparé, jamais mélangé) ». Le HUD affiche « VOID CITADEL · <nom> », le métal de la guilde et le
  nombre de membres. Il n'affiche jamais le métal du joueur (testé).
- Hors guilde, et pour un visiteur, la station de guilde reste visible en 3D mais en **aperçu** : plus aucune valeur de démonstration
  (100 %, baies libres…) qui pourrait passer pour un stock réel. Panneaux holographiques compris.
- Un don demande un second clic qui redit la quantité et sa provenance (« Confirmer : 30 métal de votre station vont à la guilde »),
  comme le demande le cahier (« confirmation des dépenses importantes »).
- La guilde n'a encore rien à dépenser : le quai et les projets viendront au lot 0.2-3.

## DEC-151 : droits MariaDB
Jeu : `guild_wallets` lecture, ajout, modification du solde et de la chaîne seulement (jamais `guild_id`) ;
`guild_ledger_entries` lecture et ajout seulement. HQ : aucun droit (lot 0.2-4). Les deux nouveaux réglages restent en lecture seule.

## Mutations équivalentes (documentées, non corrigées)
- Retirer le verrou du portefeuille dans le don ne change rien : le verrou de la station sérialise déjà toutes les actions d'un même
  joueur. Ce verrou reste là par défense en profondeur.
- Retirer la seconde vérification de l'appartenance (après le verrou de la guilde) ne change rien hors course : elle ne sert que si
  le joueur est exclu exactement entre la première lecture et le verrou. Elle n'est pas reproductible de façon fiable en test.

## Limites connues
- La fenêtre de 24 h est vérifiée en reculant les dates d'un compte de test puis en les remettant exactement : la chaîne signée est
  revérifiée après. Le temps réel de 24 h n'a pas été attendu.
- Le stock plein n'est pas atteignable en une journée avec les réglages actuels. Il est essayé dans une transaction annulée.
