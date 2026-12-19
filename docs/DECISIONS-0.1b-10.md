# Decisions du lot 0.1b-10 (securite avant alpha invitee)

Migration 016 (table `ip_bans`), nouveaux droits (fichier `016_security.sql`, avec un declencheur), code serveur (blocage automatique,
purge des comptes jamais actives), un outil SSH pour lever un blocage. Pas de changement du front. Part de l'etat apres le lot 0.1b-9.
Retour arriere : `database/grants/016_security_revoke.sql`, puis `DROP TABLE ip_bans` et le retrait de la ligne `016_security` de `schema_migrations`
(commandes dans le journal de livraison), puis le code precedent (sauvegarde de `deploy-lot.sh`).

## DEC-133 - blocage automatique des adresses IP (proposition du dossier de reprise, 12.2)
15 evenements de securite (`security_events` : echecs de connexion, de 2FA, CSRF, limites de debit, acces interdits, chemins de scan) d'une meme
adresse en 10 minutes -> blocage d'une heure. Les chiffres sont des constantes de `BanRules` (testees par `unit-ban`).
- Le compteur est evalue apres CHAQUE evenement (`SecurityLog::record` -> `IpBan::afterEvent`), jamais a la lecture : une requete refusee
  n'ecrit aucun evenement, donc un flot de requetes bloquees ne remplit pas la table.
- Une seule ligne active par adresse, meme sous requetes simultanees (`INSERT ... SELECT ... WHERE NOT EXISTS`).
- Apres une levee, le compteur repart de zero : seuls les evenements posterieurs au dernier blocage ou a sa levee comptent. Sans cela,
  un seul nouvel evenement re-bloquerait aussitot l'adresse qu'on vient de liberer.
- Le temps vient de MariaDB (`UTC_TIMESTAMP`), jamais de l'horloge de PHP.
- Reponse a une adresse bloquee : `403`, `Retry-After`, un texte sobre sans detail. `/health` reste servi (surveillance).
- Panne de la base pendant la verification : on sert quand meme (journal `ban_check_failed`). Un blocage est une protection, pas une
  condition d'acces : mieux vaut ne pas fermer le jeu a tout le monde pour une panne.
- Jamais bloquees : `127.0.0.1` / `::1` (y compris `::ffff:127.0.0.1`), les adresses illisibles (celles que `ip_bin()` ramene a quatre zeros),
  et la liste `BAN_ALLOW` du `.env` (adresses exactes, 50 au plus, pas de plage).
- Limite connue : une adresse IPv6 est bloquee telle quelle (pas de regroupement par /64). Un attaquant qui change d'adresse dans son /64
  contourne le blocage. Limite connue aussi : des joueurs derriere une meme adresse (ecole, entreprise) partagent le compteur ;
  `BAN_ALLOW` et la levee par SSH sont la parade.

## DEC-134 - levee par SSH avec audit signe, pas de page HQ pour l'instant
`runuser -u vs-hq -- php hq/cli_hq_ban.php list|status|lift`. La levee ecrit `lifted_at/lifted_by/lift_reason` ET une entree `ban.lift`
dans le journal d'audit signe, dans UNE transaction : si l'audit echoue, la levee echoue. Le HQ ne peut modifier que ces trois colonnes
(droit par colonne) ; le jeu cree des blocages mais ne peut ni en lever ni en modifier. Personne ne peut supprimer une ligne : l'historique reste.
La page HQ pour lever un blocage est reportee (elle demande un role, un 2FA recent et une vue) : l'outil SSH suffit pour une alpha invitee.

## DEC-135 - purge des comptes jamais actives (DEC-039)
Un compte `pending`, sans e-mail verifie, cree il y a plus de 7 jours est supprime par le cron (toutes les 10 minutes, 200 au plus par passage).
Chaque suppression est une instruction separee qui repete les conditions ; un compte qui a deja une trace (station, portefeuille...) est
protege par les cles etrangeres (RESTRICT) : l'erreur est journalee (`account_purge_skipped`), le passage continue.
Defense en profondeur : le jeu n'a le droit `DELETE` sur `users` QU'AVEC un declencheur (`users_guard_delete`) qui refuse (erreur 1644)
toute suppression par `void_app` d'une ligne qui ne remplit pas ces conditions. Une faute dans le code de purge ne peut donc pas effacer
un compte actif. Le declencheur est cree par le fichier de droits (applique par root sur l'hote de la base), pas par la migration :
le compte de migration n'a peut-etre pas le droit `TRIGGER`.
Les deux garde-fous sont testes separement : `test-grants-016` (le declencheur, avec le profil du jeu) et `test-17` section F (la purge).
Mutation : conditions de la purge retirees ET declencheur remplace par un declencheur vide -> 4 echecs (compte de 6 jours, e-mail verifie,
actif, suspendu supprimes) ; declencheur retire seul -> 4 echecs au test des droits.

## DEC-136 - `nosniff` sur les fichiers statiques : reglage de l'hote web, pas du depot
Toutes les reponses PHP envoient deja `X-Content-Type-Options: nosniff` (`Headers::send`). Seuls les fichiers servis directement par Apache
(`/assets/*`) ne l'ont pas, et la configuration du vhost est hors du depot. Le lot ne la touche pas : il fournit le diagnostic
(`curl -sI` sur un fichier de `/assets/`, `apachectl -M | grep headers`) et la ligne a ajouter si besoin.

## Hors lot
Page HQ pour lever un blocage ; purge des demandes de grade HQ expirees ; purge de `security_events` et de `login_history` (la table
grossit, a traiter avant d'ouvrir largement) ; regroupement IPv6 par /64.
