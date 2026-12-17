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
