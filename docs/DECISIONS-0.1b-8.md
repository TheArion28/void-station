# Décisions 0.1b-8

Le lot est découpé en trois sous-lots, livrés et validés l'un après l'autre : **8A** compte de secours, **8B** journal du joueur, inbox et rapport de retour, **8C** événement d'instabilité.

## 8A : compte de secours du HQ (DEC-055, B13)

Procédure d'exploitation : `docs/COMPTE-DE-SECOURS.md`.

### Ce qui est livré

- **Grade `emergency`** (« Secours », poids 90), avec 10 permissions : lecture, plus les 4 approbations (grade, réinitialisation, ajustement, panne). Aucune demande, invitation ni désactivation.
- **Compte unique `secours`**, désactivé en permanence. Il ne s'ouvre que par `hq/cli_hq_breakglass.php open`, pour 5 à 120 min, avec un motif d'au moins 10 caractères.
- **Cycle du scellé** : `sealed`, puis `open`, puis `used`. La rotation est obligatoire avant une nouvelle ouverture.
- **Connexion** : mot de passe et un code de secours. Jamais de TOTP ni d'enrôlement.
- **Gardes `bg_protected`** dans `StaffAdmin`, `RoleChanges`, `Resets`, `Invitations` et dans les formulaires. Le grade est absent des listes attribuables.
- **Alertes `hq_alerts`** envoyées par le cron du jeu (`AlertMailer`, gabarit `hq_alert`). Bandeau et carte dans le HQ.

### Décisions de réalisation

- **DEC-101 : la branche de connexion dédiée est limitée au grade `emergency` et passe AVANT l'enrôlement et le TOTP.**
  - Le compte de secours ne peut jamais enrôler un 2FA, même si la base le met en « attente du second facteur ».
  - Un compte ordinaire sans TOTP confirmé reste refusé (`no_mfa`), même avec un code de secours valide. C'est prouvé par `test-14` et par la mutation M1.
- **DEC-102 : le scellé couvre aussi les identifiants.**
  - Il porte sur l'empreinte du mot de passe, le grade et l'état de chaque code de secours, en plus de l'état de la fenêtre.
  - La consommation d'un code re-scelle dans la même transaction, sous le verrou du scellé.
  - Réactiver un ancien code ou en ajouter un en base est donc détecté.
- **DEC-103 : fermer est toujours permis, mais une altération est signalée avant de re-sceller.** Elle n'est jamais effacée en silence. Une ouverture sur un scellé altéré est refusée, journalisée et signalée par une alerte critique.
- **DEC-104 : l'expiration est contrôlée à chaque requête du HQ, quel que soit le compte connecté, et à chaque connexion.**
  - Le tableau de bord et le bandeau relisent l'état **après** cette fermeture (piège 4).
  - `StaffAuth::check()` refuse en plus le compte de secours hors fenêtre, même si la fermeture automatique échouait. C'est prouvé par la mutation M3 : la session reste fermée.
- **DEC-105 : une seule source de temps, la base.** `opened_at`, `expires_at` et `closed_at` viennent de `UTC_TIMESTAMP()`, et toutes les comparaisons se font en SQL.
- **DEC-106 : la ressaisie du compte de secours consomme un code de secours** (décision du propriétaire). Une connexion suivie d'une approbation utilise 2 codes.
- **DEC-107 : contraintes `CHECK` en base, en défense en profondeur.**
  - Une seule ligne, durée de 5 à 120 min, motif obligatoire pour ouvrir, états cohérents.
  - Alerte sur une ligne, sans retour chariot, avec un type bien formé.
  - Le HQ dépose les alertes mais ne choisit ni leur date ni leur état d'envoi, et ne peut ni les modifier ni les supprimer.
- **DEC-108 : alertes jamais silencieuses.**
  - La connexion de secours exige que l'alerte soit déposée : sinon, aucune session n'est ouverte.
  - Une alerte n'est mise en file qu'une fois (mise à jour conditionnelle dans la même transaction que les e-mails).
  - Sans `ALERT_EMAIL`, l'alerte reste visible dans le HQ (« aucun destinataire »).
- **DEC-109 : `test-14` joue le cycle sur le vrai compte**, car la ligne du scellé est unique.
  - Il refuse de démarrer si une fenêtre est ouverte, et laisse le compte scellé avec une enveloppe inconnue.
  - Le propriétaire lance `rotate` après chaque passage.
  - L'outil de test `hq-test-helper.php bgshift` simule l'écoulement du temps en reculant la fenêtre, puis re-scelle.

### Fichiers

- **Migration et droits** : `013_hq_breakglass.sql`, `grants/013_hq_breakglass.sql`, `grants/013_hq_breakglass_revoke.sql`, `test-grants-013.php`.
- **Nouveaux fichiers** : `Hq\Security\Breakglass`, `hq/cli_hq_breakglass.php`, `App\Services\AlertMailer`, `test-14.sh`, `unit-alerts.php`.
- **Fichiers modifiés** :
  - `StaffAuth`, `StaffRepo`, `StaffAdmin`, `RoleChanges`, `Resets`, `Invitations` ;
  - `AuthController`, `DashboardController`, `StaffController` ;
  - les vues `_header`, `home`, `staff`, et `Labels` ;
  - `MailTemplates`, `cron.php` ;
  - les outils de test `check-load.php` et `hq-test-helper.php`.

## 8B : journal du joueur, notifications internes, rapport de retour (cahier V1.5 9.2 et 9.3)

### Ce qui est livré

- **`game_events`** : les faits constatés par le serveur, écrits par `Station` sous son verrou, dans sa transaction.
  - Types : extraction, relais réparé, panne commencée, panne terminée, délestage, stock plein.
  - Clés tirées de ce qui s'est passé : la clé du registre pour une extraction, l'identifiant de la panne ou de la période de veille.
- **`notifications`** : la boîte de réception du joueur (inbox).
  - Priorités : panne = critique ; délestage et fin de panne = important ; stock plein et relais réparé = information.
  - Contenu immuable : seule la date de lecture change.
- **Rapport de retour** (`GET /api/report`, `POST /api/report/ack`) et **inbox** (`GET /api/inbox`, `POST /api/inbox/read`, `POST /api/inbox/prefs`).
- **Front** : rapport et « Journal de bord » dans le panneau de station. Textes par identifiant de chaîne, priorité écrite en toutes lettres.
- **Outils** :
  - `cli_journal.php` (`cutoff`, `verify`) ;
  - `tools/preparer-lot.mjs` et `bin/deploy-lot.sh` : livraison en une commande ;
  - `run-all.sh` : toutes les suites et un tableau récapitulatif.

### Décisions de réalisation

- **DEC-110 : un fait d'extraction reprend la clé et le montant de l'écriture du registre.**
  - La règle « somme des faits = somme du registre » se vérifie donc **par jointure sur la clé**, et non par comparaison d'heures.
  - Sans rétro-remplissage, elle ne vaut qu'après la **date de coupure**. Celle-ci est posée une seule fois, après le déploiement du code (`cli_journal.php cutoff`), dans `game_settings`, que le jeu ne peut ni modifier ni supprimer.
- **DEC-111 : un journal jamais bloquant.**
  - Une erreur d'écriture est journalisée puis avalée, et un doublon (1062) est ignoré.
  - Seuls l'interblocage (1213) et l'attente de verrou (1205) sont relancés, car MariaDB a déjà annulé la transaction. `test-15` le prouve avec une vraie attente de verrou.
- **DEC-112 : le rapport de retour inscrit d'abord l'extraction en attente** (règlement), puis compte les faits jusqu'à une borne prise **avant** ce règlement.
  - Le métal du rapport inclut donc l'attente, et rien n'est jamais compté deux fois d'un rapport à l'autre.
  - Sans acquittement, la période commence à la création du compte ou à la date de coupure, la plus récente des deux.
- **DEC-113 : préférences et acquittement sont deux requêtes séparées**, chacune ne touchant que sa colonne.
  - Avec des droits par colonne, MariaDB exige pour `INSERT … ON DUPLICATE KEY UPDATE` le droit de modifier `user_id`, la clé, que le jeu n'a pas.
  - D'où le schéma « `INSERT IGNORE` de la ligne, puis `UPDATE` d'une seule colonne ». L'acquittement est monotone par sa condition `WHERE`.
- **DEC-114 : le délestage est notifié dès qu'il est constaté**, daté de son début exact. Les minutes exactes sont inscrites à la fin de la panne, tirées du même modèle que l'extraction.
- **DEC-115 : rapport et journal vivent dans le panneau de station, jamais en bloc flottant.**
  - Sur écran moyen (721 à 1199 px de large, grille inactive), le panneau s'arrête au-dessus de N.O.V.A. et défile (`layout.css`).
  - Mesuré sans chevauchement sur 10 tailles d'écran.
- **DEC-116 : l'inbox est relue toutes les 90 s**, une valeur distincte des rythmes de relecture de la station (5, 15 et 60 s).

### Fichiers

- **Migration et droits** : `014_journal.sql`, `grants/014_journal.sql`, `grants/014_journal_revoke.sql`, `test-grants-014.php`.
- **Serveur, nouveaux** : `Journal`, `Inbox`, `ReturnReport`, `JournalController`, `cli_journal.php`, `bin/deploy-lot.sh`, `test-15.sh`, `run-all.sh`.
- **Serveur, modifiés** : `Station` (faits et notifications), `routes.php`, `cron.php` (purge), `check-load.php`.
- **Front, nouveaux** : `useJournal`, `ReturnReport`, `Inbox`, `journalText`, `test/journal.test.tsx`.
- **Front, modifiés** : `client.ts`, `StationPanel`, `App`, `fr.game.ts`, `game.css`, `layout.css`, `test/server-mock.ts`.
- **Outil du poste** : `tools/preparer-lot.mjs`.

## 8C : événement d'instabilité énergétique avec calibration (cahier V1.5 7.2, état 8B section 5)

> Statut : **écrit et vérifié sur le banc de développement** (voir « Preuves »). Rien n'est validé en production tant que la sortie des commandes de la procédure n'a pas été collée.

### Ce qui est livré

- **Table `station_events`** (migration 015) : un événement par ligne, sa cible cachée, ses trois essais, sa fermeture et son effet. Un seul événement **ouvert** par joueur (clé unique sur `(user_id, is_open)`, où `is_open` vaut 1 ou `NULL`).
- **Règle** : 24 h, cible de 1 à 7, 3 essais à 5 métal. Réponse `low`, `high` ou `ok`. Réussite : batterie pleine plus 10 métal de prime, plafonnés à la place restante du stockage. Échec (essais épuisés ou délai dépassé) : batterie vidée.
- **Ouverture** : manuelle par `cli_event_open.php PSEUDO` ; automatique par le cron **seulement si `EVENTS_AUTO=1`** (désactivé par défaut) : extracteur lancé depuis 2 h au moins, hors panne, au plus un par semaine. Le HQ ne peut ni ouvrir, ni résoudre, ni même lire un événement.
- **Routes** : `GET /api/event`, `POST /api/event/calibrate` (le client n'envoie que `value`). Codes : `invalid_value` (422), `no_event`, `event_closed`, `attempts_exhausted`, `insufficient_funds` (409).
- **Journal** : faits `event_opened`, `calibration`, `event_succeeded`, `event_failed`, `event_effect` ; notifications ouverture (importante), réussite (information), échec (importante). Rapport de retour : compte les résultats, **jamais** les essais.
- **Front** : bloc de calibration **dans** le panneau de station, textes par identifiant, aucun nouveau minuteur.

### Décisions de réalisation

- **DEC-117 : l'état 8B fait foi sur le cahier V1.5.** Le cahier (7.2) parle de « bonus temporaire » et de « pénalité temporaire » ; l'état 8B précise batterie pleine plus 10 métal, ou batterie vidée. C'est ce dernier qui est implémenté. Un effet temporaire demanderait un second modèle d'énergie : à décider avant la 0.1c si on le souhaite.
- **DEC-118 : l'effet est appliqué par la station, sous son verrou, une seule fois, et seulement hors panne.** La batterie d'une panne est recalculée depuis sa batterie de départ : y écrire une valeur serait écrasé. Pendant une panne l'effet reste « en attente » (`effect_applied_at` vide) et s'applique à la première lecture qui suit la fin de la panne. Trois garde-fous indépendants empêchent une double application : le filtre de `lockCurrent`, la condition de `Station`, la clause `WHERE` de l'`UPDATE` (qui doit toucher exactement une ligne).
- **DEC-119 : ordre de verrouillage unique : station, puis événement, puis portefeuille.** L'événement est relu sans verrou, puis verrouillé par clé primaire : pas de verrou d'intervalle, donc pas d'interblocage entre deux requêtes du même joueur.
- **DEC-120 : le délai se constate à la lecture.** Un événement échu est fermé en échec dès la première lecture (même sans cron), **daté de son échéance exacte**, jamais de l'heure de la lecture. Le cron ferme ceux des joueurs absents.
- **DEC-121 : l'essai est débité dans la même transaction que son enregistrement.** Clé du registre `calib:<événement>:<n>`, clé de la prime `evbonus:<événement>`. Un solde insuffisant annule tout : l'essai n'est pas compté. La valeur est validée **avant** toute lecture (entier strict de 1 à 7 ; `"3"`, `3.5`, `true` sont refusés).
- **DEC-122 : la cible n'est jamais envoyée avant la fin.** Ni par l'API de l'événement, ni par le résumé joint à l'état de la station. Les indices affichés sont recalculés par le serveur à chaque lecture : le client ne conserve ni ne calcule rien.
- **DEC-123 : les contraintes CHECK de la table sont écrites sans résultat `NULL`.** MariaDB accepte une contrainte dont le résultat est inconnu : un événement « ouvert » sans marqueur `is_open` passait d'abord, et échappait à la clé unique. Toutes les comparaisons de colonnes nullables utilisent `<=>`. Le test des droits couvre ce piège.
- **DEC-124 : droits par colonne.** Le jeu peut lire et ajouter ; il ne peut modifier que `status, is_open, closed_at, outcome, attempts, try1..3, effect, effect_applied_at`. La cible, le joueur, l'origine et les dates sont immuables ; pas de `DELETE` : l'historique reste. Le HQ n'a aucun droit sur la table.
- **DEC-125 : pas de nouveau rythme de relecture.** L'événement est relu quand le résumé de la station change (ouverture, fermeture, effet), déjà relue à 5, 15 ou 60 s, et après chaque essai.
- **DEC-126 : `deploy-lot.sh` utilise `ENVIRON` et non `awk -v`** pour le filtre `--base` : `-v` interprète les barres obliques inverses, et `\.` devenait `.` (un nom comme `aXsql` passait pour une migration).

### Preuves (banc de développement, pas le serveur de production)

- Droits : `test-grants-015` 58 OK (jeu) et 6 OK (HQ) ; 4 mutations de droits toutes détectées ; retour arrière (révocation, `DROP TABLE`, purge de la version) puis réapplication rejoués.
- Serveur : `test-16` 101 OK ; 14 mutations détectées sur 16 (les 2 autres sont équivalentes : garde-fous redondants, retirer un seul ne change rien d'observable). `unit-instability` 52 OK (3 mutations détectées).
- Régression : toutes les suites antérieures identiques à leurs chiffres d'avant le lot ; les 13 échecs restants du banc sont les mêmes avant et après (VM2 et cache Apache absents du banc).
- Front : 45 tests (35 existants plus 10), 4 mutations détectées sur 5 (la cinquième est équivalente : le serveur envoie `null`).
- Mise en page (navigateur sans écran, API simulée dans le pire cas : panne en cours, rapport complet, journal ouvert, événement à 2 essais), 10 tailles de 320×568 à 1920×1080 : le bloc de calibration reste dans le panneau, sans débordement horizontal, boutons de 44 px en tactile. **9 tailles sans aucun chevauchement.** À **768×1024 en tactile**, `.modules` recouvre de 16 px le haut du panneau (1851 px²) ; à 320 px, le contenu du HUD déborde de son cadre pendant une panne. **Ces deux défauts sont identiques à l'octet près en 8B** (mêmes cotes mesurées sur `36bc86a`) : ils ne viennent pas de ce lot, et ne sont pas corrigés ici (hors périmètre). À traiter dans un lot d'interface dédié.

### Fichiers

- **Migration et droits** : `015_instability.sql`, `grants/015_instability.sql`, `grants/015_instability_revoke.sql`, `test-grants-015.php`.
- **Serveur, nouveaux** : `InstabilityRules`, `Instability`, `EventController`, `cli_event_open.php`, `test-16.sh`, `unit-instability.php`.
- **Serveur, modifiés** : `Station` (crochets de l'événement), `Ledger` (motifs), `hq/Labels.php`, `ReturnReport`, `routes.php`, `cron.php`, `cli_journal.php` (`verify`), `check-load.php`, `run-all.sh`, `station-cli.php`, `bin/deploy-lot.sh`.
- **Front, nouveaux** : `useEvent`, `Calibration`, `Countdown`, `test/event.test.tsx`.
- **Front, modifiés** : `client.ts`, `App`, `StationPanel`, `useGame`, `journalText`, `errors.ts`, `fr.game.ts`, `game.css`, `test/server-mock.ts`.

## 8C-bis : le journal suit l'événement, « tout marquer comme lu » ne marque que ce qui a été vu

Constaté sur le serveur de production après 8C : à la fin d'un événement (échec par essais épuisés), le message de fin était bien créé côté serveur (notification `event:28:end`), mais la boîte affichée n'en montrait que 2 sur 3. Le front ne relisait la boîte qu'à l'arrivée sur la page puis toutes les 90 s. Un clic sur « Tout marquer comme lu » a alors marqué lu, côté serveur, un message que l'écran n'avait pas encore montré (comportement hérité de 8B : `{"all":true}`).

### Décisions de réalisation

- **DEC-127 : la boîte est relue quand l'événement s'ouvre ou se ferme.** Le signal est celui que `useEvent` détecte déjà (le résumé `event.open` de la station, relu à 5, 15 ou 60 s ou renvoyé par l'essai). Aucun minuteur de plus (test « aucun nouveau minuteur » inchangé). Un état pas encore connu (`undefined`) n'est pas un changement : l'arrivée sur la station reste à **une seule** lecture de la boîte (test dédié).
- **DEC-128 : « tout marquer comme lu » devient « marquer lu jusqu'à une borne ».** `GET /api/inbox` renvoie `max_id`, le plus grand identifiant de l'instantané renvoyé ; `POST /api/inbox/read` accepte `{"ids":[…]}` **ou** `{"upto":N}` (entier ≥ 1), jamais les deux, jamais l'ancienne forme `{"all":true}` (422). Le serveur ne marque que `id <= upto`. Un message arrivé depuis reste non lu, **même si sa date est ancienne** (la borne porte sur l'identifiant, pas sur la date).
- **DEC-129 : la liste est un instantané cohérent.** `max_id` est lu en premier ; la liste et le compteur de non lues ne regardent que `id <= max_id`. Une notification insérée pendant la lecture n'est ni affichée ni comptée ni marquée par une borne : elle apparaît à la lecture suivante. Limite connue : cette cohérence **n'est pas testée en concurrence** (les tests n'ont qu'un client à la fois) ; elle est établie par la lecture du code, et le cas « arrivée après la liste » est testé.
- **Pas de migration, pas de nouveau droit** : la colonne `read_at` était déjà modifiable par le jeu.
- **Compatibilité** : une page restée ouverte avant le déploiement enverrait encore `{"all":true}` et recevrait un refus (422) au clic sur « Tout marquer comme lu » ; un rechargement de la page suffit. Choix assumé : une seule forme, plutôt qu'une branche de compatibilité à retirer plus tard.

### Preuves (banc de développement, pas le serveur de production)

- `test-15` : 57 OK (50 avant, 7 contrôles ajoutés). Le nouveau test a d'abord été joué sur l'ancien code serveur : **11 écarts** (donc il détecte). Mutations serveur : 6 détectées (borne ignorée, portée utilisateur, borne texte acceptée, garde `< 1` retirée, `max_id` à 0, erreur de syntaxe = arrêt net). Une septième mutation (« l'ancienne forme `all` acceptée ») était équivalente telle que je l'avais écrite ; le refus de `all` est prouvé par l'échec sur l'ancien code.
- Front : 48 tests (45 + 3). Mutations : 5 sur 5 détectées après l'ajout du test de lecture unique (la mutation « garde de l'état inconnu retirée » n'était pas détectée avant lui).
- Régression complète : toutes les autres suites identiques à leurs chiffres d'avant ; les 13 échecs du banc ont exactement les mêmes libellés qu'avant (VM2 et cache Apache absents du banc).
- Défauts connus et inchangés : les deux défauts de mise en page de 8B, l'erreur de lint de `Nova.tsx`.

### Fichiers

- **Serveur** : `app/Game/Inbox.php`, `app/Http/JournalController.php`, `database/tests/test-15.sh`.
- **Front** : `src/api/client.ts`, `src/state/useJournal.ts`, `src/App.tsx`, `test/server-mock.ts`, `test/event.test.tsx`.
- **Construction** : `server/public/index.html` et deux nouveaux fichiers dans `server/public/assets/` (le CSS ne change pas).
