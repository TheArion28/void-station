# Blocage automatique des adresses IP : exploitation

## Principe
15 evenements de securite d'une meme adresse en 10 minutes -> blocage d'une heure (reponse 403). Detail et limites : `DECISIONS-0.1b-10.md` (DEC-133).

## Voir
```
runuser -u vs-hq -- php /var/www/voidstation.shendow.fr/hq/cli_hq_ban.php list            # blocages en cours
runuser -u vs-hq -- php /var/www/voidstation.shendow.fr/hq/cli_hq_ban.php list --tous      # les 30 derniers
runuser -u vs-hq -- php /var/www/voidstation.shendow.fr/hq/cli_hq_ban.php status 203.0.113.7
```
Le journal applicatif contient une ligne `autoban` a chaque blocage (adresse, nombre d'evenements).

## Lever un blocage (un joueur legitime enferme dehors)
```
runuser -u vs-hq -- php /var/www/voidstation.shendow.fr/hq/cli_hq_ban.php lift NUMERO Motif d'au moins dix caracteres
```
La levee est inscrite dans le journal d'audit signe (`ban.lift`). Le compteur de l'adresse repart de zero.

## Ne jamais bloquer une adresse (la votre, un bureau, un partenaire)
Dans `config/game/.env` (et `config/hq/.env` pour le HQ), ligne : `BAN_ALLOW=203.0.113.7,198.51.100.9` (adresses exactes, 50 au plus, pas de plage).
Fichier `.env` : jamais dans Git. Les adresses locales (127.0.0.1, ::1) ne sont jamais bloquees.

## Si vous vous enfermez dehors
Le blocage dure une heure au plus. Connectez-vous en SSH (le blocage ne concerne que les requetes web), `list`, puis `lift`.

## Limites
- IPv6 : bloquage par adresse exacte, pas par /64.
- Plusieurs joueurs derriere une meme adresse : compteur partage.
- Les requetes bloquees n'ecrivent rien : ni evenement, ni journal (pas de remplissage de la base).
