# VOID STATION - Décisions de l'Alpha 0.1a (hors V1.5 gelée)

- DEC-017 [P] Backend : PHP maison (modèle du site Hytale) + base de sécurité du Prompt Admin. Laravel écarté.
- DEC-020 [P] Hébergement : web-vm-01 / web-vm-02 (actif/passif OPNsense, lsyncd), vhost, base MariaDB et utilisateur dédiés.
- DEC-021 [P] Isolement : pools PHP-FPM dédiés (vs-game, vs-hq), un .env par profil, droits par groupe `voidstation`.
- DEC-022 [P] Sessions en base, créées uniquement par les routes qui en ont besoin (aucune session anonyme gratuite).
- DEC-023 [P] Domaines : voidstation.shendow.fr (jeu) et hq-voidstation.shendow.fr (HQ).
- DEC-024 [P] Inscriptions fermées par défaut (REGISTRATION_OPEN). Ouverture après l'envoi des e-mails de vérification.
- DEC-019 [O] Écart de production assidu / occasionnel (plafond de stock) : toujours à arbitrer avant 0.1a.
