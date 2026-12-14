# VOID STATION - Decisions de l'etape 10 (hors V1.5 gelee)

- DEC-037 [P] Renvoi du lien d'activation : POST /api/resend-verification, reponse neutre, 3 envois par adresse et par heure, l'ancien lien est invalide. (Traite ; l'etat etait [O].)
- DEC-039 [P] Les comptes joueurs en attente depuis plus de 7 jours ne sont pas encore purges (a traiter avec le cron, avant l'ouverture des inscriptions).
- DEC-040 [P] HQ : sessions dans une table DEDIEE (hq_sessions). Le compte MariaDB du jeu n'y a aucun droit : un acces SQL au jeu ne permet pas de voler une session du HQ.
- DEC-041 [P] HQ : connexion en UN formulaire (identifiant + mot de passe + code), reponse identique quel que soit l'echec. Enrolement du TOTP obligatoire avant tout acces. Pages rendues par PHP, sans JavaScript ni style en ligne.
- DEC-042 [P] Secrets du HQ dans config/hq/.env : HQ_ENC_KEY (chiffrement du secret TOTP, libsodium) et HQ_AUDIT_KEY (signature du journal). Jamais en base. Rotation du chiffrement : HQ_ENC_KEY_OLD en lecture.
- DEC-043 [P] Journal d'audit du HQ : ajout seul (aucun UPDATE/DELETE pour les comptes applicatifs), chaine d'empreintes + HMAC, en-tete verrouille a chaque ajout. Les actions reussies sont journalisees de facon stricte (si l'audit echoue, l'action echoue).
- DEC-044 [P] Grades : founder, admin, auditor, moderator. Separation des taches : seuls le fondateur et l'auditeur voient le journal.
- DEC-045 [P] Premier compte : par la console (SSH) uniquement. Un seul fondateur peut etre cree ainsi ; les autres comptes seront crees par invitation (etape 10B).
- DEC-046 [P] Codes de secours : 10 codes de 80 bits, hachés SHA-256 sales par compte, independants des cles (une rotation de HQ_ENC_KEY ne les invalide pas).
- DEC-047 [O] Credit de l'extracteur par blocs : mesure a +1 ecriture toutes les 30 s par onglet ouvert (environ 2 900 par jour). A traiter a l'etape 11 (credit en attente, ecriture au depart/depense/stock plein).
- DEC-048 [O] Interdiction de reutiliser le mot de passe du jeu dans le HQ : impossible cote HQ (le HQ ne lit pas les hashs du jeu). A traiter cote jeu ou par verification a l'invitation.
