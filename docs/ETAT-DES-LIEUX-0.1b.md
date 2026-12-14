# 0.1b - etat des lieux

## Prouve hors serveur (transcription Python verifiee)
- Le modele reproduit les 19 lignes de la feuille d'economie, 120 metal sur 0-60 min, batterie vide a t=60.
- Le PHP du modele transcrit = le modele de reference sur 20 000 cas aleatoires.
- Le metal produit (fenetre d'extraction qui saute les delestages) = simulation seconde par seconde, avec deux cadences de lecture differentes (400 scenarios, ecarts : 0).
- Les assertions de unit-energy.php (73 controles) rejouees sur la transcription : toutes coherentes.

## Non prouve (necessite le serveur)
- L'execution du PHP (Station.php, FaultActivator, HQ), de MariaDB, des droits, du cron.
- Le rendu des nouvelles pages du HQ dans un navigateur.
- Le front n'a pas ete modifie.
