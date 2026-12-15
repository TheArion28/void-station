# VOID STATION - Decisions de la 0.1b-3 (affichage de l'energie cote joueur), hors V1.5 gelee

- DEC-079 [P] Les interfaces actuelles sont des PROTOTYPES FONCTIONNELS : on soigne la lisibilite, l'accessibilite et la justesse des informations, pas le rendu definitif (palette, typographie, animations, 3D). Les textes sont provisoires.
- DEC-080 [P] Le front n'invente rien : il affiche ce que l'API renvoie (batterie, eclairage, delestage, panne et temps restant). Aucun calcul d'energie cote client.
- DEC-081 [P] Teinte d'alerte provisoire : orange (deja la couleur d'accent secondaire) pour tout ce qui sort du fonctionnement nominal (marge negative, batterie pendant une panne, eclairage ou extracteur delestes, panne en cours). L'alerte n'est jamais portee par la couleur seule : chaque etat a aussi un libelle (« Delesté », « En cours »).
- DEC-082 [P] Priorite des messages de N.O.V.A. : relais en panne ou en reparation, puis panne de reacteur (batterie qui tient, extracteur delesté, extracteur non lance), puis etat normal.
- DEC-083 [P] L'extracteur ne peut pas etre lance pendant une panne : le bouton est desactive avec une explication ; si le serveur le refuse quand meme (panne activee entre la lecture et le clic), le code fault_active est traduit.
- DEC-084 [P] Relecture : 5 s pendant une reparation, 15 s extracteur en marche ou panne, 60 s au repos (avant : jamais). Une panne decidee par le personnel apparait ainsi sans recharger la page. Cout : une lecture par minute et par onglet ouvert.
- DEC-085 [O] Pas de notification sonore ni de clignotement pour une panne (a decider avec la direction artistique).
- DEC-086 [O] Station de guilde : apercu inchange (valeurs de demonstration).
