# Sauvegarde des cles de VOID STATION

## Ce qui est protege, et ce que coute une perte
| Cle | Fichier | Si elle est perdue |
|---|---|---|
| `LEDGER_KEY` | `config/game/.env` | Le registre du metal n'est plus verifiable (les signatures ne peuvent plus etre recalculees). Le jeu continue, mais plus aucune garantie d'integrite : rapprochement quotidien aveugle. |
| `HQ_ENC_KEY` | `config/hq/.env` | Les secrets TOTP du personnel deviennent illisibles : tous les comptes du HQ doivent se reenroler (procedure SSH, pas d'acces au HQ entre-temps). |
| `HQ_AUDIT_KEY` | `config/hq/.env` | Le journal d'audit du HQ n'est plus verifiable. |

Ces trois cles ne changent jamais tant qu'on ne les fait pas tourner : **une seule sauvegarde suffit**, a refaire apres toute rotation.

## Principe
Un seul fichier chiffre (AES-256, derivation PBKDF2 a 600 000 iterations) contient les trois cles. Il se copie sans risque a plusieurs endroits **tant que la phrase de passe est rangee ailleurs**. Le fichier seul est inutilisable ; la phrase de passe seule est inutile. Il faut donc proteger les deux separement, et pouvoir retrouver les deux.

## Faire la sauvegarde (web-vm-01, root via `su -`)
1. Depuis le depot, envoyer `server/bin/void-keys.sh` avec WinSCP dans `/home/admddurand/`, puis :
   ```
   install -m 750 -o root -g root /home/admddurand/void-keys.sh /usr/local/sbin/void-keys.sh
   rm /home/admddurand/void-keys.sh
   void-keys.sh fingerprints
   ```
   Notez les empreintes affichees : elles permettent de reconnaitre les cles sans les montrer.
2. Choisissez une phrase de passe de plusieurs mots (20 caracteres minimum), **differente de tous vos autres mots de passe**, puis :
   ```
   void-keys.sh backup
   ```
   La commande relit aussitot le fichier et confirme `RELECTURE OK`.
3. Telechargez `/root/void-keys/void-keys-AAAAMMJJ-HHMM.enc` avec WinSCP. Comparez son empreinte (`sha256sum`, Get-FileHash) avec celle affichee a l'ecran.

## Ou ranger quoi (regle des trois endroits)
| Quoi | Ou | Pourquoi |
|---|---|---|
| Fichier `.enc` | votre PC **et** une cle USB rangee hors de la maison/du bureau (ou un stockage cloud personnel) | il peut etre expose sans danger |
| Phrase de passe | votre gestionnaire de mots de passe **et** une copie papier dans un lieu ferme | si le gestionnaire est perdu, le papier sauve ; si le papier est perdu, le gestionnaire sauve |
| Empreintes courtes | avec le fichier | pour savoir a quelle version correspond la sauvegarde |

**Ne pas faire :** ranger le fichier et la phrase de passe au meme endroit ; envoyer la phrase de passe par messagerie ; la coller dans ce chat ; sauvegarder les trois cles en clair dans un tableur ou une note.

## Verifier que la sauvegarde est bonne (a faire tout de suite, puis une fois par an)
Reposez le fichier telecharge sur le serveur (`/root/`), puis :
```
void-keys.sh verify /root/void-keys-AAAAMMJJ-HHMM.enc
```
Resultat attendu : une ligne `identique` par cle, puis `VERIFICATION OK`. C'est la seule preuve que le fichier ET la phrase de passe fonctionnent. Une sauvegarde jamais testee n'est pas une sauvegarde.

## Restaurer (perte d'un fichier `.env`, nouveau serveur)
1. Recreer les fichiers `config/game/.env` et `config/hq/.env` avec leurs autres reglages et les bons droits (`root:vs-game 640` et `root:vs-hq 640`).
2. `void-keys.sh restore /root/void-keys-AAAAMMJJ-HHMM.enc` : seules les cles **absentes** sont ecrites. Si une cle existe avec une autre valeur, la commande refuse (`--force` pour remplacer, a n'utiliser que si vous savez pourquoi).
3. Supprimer les fichiers `.avant-restauration` apres controle.
4. Controler : `void-keys.sh verify ...`, puis `runuser -u vs-game -- php /var/www/voidstation.shendow.fr/app/cli_reconcile.php` (doit afficher `OK anomalies=0`) et `runuser -u vs-hq -- php /var/www/voidstation.shendow.fr/hq/cli_hq_audit_verify.php` (doit afficher `CLEAN`).

## Rotation (hors sujet ici, mais a savoir)
`HQ_ENC_KEY` peut tourner sans coupure (ancienne cle gardee en `HQ_ENC_KEY_OLD`, incluse dans la sauvegarde). `LEDGER_KEY` et `HQ_AUDIT_KEY` ne peuvent pas tourner simplement : il faudrait resigner tout l'historique. Elles sont donc a sauvegarder avec le plus grand soin.

## Limites assumees
- Une phrase de passe faible ou devinee annule le chiffrement : d'ou les 20 caracteres minimum et le conseil d'une phrase.
- Si le fichier ET la phrase de passe sont perdus, les cles sont irrecuperables : c'est voulu.
- Cette procedure sauvegarde les cles, pas la base de donnees (sauvegarde de MariaDB : a traiter separement, voir le reste a traiter).
