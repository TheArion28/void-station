# VOID STATION - Decisions de l'etape 11A (hors V1.5 gelee)

- DEC-029 [P] (tranchee, option A) Ajustements de metal : le HQ ne touche JAMAIS au registre (il n'a pas LEDGER_KEY). Il cree une demande en classe C (ressaisie du mot de passe et du code, motif obligatoire), un AUTRE compte l'approuve, et le JEU l'applique via son cron (acteur « staff », cle d'idempotence « adj:req:<id> »).
- DEC-057 [P] Limites des ajustements (valeurs de depart, modifiables dans App\Game\AdjustmentRules) : 100 metal au maximum par ajustement ; 500 au total par 24 h glissantes, tous joueurs confondus ; une seule demande ouverte par joueur ; demande valable 24 h ; une approbation non appliquee dans les 24 h est perimee.
- DEC-058 [P] Le JEU revérifie tout ce que le HQ lui transmet : demandeur different de l'approbateur, montant, plafond quotidien, fraicheur de l'approbation, joueur actif. Un HQ compromis ne peut donc ni forger une demande hors limites, ni se faire approuver par lui-meme.
- DEC-059 [P] Droits MariaDB : le jeu lit hq_adjustments et ne peut modifier QUE les colonnes de son resultat (statut, date et numero d'ecriture d'application, code de resultat) ; il ne peut changer ni le montant, ni le joueur, ni le demandeur, ni l'approbateur. Personne ne peut supprimer une demande.
- DEC-060 [P] Rapprochement quotidien du registre (cote jeu, apres 03:00 UTC, ou a la demande) : revérifie toutes les chaines (signatures, soldes, continuite), le total des soldes contre la somme des ecritures, et recoupe chaque ecriture « adjustment » avec une demande appliquee (et inversement). Le resultat est lu par le HQ.
- DEC-061 [P] Recoupement cote HQ : toute demande « appliquee » doit avoir une approbation dans la chaine signee du journal d'audit du HQ. Un ecart signale une ligne ecrite en base sans passer par le HQ.
- DEC-062 [P] Le HQ n'affiche ni l'adresse e-mail ni le mot de passe d'un joueur. Consulter la fiche d'un joueur est journalise.
- DEC-063 [O] Credit de l'extracteur par blocs (DEC-047) : reporte en 11B (il modifie Station.php, fichier central valide).
- DEC-064 [O] Plafonds et delais des ajustements : a regler apres usage reel.
