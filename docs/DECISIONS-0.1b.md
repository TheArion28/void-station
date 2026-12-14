# VOID STATION - Decisions de l'Alpha 0.1b (energie et pannes), hors V1.5 gelee

- DEC-069 [P] Modele d'energie : pas de 10 minutes alignes sur le debut de la panne, decision constante sur un pas, fonction PURE de l'historique (batterie au debut de la panne, debut, fin, instant, extracteur voulu). Unites entieres (batterie en UP.minute). Reproduit la feuille d'economie ligne par ligne. Un modele continu a la seconde a ete ecarte : il oscillait selon la cadence des lectures et divergeait de la feuille.
- DEC-070 [P] Valeurs de la feuille d'economie conservees : reacteur 30 UP (15 en panne), commandement 8, survie 5, extracteur 12, eclairage 3, batterie 30 UE (depart 10 UE), charge et decharge 10 UP. La demande avec extracteur passe de 20 a 28 UP.
- DEC-071 [P] Pas de rattrapage : le metal ne se produit que pendant les secondes ou l'extracteur est alimente. La fenetre d'extraction saute les intervalles delestes.
- DEC-072 [P] Une panne est demandee par le HQ en classe C (ressaisie, motif, approbation par un AUTRE compte), par station, de 10 a 180 minutes par pas de 10. Le JEU l'active (cron ou premiere lecture) en revérifiant : demandeur different de l'approbateur, duree, fraicheur de l'approbation (24 h), au plus 10 pannes actives en meme temps. Elle se termine seule. Pas de reparation anticipee par le joueur.
- DEC-073 [P] L'extracteur ne peut pas demarrer pendant une panne (409 fault_active) : le regime de la batterie ne change jamais au milieu d'un calcul.
- DEC-074 [P] Stations existantes a la migration : batterie pleine (30 UE). Nouvelles stations : 10 UE (scenario de reference).
- DEC-075 [P] Droits MariaDB : le HQ cree et decide (colonnes de la demande, statut, decision) ; le jeu lit et ne modifie que son resultat (statut, debut, fin, batterie de depart, code). Aucun verrou de ligne n'est pris sur station_faults.
- DEC-076 [P] Reponse de l'API station : champs ajoutes sans modifier les existants (energy.lighting, energy.battery.{stored,max,percent}, energy.fault.{ongoing,ends_in}, extractor.shed). Toutes les cles sont UNIQUES dans la reponse.
- DEC-077 [O] Front : pas encore d'affichage de la batterie, de la panne ni du delestage (l'API les fournit). Un code d'erreur fault_active est affiche par le message generique tant que fr.game.ts ne le traduit pas.
- DEC-078 [O] Pas de panne automatique ni aleatoire : uniquement decidee par le staff.
