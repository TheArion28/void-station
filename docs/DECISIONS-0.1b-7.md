# Décisions 0.1b-7

## DEC-085 : signal de panne (front uniquement)

- **N.O.V.A.** : bandeau orange « Alerte : panne de réacteur » en tête du bloc, et bordure orange, tant que la panne dure. Le message de panne existant est conservé.
- **HUD** : l'indicateur « Panne » pulse 3 fois à son apparition, puis reste orange. Aucune animation si le système demande de réduire les animations.
- **Son** : deux notes courtes au début de la panne, et deux notes plus graves au début du délestage de l'extracteur. Uniquement si le joueur a activé le son. Aucune note au chargement de la page : seul un changement observé pendant la partie déclenche le son.
- **Onglet** : le titre devient « ⚠ Panne – VOID STATION » pendant la panne, y compris pendant l'aperçu de la station de guilde.
- **Pas de notification du navigateur.**
- Test : `test/fault-signal.test.tsx` (4 cas).

## DEC-056 : réinitialiser un membre du HQ (classe C)

1. Un membre ayant `hq.staff.reset.request` demande la réinitialisation d'un compte de **grade strictement inférieur**, avec un motif, après ressaisie du mot de passe et du code. Jamais sur soi-même ; le **fondateur n'est jamais réinitialisable** ici (personne ne le surclasse).
2. Un **autre compte** (ni le demandeur, ni la cible), ayant `hq.staff.reset.approve` et surclassant la cible, approuve sous 24 h, après ressaisie.
3. À l'approbation, tout est revérifié (demande valable, demandeur actif et toujours supérieur, cible non désactivée et dans le même grade), puis dans une seule transaction :
   - mot de passe effacé, compte repassé « en attente du second facteur » ;
   - ancien 2FA **invalidé** (`confirmed_at = NULL`, secret remplacé par `revoked`), codes de secours restants marqués utilisés ;
   - sessions fermées (`sess_version + 1`) ;
   - code à usage unique (160 bits), valable 24 h, **affiché une seule fois** à l'approbateur. En base : empreinte SHA-256 seulement ; jamais dans le journal.
4. La personne saisit le code sur `/reinitialisation` (jamais dans une adresse), choisit un nouveau mot de passe, puis réenregistre son 2FA.
5. Chaque étape est journalisée : `staff.reset.request / approve / reject / cancel / code / complete`.

**Choix technique :** aucun nouveau droit `DELETE`. L'enrôlement du 2FA remplace désormais la ligne invalidée sur place (`INSERT … ON DUPLICATE KEY UPDATE`) ; pour un nouveau compte, rien ne change.

Fichiers : migration `012_hq_resets.sql`, droits `grants/012_hq_resets.sql`, `Hq\Security\Resets`, `Hq\Controllers\ResetController`, 5 vues, `test-13.sh`, `test-grants-012h.php`.

## Reporté en 0.1b-8

- DEC-055 : compte de secours (break-glass), commande SSH, scellé et alerte.
