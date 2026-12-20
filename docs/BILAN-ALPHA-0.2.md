# Bilan de sortie de l'Alpha 0.2 (guildes) au lot 0.2-6

**Référence :** cahier V1.5, §14 « Alpha 0.2 » (contenu et critère de sortie), complété par les §3.3, §3.4, §7.2 et §11.3 et par DEC-008.

**Méthode :**
1. le code et les tests du dépôt sont lus au commit `1d4ee4f` (étiquette `v0.2-cycle-guildes`) ;
2. pour chaque exigence, on note ce qui la prouve, et à quel niveau.

**Niveaux de preuve :**
- **production** : suite verte dans le `run-all.sh` de Dorian du 20/12, sortie collée ;
- **banc** : joué seulement sur le banc de Claude ;
- **lecture** : constaté en lisant le code, sans test dédié ;
- **absent** : rien dans le code.

## 1. Contenu prévu par le cahier (§14)

| Exigence | État | Preuve |
|---|---|---|
| Création, adhésion, départ | fait (0.2-1) | production : test-18 (80), dont 23 entrées simultanées → exactement 20 membres |
| CITADEL persistante, stock de guilde | fait (0.2-2) | production : test-19 ; registre de guilde signé, vérifié par `cli_journal verify` |
| Sélecteur « Ma station / Station de guilde » | fait (0.2-2) | Vitest (`citadel.test.tsx`) ; banc : navigateur sans tête |
| Droits (fondateur, officier, membre) et invitations | fait (0.2-1) | production : test-18 ; unit-guild |
| Contributions (dons plafonnés) | fait (0.2-2) | production : test-19 |
| Événement exclusif de guilde | fait (0.2-3) : restauration du réacteur | production : test-20 |
| **Missions** exclusives de guilde | **absent** | — : proposition de report (DEC-173) |
| Instantané des membres actifs sur 7 jours, objectif figé | fait (0.2-3) | production : test-20 (objectif inchangé après 3 entrées et une exclusion) |
| Historique | fait (0.2-1 à 0.2-5) | production : test-18 à test-22 (`guild_log`) |
| Premiers emblèmes collectifs | fait (0.2-3 et 0.2-5) | production : test-22 ; débloqué par le réacteur (cahier §8.3 : jamais acheté) |
| PWA et Web Push « si support et capacité de test validés, sinon report explicite » | **absent** | — : report explicite proposé (DEC-173) ; l'inbox interne (0.1b) reste le canal |

## 2. Critère de sortie (§14)

| Critère | État | Preuve |
|---|---|---|
| Passage solo ↔ guilde sans confusion de stocks | tenu | production : test-19 (`/api/station` ne montre que le métal du joueur) ; Vitest (deux stocks affichés séparément) ; banc : navigateur |
| **Deux membres contribuent simultanément sans duplication** | **échec en production le 20/12 (erreur 1020, MariaDB 11.8), corrigé en 0.2-6-bis (DEC-181)** ; tenu au banc réglé comme la production | **banc : test-23** (nouveau) : 20 dons simultanés de 4 membres, rafale avec extraction en attente, analyses et installations simultanées, dons pendant une dissolution ; à confirmer en production par `run-all.sh`. Avant ce lot, seul test-19 couvrait la concurrence, avec 10 dons d'un **même** joueur. |
| Objectifs inchangés après invitation ou expulsion | tenu | production : test-20 |

## 3. Autres exigences du cahier touchant les guildes

| Exigence | État | Remarque |
|---|---|---|
| §3.3 : un joueur garde sa station, aucun transfert implicite | tenu | production : test-19 ; le métal donné reste à la guilde |
| §3.4 : succession (proposée : 30 + 7 jours) | décidé autrement | Dorian, 20/12 : 14 jours, officier puis membre présent (DEC-166) |
| §3.4 : dissolution (double confirmation, rétractation, archivage) | décidé autrement | Dorian, 20/12 : partage du stock (DEC-167) ; HQ en double validation (24 h pour approuver) ; dernier membre : second clic de confirmation, sans délai de rétractation ; guilde gardée « dissoute » avec son historique (archivage) |
| §3.4 : « une guilde inactive n'est pas détruite automatiquement » | tenu | aucune dissolution automatique (lecture) |
| §4.3 : vérification de l'e-mail avant les transferts | tenu | seul un compte actif, donc vérifié, a un portefeuille (`Ledger::openAccount`) |
| §7.2 : membres actifs, démarrage à froid | tenu | `GuildEvents::activeCount` ; plancher d'un membre (`reactorTargets`) |
| DEC-008 et §11.3 : tables de modération (`reports`, `moderation_actions`) en 0.2 | **en partie** | la modération du HQ existe (renommer, geler, dissoudre) et le journal d'audit signé est l'« audit global » ; le **signalement par les joueurs** n'existe pas : proposition de report (DEC-173) |
| §13 : filtre et signalement des noms | en partie | règles de nom côté serveur (`GuildRules::validName`) et renommage par la modération ; pas de signalement |
| §2 et DEC-004 : « Opérateur » jusqu'au stade 4 de N.O.V.A., « Commandant » ensuite | **écart** | le jeu dit « Commandant » partout, dès le stade 1 (`station.commander`, messages de N.O.V.A.) depuis 0.1a ; question posée à Dorian (DEC-173) |

## 4. Points de sûreté vérifiés en lisant le code

**Clés d'idempotence.** Toutes font au moins 8 caractères avec les plus petits numéros possibles (piège de « gdis:91 ») :

| Clé (plus petit cas) | Longueur |
|---|---|
| `calib:1:1` | 9 |
| `evbonus:1` | 9 |
| `adj:req:1` | 9 |
| `greactor:1` | 10 |
| `gdis:1:guild` | 12 |
| `gdis:1:1` | 8 |
| `guild_create:1` | 14 |
| `repair_relay:1` | 14 |
| `gdon:1:` + identifiant de 16 caractères au moins | 23 |
| `ext:1:` + horodatage | 16 |

**Ordre des verrous.** Un don inscrit d'abord l'extraction en attente (portefeuille), puis verrouille la guilde. La dissolution par le cron et l'installation verrouillent la guilde d'abord. Les deux chemins peuvent donc s'interbloquer. MariaDB le détecte, et les deux chemins relancent la transaction (trois essais) :
- `Station::run` sur les codes 1213, 1205 et 1062 ;
- `GuildLife::tx` sur les codes 1213 et 1205.

test-23 (section 4) joue ce cas en vrai au banc : 20 dons pendant une dissolution, aucune erreur hors des refus prévus.

**Présence (0.2-5).** Un interblocage trouvé au banc entre l'écriture de présence et un don simultané du même joueur pouvait répondre 500. Il est corrigé dans ce lot (DEC-178, point 4).

## 5. Décisions à prendre (DEC-173, proposée)

Voir `docs/DECISIONS-0.2-6.md`. En résumé, l'Alpha 0.2 peut être déclarée terminée si Dorian accepte de reporter explicitement :
1. les missions de guilde à gabarits (avec les missions solo, étape « progression ») ;
2. PWA et Web Push (l'inbox interne reste le canal) ;
3. le signalement par les joueurs (avant toute ouverture au-delà des testeurs de confiance).

Il doit aussi trancher « Opérateur » ou « Commandant ».
