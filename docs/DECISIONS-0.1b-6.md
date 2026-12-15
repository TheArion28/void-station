# VOID STATION - Decisions de la 0.1b-6 (DEC-098), hors V1.5 gelee

- DEC-098 [P] (etait [O]) Le rejeu d'une panne part de son DEBUT. Station::locked lit desormais les veilles a partir de la plus
  ancienne de : dernier reglage de la batterie, derniere inscription d'extraction, et debut de toute panne activee de ce joueur
  qui se termine apres cette borne (Station::pausesFrom). Sans panne qui recouvre la borne, la lecture est identique a la 0.1b-5.
  Constat prouve par test-12d AVANT correction (joueur A credite de 60 au lieu de 120), corrige ensuite.
  Aucune migration, aucun droit nouveau. La purge (DEC-097) protegeait deja ces periodes.
- DEC-100 [P] Captures de la 0.1b-5 validees sur le vrai jeu : bureau inchange, 390 x 844 et 650 x 390 sans chevauchement
  (le panneau de station defile en 650 x 390, comme prevu).
