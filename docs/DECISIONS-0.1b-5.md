# VOID STATION - Decisions de la 0.1b-5 (purge des veilles, mise en page petit ecran), hors V1.5 gelee

- DEC-096 [P] (etait [O]) Purge des periodes de veille : faite par le cron, avec les autres purges (toutes les 10 minutes).
- DEC-097 [P] Regle de purge (App\Game\PausePurge) : une periode est supprimee seulement si elle est FERMEE depuis plus de 30 jours,
  qu'elle se termine plus d'un jour avant la borne de lecture du calcul (la plus ancienne de stations.battery_at et
  stations.last_extracted_at, deux dates qui ne font qu'avancer), et qu'aucune panne activee de ce joueur ne la precede en se
  terminant apres cette borne. Selection sans verrou, suppression par identifiant avec reverification, 500 lignes au plus par
  passage. Droit ajoute : DELETE sur station_pauses pour void_app (grants/012). Le debut d'une periode et son joueur restent non
  modifiables ; le HQ n'a toujours aucun droit sur la table.
- DEC-098 [O] Constat a verifier (anterieur a la 0.1b-5, non corrige) : apres le repli d'une panne terminee, Station::locked charge
  les veilles a partir de min(battery_at, last_extracted_at), alors que le rejeu d'une panne (EnergyModel::outages) part de son
  DEBUT. Si une inscription d'extraction a eu lieu pendant la panne ET qu'une veille s'est fermee entre le debut de la panne et
  cette inscription, le rejeu l'ignore. Cas rare. La purge en tient deja compte (garde-fou de DEC-097). A trancher : abaisser la
  borne de lecture au debut des pannes qui recouvrent la fenetre.
- DEC-099 [P] Mise en page petit ecran (largeur <= 720 px ou hauteur <= 560 px) : les blocs d'interface passent dans un calque en
  grille (src/ui/layout.css) et ne peuvent plus se chevaucher ; telephone couche : panneau de station en colonne a gauche. Grand
  ecran : rien ne change. Cibles tactiles de 44 px sur ecran tactile (ce que DEC-092 annoncait sans l'avoir applique).
- DEC-094 [P] (etait [O]) Verification faite sur captures du vrai jeu (bureau et 650 x 390) : bureau correct, petit ecran avec
  chevauchements -> DEC-099. Les styles reels (index.css) n'avaient PAS les regles annoncees par DEC-092.
- DEC-095 [P] (etait [O]) Elements voisins du HUD verifies sur les captures et integres a la grille.
- DEC-077 [P] (etait [O]) Le front affiche batterie, panne, delestage et veille depuis la 0.1b-3/0.1b-4. Le champ extractor.paused
  est maintenant declare dans le type du client (optionnel).
