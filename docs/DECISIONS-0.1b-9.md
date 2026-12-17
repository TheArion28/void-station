# Decisions du lot 0.1b-9 (finitions et robustesse)

Lot sans migration, sans changement de droits, sans changement serveur applicatif. Il ne touche que le script de recapitulatif des tests,
l'organisation d'un fichier du front et deux regles CSS. Il part de l'etat apres le lot 0.1b-8C-bis.

## DEC-130 - run-all.sh : la variable `LINES` devient `RECAP`
`LINES` est une variable speciale de bash (hauteur du terminal). Dans un vrai terminal (SSH), bash la reecrit apres chaque commande
externe : le premier element du tableau devenait « 24 », ligne parasite sous l'en-tete RECAPITULATIF. Le tableau s'appelle maintenant `RECAP`.
Purement cosmetique : le comptage des ECHEC (`TOTAL_KO`) n'etait pas touche.
Preuve (banc, terminal reel de 24 lignes via `script`) : avec l'ancien nom, la ligne « 24 » apparait ; avec `RECAP`, elle disparait.

## DEC-131 - `gameMessage` sort de `Nova.tsx`
La regle de lint `react-refresh/only-export-components` refusait qu'un fichier de composant exporte aussi une fonction. La fonction
`gameMessage` (message de N.O.V.A. selon l'etat de la station) est dans `src/ui/novaMessage.ts`. Comportement identique ;
`test/nova-fault.test.tsx` importe depuis le nouveau fichier. `eslint .` : 1 erreur avant, 0 apres.

## DEC-132 - mise en page des ecrans moyens et tactiles (721 a 1199 px, et tactile hors grille)
Defauts mesures dans Chrome (probe de recouvrement de rectangles, 11 tailles/modes, journal ouvert et ferme) :
- HUD sur le selecteur de station (48 px de large a 768 px), N.O.V.A. sur le bouton audio (17 px) : le HUD et N.O.V.A. etaient centres
  avec une largeur plafonnee a 50 % de l'ecran. Entre 721 et 1199 px ils occupent maintenant l'espace libre a droite de ces elements
  (HUD : a droite de 252 px ; N.O.V.A. : a droite de 118 px).
- Tactile (boutons de 44 px) : selecteur sur modules (4 px) et modules sur panneau de station (16 px). Les modules descendent a 112 px,
  le panneau a 264 px, sa hauteur maximale est reduite d'autant. Vaut aussi pour les tablettes larges (ex. 1366x1024 tactile).
Avant : recouvrements sur 7 des 11 combinaisons. Apres : 0 sur les 22 mesures (11 combinaisons x journal ouvert/ferme).
Le grand ecran a la souris (1200 px et plus) et la grille des petits ecrans (720 px et moins) sont inchanges.

### Non corrige, et pourquoi
- Panne a 320 px (« debordement du HUD ») : non reproduit. Mesure avec la panne active sur 320x568, 320x480 et 360x640 : ni debordement
  horizontal du HUD, ni recouvrement. Rien n'a ete modifie pour ce point.
- Telephone couche tres bas (568x320) : HUD, modules et N.O.V.A. depassent la hauteur de l'ecran (recouvrements de 17 et 27 px).
  Il faut un vrai redessin de cette disposition, laisse a la direction artistique.
- Le test de mise en page est une mesure faite hors depot (Chrome sans interface, banc). Aucun test automatique du depot ne mesure la
  mise en page : jsdom ne calcule pas les rectangles.
