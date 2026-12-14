# Couverture du Prompt Admin (module HQ) : delta apres l'etape 10B

| Domaine | Ajoute par 10B | Reste |
|---|---|---|
| B2 Cycle de vie | invitations (24 h, usage unique, haché), liste du personnel, desactivation immediate avec fermeture des sessions, anti-escalade sur invitation | revue trimestrielle des acces ; comptes dormants ; reinitialisation du mot de passe d'un membre (DEC-056) ; reactivation d'un compte desactive |
| B5 RBAC | anti-escalade « strictement inferieur », jamais sur soi-meme, poids relu a chaque action | plafonds ; elevation temporaire ; interface de gestion des permissions d'un grade |
| B6 Actions critiques | classes B (ressaisie mot de passe + code) et C (+ approbation par un autre compte, 24 h, revalidation complete) en fonctionnement, sur la gestion du personnel | classe D (cérémonie) ; plafonds de montant ; la mécanique est prete pour les futures actions economiques (étape 11) |
| B10 Audit | 10 nouvelles actions journalisées (invitation, acceptation, révocation, désactivation, demande/approbation/refus/retrait, ressaisie, refus de règle) | copie hors machine ; retention |

Reste inchange : B7 (fonctions critiques : console, live editor, SMTP, impersonation), B9 (alertes), B12 (bouton rouge), B13 (break-glass), B14 (sauvegardes).
