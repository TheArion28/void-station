# VOID STATION - Decisions de l'etape 10B (hors V1.5 gelee)

- DEC-049 [P] Invitations du personnel : code de 160 bits, empreinte SHA-256 en base, valable 24 h, usage unique atomique. Il se SAISIT sur /invitation (jamais dans une adresse : aucun journal d'acces, historique ou Referer ne le voit). Reponse identique pour un code inconnu, expire, utilise ou revoque. L'invitant doit etre actif ET surclasser toujours le grade invite au moment de l'acceptation.
- DEC-050 [P] Le code d'invitation est transmis par l'invitant lui-meme (le HQ n'a pas acces au SMTP du jeu : isolement voulu). Il n'est affiche qu'une fois.
- DEC-051 [P] Anti-escalade : on n'agit que sur un grade STRICTEMENT inferieur au sien, jamais sur soi-meme. Le poids du grade est relu en base a chaque action.
- DEC-052 [P] Classe B (inviter, desactiver) : ressaisie du mot de passe ET du code TOTP (StepUp), plafonne a 5 echecs par 15 min et par compte. Classe C (changement de grade) : ressaisie + approbation par un AUTRE compte avec la permission, demande valable 24 h, revalidation complete a l'approbation (demandeur actif, compte vise actif et toujours dans son grade d'origine).
- DEC-053 [P] Une desactivation ou un changement de grade ferme immediatement toutes les sessions du compte (sess_version).
- DEC-054 [P] Separation des taches : l'administrateur gere le personnel mais ne voit pas le journal d'audit.
- DEC-055 [O] Deux comptes sont indispensables pour la classe C : le fondateur ne peut pas approuver ses propres demandes. Tant qu'il est seul, aucun changement de grade n'est possible (volontaire). A trancher : un second compte "break-glass" hors ligne (B13).
- DEC-056 [O] Reinitialisation du mot de passe d'un membre du personnel : absente (a traiter avec la recuperation du 2FA, B3).
