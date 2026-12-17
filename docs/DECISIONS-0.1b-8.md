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
