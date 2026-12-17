# Compte de secours du HQ (DEC-055, B13)

## À quoi il sert

La classe C exige deux comptes : celui qui demande et un **autre** qui approuve. Tant que le fondateur est seul, aucune action de classe C n'est possible : changement de grade, réinitialisation, ajustement de métal, panne.

Le compte de secours est ce deuxième approbateur. Il n'est **jamais** un accès permanent.

Il **ne sert pas** à récupérer un accès perdu au fondateur. Il ne peut pas agir sur le fondateur, qui reste intouchable. Pour ce cas, voir `docs/HQ-RECUPERATION.md`.

## Règles

- **Un seul compte**, `secours`, de grade « Secours » (`emergency`, poids 90). Il est **désactivé en permanence**.
- Il ne s'ouvre **que par la commande SSH**, pour **5 à 120 minutes**, avec un motif d'au moins 10 caractères. Il se referme **seul**.
- L'expiration est contrôlée à chaque requête et à chaque connexion du HQ. Elle ne dépend d'aucune tâche planifiée.
- **Une seule source de temps** : l'heure de la base (`UTC_TIMESTAMP()`). L'horloge des VM n'intervient jamais.
- **Permissions** : lecture (tableau de bord, journal, personnel, économie, pannes) et **approbations** seulement. Le compte ne peut rien demander, ni inviter, ni désactiver.
- **Connexion** : identifiant `secours`, mot de passe et **un code de secours**. Jamais de TOTP, jamais d'enrôlement.
- **Chaque code ne sert qu'une fois.**
  - Une connexion consomme un code.
  - **Chaque ressaisie consomme aussi un code**, y compris celle d'une approbation. C'est voulu.
  - Une connexion suivie d'une approbation utilise donc **2 codes**. Avec 10 codes, on peut ouvrir une session et approuver jusqu'à 9 demandes.
- **Chaque ouverture consomme le scellé** : il passe de `sealed` à `open`, puis à `used`. Une **rotation** est obligatoire avant toute nouvelle ouverture. Elle produit un nouveau mot de passe et 10 nouveaux codes, et invalide tous les anciens.
- Le compte **ne se gère que par la commande SSH**. Les écrans du HQ refusent de le désactiver, de changer son grade (vers ou depuis Secours), de le réinitialiser ou d'inviter avec ce grade (message « bg_protected »). Le grade n'apparaît dans aucune liste.
- Un bandeau **« COMPTE DE SECOURS OUVERT »** s'affiche sur toutes les pages du HQ pendant une fenêtre. Le tableau de bord montre l'état du scellé et les 10 dernières alertes.

## Le scellé

La ligne unique de `hq_breakglass` porte un HMAC (`seal_mac`). Sa clé est dérivée de `HQ_AUDIT_KEY`, mais reste distincte de la clé qui signe le journal d'audit. Il couvre :

- l'état, la génération et les dates de la fenêtre ;
- le motif de l'ouverture ;
- l'identifiant, le grade et l'empreinte du mot de passe du compte ;
- la liste des codes de secours, chacun avec son état (utilisé ou non).

Chaque écriture prévue par la procédure re-scelle dans la même transaction : création, ouverture, consommation d'un code, fermeture et rotation. Toute autre modification de la base est détectée.

| Anomalie | Signification |
|---|---|
| `seal_mac` | la base a été modifiée hors procédure (dates, mot de passe, code ajouté, ancien code réactivé…) |
| `role_changed` | le grade du compte a été modifié |
| `staff_not_active` | fenêtre ouverte mais compte désactivé |
| `staff_active_unexpected` | compte actif hors fenêtre |
| `totp_present` | un secret TOTP confirmé a été ajouté au compte |

Une anomalie **bloque l'ouverture**. La commande dépose alors une **alerte critique** et journalise le refus.

Une fermeture reste toujours possible. Si le scellé était altéré, la fermeture le signale **avant** de re-sceller : une altération n'est jamais effacée en silence.

La **rotation** rétablit un état connu : nouveaux secrets, compte désactivé, grade rétabli et TOTP invalidé. Elle signale l'anomalie constatée.

## Commandes (web-vm-01, root)

Toujours sous le compte du HQ. **Ne jamais rediriger la sortie vers un fichier** : l'enveloppe n'est écrite nulle part.

```bash
V=/var/www/voidstation.shendow.fr
BG="runuser -u vs-hq -- php $V/hq/cli_hq_breakglass.php"
$BG status                                   # état, codes restants, anomalies (code 1 s'il y a une anomalie)
$BG create                                   # UNE seule fois : crée le compte et affiche l'enveloppe
$BG open 30 Approbation du changement de grade de X, fondateur seul
$BG close                                    # fermeture immédiate
$BG rotate                                   # nouvelle enveloppe (obligatoire après chaque ouverture)
```

Codes de sortie : 0 fait, 1 refusé (la raison est affichée), 2 usage ou erreur technique.

## Procédure d'utilisation

1. Le fondateur dépose sa demande de classe C dans le HQ.
2. `$BG status` doit afficher `etat : sealed` et `anomalies : aucune`. Sinon, **arrêtez** : voir « Incident ».
3. `$BG open 30 <motif précis>`. Une alerte critique part par e-mail.
4. Dans un **autre navigateur** (ou une fenêtre privée), connectez-vous au HQ avec `secours`, le mot de passe de l'enveloppe et le premier code non barré. **Barrez le code sur l'enveloppe.**
5. Approuvez la demande : la ressaisie demande le mot de passe et le code suivant. **Barrez-le.**
6. `$BG close` dès que c'est fini, sans attendre l'expiration.
7. `$BG rotate`, imprimez la nouvelle enveloppe et rangez-la hors ligne. **Détruisez l'ancienne.**

## L'enveloppe

- Elle est imprimée ou recopiée à la main, et rangée hors ligne. Pas de photo, pas de gestionnaire de mots de passe synchronisé.
- Elle n'est **jamais** journalisée ni stockée en clair : seules les empreintes sont en base. `test-14.sh` le vérifie sur toute la base et sur tous les journaux.
- Après une rotation, l'ancienne enveloppe ne sert plus à rien. Détruisez-la quand même.

## Alertes

Le HQ dépose les alertes dans `hq_alerts`. Il ne peut ni les modifier ni les supprimer. Le **cron du jeu** les envoie par e-mail, car le HQ n'a pas accès à la messagerie.

| Événement | Niveau |
|---|---|
| ouverture (`bg_open`), scellé altéré (`bg_seal_invalid`) | critique |
| connexion (`bg_login`), fermeture (`bg_close`) | attention |
| création (`bg_create`), rotation (`bg_rotate`) | information |

**Destinataires** : ajoutez `ALERT_EMAIL=adresse1,adresse2` (5 adresses au plus) dans `config/game/.env` **sur les deux VM**.

Sans destinataire valide, l'alerte est marquée « aucun destinataire » et reste visible dans le HQ. Une alerte n'est jamais envoyée deux fois.

Une connexion de secours sans alerte est impossible : si l'alerte ne peut pas être déposée, aucune session n'est ouverte.

## Incident

Les situations suivantes sont à traiter comme un incident :

- une alerte que vous n'attendiez pas ;
- une anomalie dans `status` ;
- un bandeau « ouvert » sans ouverture de votre part.

Procédure :

1. `$BG close` si une fenêtre est ouverte.
2. Notez la sortie de `$BG status`, puis lisez le journal d'audit (`breakglass.*`, `staff.login`) et les alertes du tableau de bord.
3. Vérifiez la chaîne d'audit : `runuser -u vs-hq -- php $V/hq/cli_hq_audit_verify.php`.
4. `$BG rotate`, puis détruisez l'ancienne enveloppe. Notez date, motif et constat dans `docs/JOURNAL.md`.

## Tests

- `test-grants-013.php game|hq` : droits et contraintes de la base.
- `unit-alerts.php` : gabarit d'e-mail et destinataires.
- `test-14.sh` : cycle complet.
  - **Il utilise le VRAI compte de secours**, car la ligne du scellé est unique.
  - Il refuse de démarrer si une fenêtre est ouverte.
  - Il laisse le compte scellé avec une enveloppe que personne ne connaît.
  - **Après chaque passage, lancez `$BG rotate`** pour obtenir votre enveloppe.
  - Ses alertes (une vingtaine) restent dans l'historique et partent par e-mail.

## Retour arrière

Seulement si `create` n'a jamais été lancé. Sinon, laissez le compte scellé : il est inerte.

```bash
$V/bin/apply-grants.sh $V/database/grants/013_hq_breakglass_revoke.sql
mariadb --defaults-extra-file=/root/.void-migrate.cnf -e "DROP TABLE hq_alerts; DROP TABLE hq_breakglass; DELETE FROM hq_roles WHERE slug='emergency'; DELETE FROM schema_migrations WHERE version='013_hq_breakglass';"
```

Si le compte existe déjà, il faut d'abord retirer ses lignes (`hq_breakglass`, `hq_mfa_backup_codes`, `hq_staff`) avec le compte de migration. Ces suppressions ne seraient pas journalisées dans l'audit : notez-les dans `docs/JOURNAL.md`.
