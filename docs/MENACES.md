# VOID STATION - Modèle de menace (validé)

Domaines : voidstation.shendow.fr (jeu) / hq-voidstation.shendow.fr (HQ).
Actifs : métal et énergie (ledger), comptes joueurs, comptes staff, confiance.

## Jeu
G1 Double dépense : idempotence, SELECT ... FOR UPDATE, transaction.
G2 Requête falsifiée : coûts calculés côté serveur uniquement.
G3 Horloge client : temps serveur uniquement.
G4 Cron sur les deux VM : verrou en base, ticks idempotents.
G5 Force brute : limitation de débit en base, Argon2id, dummyHash.
G6 Création massive de comptes : vérification e-mail, limitation de débit.
G7 XSS : échappement, CSP sans unsafe-inline.
G8 IDOR : user_id pris dans la session uniquement.
G9 Bascule : sessions en base, cookie __Host-.
G10 Apache non rechargé sur VM2 : configtest et reload sur les deux VM.

## HQ
H1 Mot de passe volé : TOTP obligatoire, codes de secours.
H2 Session volée : 15 min d'inactivité, 8 h maximum, pas de remember.
H3 XSS du jeu vers le HQ : sous-domaine dédié, CSP dédiée, pool FPM dédié.
H4 Escalade : outranks côté serveur, interdiction de modifier son propre rôle.
H5 Ajustement frauduleux : motif obligatoire, ledger, audit, double validation au-delà d'un plafond.
H6 Effacement des traces : audit en ajout seul, chaînage par hash.
H7 Énumération : messages génériques, temps constant.
H8 CSRF : jeton, SameSite=Strict, confirmation.
H9 Indexation : noindex et X-Robots-Tag.
H10 Comptes abandonnés : invitations limitées dans le temps, revue des accès.
H11 Privilèges SQL : void_app et void_hq aux droits minimaux.
H12 Secrets : .env hors webroot, 640, jamais commité.
H13 Export massif : permission dédiée, audit, limitation de débit.
H14 Téléversement : aucun en 0.1a.
H15 Perte de l'audit lors d'une bascule : audit en base.