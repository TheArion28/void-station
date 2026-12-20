# Décisions du lot 0.2-6 (consolidation)

Lot de consolidation avant l'étape suivante du cahier : configuration hors dépôt (`BAN_ALLOW`, `nosniff`, `storage/`), bilan de sortie de l'Alpha 0.2, test de concurrence entre membres, recette navigateur outillée, test de restauration de la base. Quatre correctifs trouvés en jouant la recette et les régressions au banc.

Aucune migration, aucun droit MariaDB modifié. Le lot part de l'état après 0.2-5 : commit `1d4ee4f`, étiquette `v0.2-cycle-guildes`.

## DEC-173 : clôture de l'Alpha 0.2 (PROPOSÉE, à valider par Dorian)

Bilan complet : `docs/BILAN-ALPHA-0.2.md`. Proposition :

1. **Missions de guilde** : report à l'étape « progression ». Le cahier les décrit à gabarits versionnés (§7.1, §11.2), comme les missions solo : les deux catalogues partageront les mêmes règles. L'événement du réacteur couvre déjà « événements exclusifs de guilde ».
2. **PWA et Web Push** : report explicite, comme le prévoit le cahier (§14 : « sinon report explicite »). L'inbox interne reste le canal. Raison : rien n'est en place pour tester sur iOS et Safari (§9.3), et le jeu n'est ouvert qu'aux testeurs de confiance.
3. **Signalement par les joueurs** (DEC-008, tables `reports` et `moderation_actions`) : report à avant toute ouverture au-delà des testeurs de confiance. La modération du HQ (renommer, geler, dissoudre) et le journal d'audit signé existent ; seul le signalement manque.
4. **« Commandant » ou « Opérateur »** : question à Dorian.
   - Le cahier (§2, DEC-004) dit « Opérateur » jusqu'au stade 4 de N.O.V.A., « Commandant » ensuite.
   - Le jeu dit « Commandant » partout depuis 0.1a, au stade 1 compris.
   - Soit on suit le cahier (correction de textes, deuxième livraison), soit on remplace DEC-004 par une décision explicite.

Une fois validée, l'Alpha 0.2 est close et le cahier passe à l'étape « progression ».

## DEC-174 : critère « deux membres contribuent simultanément » prouvé par des processus parallèles

`test-23.sh` lance de vrais processus PHP en parallèle sur la vraie base. Ils passent par `Station::run` et `GuildEvents`, exactement comme les routes HTTP. Il ne passe pas par HTTP : c'est le verrouillage de la base qu'il faut éprouver, et la couche HTTP est déjà couverte par test-19.

Ce que le test prouve :
- 20 dons de 4 membres différents : tous acceptés, registre de guilde numéroté sans trou ;
- un même identifiant de don chez deux joueurs : deux dons distincts ;
- une rafale avec de l'extraction en attente chez chacun : l'extraction est inscrite d'abord, ordre de verrous différent ;
- le plafond tient sous rafale ;
- 10 analyses simultanées : une par membre ;
- 7 installations simultanées : une seule ;
- 20 dons pendant une dissolution par la modération, chacun accepté ou refusé proprement ;
- le métal ne se crée pas : chaque part vaut `floor(stock / éligibles)` ; conservation du métal des joueurs ; registres intacts ; `cli_journal verify` conforme.

Section 5 (HTTP) : la réponse d'un départ qui dissout contient la station relue (DEC-178).

Pour la seule section 3, `guild_reactor_base` et `guild_reactor_step` sont abaissés, puis remis par `trap`, comme le fait test-22 pour le plafond de dons.

## DEC-175 : vérification hors ligne des chaînes signées

Une copie restaurée n'a pas de réseau, et les clés ne doivent pas quitter web-vm-01. La vérification se fait donc sur un export, et non sur la base :
- `export-chaines.sh` produit un fichier JSON par table, une ligne par écriture. Les dates sont au format exact de PDO pour un `DATETIME(6)` (six décimales) et l'adresse IP du journal d'audit est en hexadécimal ;
- `verify-export.php` rejoue les trois chaînes avec les **fonctions de signature du code déployé** (`Ledger::seal`, `GuildLedger::seal`, `Audit::seal` et `Audit::normalize`, par réflexion). La formule n'est jamais recopiée : si elle change un jour, l'outil suit, ou échoue bruyamment ;
- les contrôles sont ceux de `verify()` : numéros sans trou, empreinte précédente, solde, signature, tête de chaîne ;
- avec un second export (la production), il vérifie que chaque chaîne de la copie est le **début exact** de celle de la production. Les trois chaînes sont en ajout seul. Les comptes et guildes de test supprimés depuis sont admis ; un compte réel absent est une anomalie.

Écarté : charger la copie dans une base temporaire de la production. Cela ferait entrer des données et un compte en plus sur le serveur de production.

`test-24.sh` éprouve ces outils sur la vraie base, à chaque `run-all.sh`. Il vérifie le même verdict que `Ledger::verify`, et la détection :
- d'un montant modifié, y compris avec les empreintes de l'export recalculées ;
- d'une écriture supprimée et d'un portefeuille modifié ;
- d'une entrée d'audit modifiée et d'une production qui ne prolonge pas la copie ;
- d'un compte réel absent ;
- d'un fichier retouché après l'export.

## DEC-176 : test de restauration sans réseau, sous un numéro de test

`tools/restauration/pve-restore-test.sh` (hôte Proxmox) :
- numéro 9000 à 9999, jamais un numéro existant ;
- refus d'une sauvegarde qui contient un point de montage lié à un dossier de l'hôte, une ligne `lxc.` brute ou un périphérique. La copie toucherait aux données de l'hôte ;
- avant tout démarrage, il retire : interfaces réseau, script d'accroche, ordre et démarrage automatiques, protection ;
- au démarrage, il vérifie qu'aucune interface autre que `lo` n'existe **dans** la copie ;
- une marque `VOID-RESTORE-TEST` dans la description : `verifier` et `nettoyer` refusent tout conteneur qui ne la porte pas ;
- la suppression demande de retaper le numéro.

Le conteneur 101 n'est jamais arrêté ni modifié. Aucune sauvegarde n'est ajoutée : la décision du 19/12 tient. Procédure : `docs/RESTAURATION-BASE.md`.

## DEC-177 : `nosniff` dans le vhost, deux directives

`Header unset X-Content-Type-Options` puis `Header always set X-Content-Type-Options "nosniff"`, dans chaque vhost (jeu et HQ), sur les deux machines.

Mesuré au banc (Apache 2.4.58) :
- `Header set` seul double l'en-tête des réponses PHP avec PHP-FPM ;
- `Header always set` seul le doublerait avec mod_php ;
- les deux ensemble donnent un seul en-tête dans les deux cas.

`diag-config.sh` exige un seul en-tête sur chaque type de réponse : page, API, fichiers JS et SVG du jeu, page et feuille de style du HQ.

## DEC-178 : quatre correctifs trouvés au banc

1. **Départ qui dissout la guilde.** La réponse de `POST /api/guild/leave` ne contenait pas la station : la part versée n'apparaissait qu'à la lecture suivante, l'écran affichait l'ancien solde. Elle contient maintenant la station relue, comme après une création ou un don (`GuildController::leave`).
   - Preuve : test-23, section 5. Échec avec l'ancien code (`null` au lieu du métal), vert avec le nouveau.
2. **Message après un don.** Il disait « C'est fait. » alors que le texte prévu existait déjà (« Don enregistré : N métal. »). Toute autre action (analyse, installation) efface ce souvenir et garde le message générique (`CitadelPanel`).
   - Preuve : Vitest (`citadel.test.tsx`, `guild-event.test.tsx`). Les deux tests échouent sur le code d'avant.
3. **HQ, approbation d'une dissolution.** Le message et le bandeau d'état disaient la même phrase deux fois. Le message devient « Votre approbation est enregistrée. » ; le bandeau dit l'état.
   - Preuve : test-22. La phrase apparaît une seule fois ; échec avec l'ancien contrôleur (deux fois).
4. **Présence du joueur (0.2-5) : interblocage et erreur 500.**
   - Avant : `Auth::user()` faisait à chaque requête un `UPDATE users … last_seen_at` hors transaction. Même quand rien n'était à écrire, l'UPDATE verrouillait la ligne du joueur. Un don simultané du même joueur tient un verrou partagé sur cette ligne (clé étrangère du registre). MariaDB tuait alors l'UPDATE (code 1213), qui n'était pas relancé : la requête répondait 500.
   - Constaté au banc dans test-19 (10 dons simultanés : 5 acceptés et seulement 1 à 3 refus « donation_cap » au lieu de 5), trace dans le journal applicatif. Non vu en production, où le run-all est vert : la course y est plus rare, mais possible.
   - Correction : l'échéance est lue avec le compte ; l'écriture n'a lieu qu'une fois par heure ; une écriture qui échoue est notée (`presence_write_skipped`) sans empêcher de jouer, et elle sera faite à la requête suivante.
   - Preuve : test-19 vert trois fois de suite (rouge à chaque essai avant) ; test-22 (présence à la connexion et après 2 h) reste vert.

## DEC-179 : recette navigateur outillée

`recette-0.2.sh` met en place les situations sur la production, avec des comptes `zz_test_r*` (et `zz_test_rhq` pour le HQ avec `--hq`), et les supprime ensuite.

- Le métal vient de l'extraction, jamais d'un ajustement : le rapprochement de 03:00 ne signale rien.
- L'objectif de l'événement est ramené au stock + 10, sur la guilde de test seulement. Sinon l'installation ne serait visible qu'après trois jours de dons (300 + 100 par membre, plafond de 100 par jour).
- Les réglages du jeu ne sont jamais modifiés par le script. Ceux que la recette change par le HQ sont signalés par `etat` et `nettoyer`.

Liste des parcours : `docs/RECETTE-NAVIGATEUR-0.2.md`.

## DEC-180 : diagnostic de configuration en lecture seule

`bin/diag-config.sh` vérifie :
- `BAN_ALLOW` dans les deux `.env`, avec la même liste. Un blocage vaut pour les deux profils. Il vérifie aussi que la dernière adresse de connexion de chaque compte actif du HQ est exemptée ;
- `nosniff` (DEC-177) ;
- le module `headers` d'Apache ;
- les dossiers `storage/` ;
- les mêmes points sur web-vm-02 (`.env` comparés par empreinte, sans afficher d'adresse).

Il n'est pas dans `run-all.sh` : c'est un état d'exploitation, pas une régression du code. Corrections : `docs/DIAGNOSTIC-CONFIG.md`.

## DEC-181 (0.2-6-bis) : l'erreur 1020 de MariaDB 11.8 se rejoue comme un interblocage

**Constat en production** (test-23, 20/12) : 21 OK et 14 ECHEC. Des dons simultanés de membres différents échouent avec `1020 Record has changed since last read in table 'guild_wallets'` (et `'guilds'`). Chaque transaction en échec est annulée en entier : aucune donnée n'est abîmée (registres intacts, `cli_journal verify` conforme), mais le joueur reçoit une erreur 500.

**Cause.** MariaDB 11.6 et suivantes (production : 11.8.6) activent par défaut `innodb_snapshot_isolation`.
- Une transaction qui a déjà fait une lecture ordinaire, puis verrouille une ligne modifiée entre-temps par une autre transaction validée, reçoit 1020 au lieu d'attendre.
- Le jeu ne rejouait que 1213 (interblocage) et 1205 (attente trop longue).
- Le banc tournait sous MariaDB 10.11, où ce réglage est désactivé par défaut : le défaut n'y apparaissait pas.

**Correction.**
- 1020 est traité comme une erreur à rejouer dans `Station`, `Ledger`, `Guild`, `GuildEvents`, `GuildLife` et `Audit` (HQ) : la transaction est annulée et rejouée en entier, avec un instantané neuf. C'est le remède prévu par MariaDB.
- Les chemins du jeu passent de 3 à 5 essais (rafales de membres d'une même guilde).
- `Journal` ne l'avale plus : il la renvoie à l'appelant, comme 1213. Sinon une écriture du registre resterait sans son fait.

**Écarté :** désactiver `innodb_snapshot_isolation` pour les sessions du jeu. Cela retirerait une protection de la base, alors que rejouer la transaction suffit.

**Preuve, au banc réglé comme la production** (`innodb_snapshot_isolation=ON`, base derrière un mandataire qui ajoute 0,7 ms par paquet) :
- ancien code : 21 OK, 14 ECHEC, soit exactement la sortie de la production ;
- nouveau code : 35 OK, 0 ECHEC, neuf fois sur neuf ;
- `Station` et `Ledger` anciens seuls : 22 OK et 13 ECHEC, avec les messages 1020 affichés.

test-23 affiche désormais l'état de `innodb_snapshot_isolation` et, en fin de test, les messages des sorties inattendues.

**Hors de ce correctif :** les actions du HQ passent par `Db::tx`, sans reprise. Deux comptes du personnel qui agissent au même instant sur la même ligne recevraient une erreur propre, sans rien écrire à moitié. C'est rare (actions humaines, deux comptes), donc noté et laissé en l'état.

## Point ouvert résolu : lignes d'erreur du journal pendant `run-all.sh`

Les lignes `notification_invalid` (type « inconnu ») et `journal_write_failed (occurred_at NULL)` viennent de test-15, ligne 182. C'est le cas d'erreur voulu : il vérifie qu'une écriture du journal en erreur est avalée sans annuler la transaction. Vérifié en lisant le test et par l'heure des lignes au banc.

## Fichiers du lot

**Nouveaux :**
- `server/bin/diag-config.sh` ;
- `server/database/tests/test-23.sh`, `test-24.sh`, `export-chaines.sh`, `verify-export.php`, `recette-0.2.sh` ;
- `tools/restauration/pve-restore-test.sh` ;
- `docs/BILAN-ALPHA-0.2.md`, `DECISIONS-0.2-6.md`, `DIAGNOSTIC-CONFIG.md`, `RECETTE-NAVIGATEUR-0.2.md`, `RESTAURATION-BASE.md`.

**Modifiés :**
- `server/app/Http/GuildController.php`, `server/app/Security/Auth.php`, `server/hq/Controllers/GuildsController.php` ;
- 0.2-6-bis : `server/app/Game/Station.php`, `Ledger.php`, `Guild.php`, `GuildEvents.php`, `GuildLife.php`, `Journal.php`, `server/hq/Security/Audit.php`, et `test-23.sh` ;
- `server/database/tests/guild-cli.php` (commandes `donate`, `analyze`, `install`, `event_open`, `dissolve_due`, `succeed_due`), `run-all.sh` (test-23 et test-24), `test-22.sh` ;
- `src/ui/CitadelPanel.tsx`, `test/citadel.test.tsx`, `test/guild-event.test.tsx`.
