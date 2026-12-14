# VOID STATION - Journal de l'étape 0

Référence gelée : Cahier des charges V1.5.

## Décisions ajoutées
- DEC-016 [P] Base de sécurité du « Prompt Admin » applicable dès l'Alpha 0.1a (ASVS 2 jeu, ASVS 3 admin). HQ complet en 0.2+.
- DEC-017 [O] Backend : Laravel (recommandé) ou routeur PHP maison. À trancher avant 0.1a.
- DEC-018 [O] Vues intérieures des modules : greybox d'un intérieur (commandement) après l'étape 0.
- DEC-019 [O] Écart de production assidu / occasionnel dû au plafond de stock (environ x8 sur 7 jours). À arbitrer avant 0.1a.

## Réalisé (greybox)
- OUTPOST compacte et CITADEL monumentale, visuellement opposées.
- Hotspots, panneaux holographiques, HUD, N.O.V.A. stade 1, textes par identifiant.
- Sélecteur de station avec transition, mode 2D de secours, clavier (Tab, Entrée, Échap).
- Ambiance audio par station (coupée par défaut).
- 3D en chargement différé : interface 230 Ko, Scene3D 1,16 Mo.
- Feuille d'économie §21.2 : tous les tests de la panne de référence OK.

## En attente pour le go/no-go
- FPS >= 30 et HUD < 3 s, mesurés hors RDP sur un vrai PC.
- Test avec 5 personnes (réacteur trouvé < 60 s, stations distinguées sans titre).
- Hypothèses de la feuille : réparation du réacteur à t = 90 min, dépense totale du stock à chaque visite.

Développement : WS2K25-APT, C:\Dev\void-station, Vite en local uniquement.