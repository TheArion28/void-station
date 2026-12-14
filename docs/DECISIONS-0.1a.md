# VOID STATION - Décisions de l'Alpha 0.1a (hors V1.5 gelée)

- DEC-017 [P] Backend : PHP maison (modèle du site Hytale) + base de sécurité du Prompt Admin. Laravel écarté.
- DEC-020 [P] Hébergement : web-vm-01 / web-vm-02 (actif/passif OPNsense, lsyncd), vhost, base MariaDB et utilisateur dédiés.
- DEC-021 [P] Isolement : pools PHP-FPM dédiés (vs-game, vs-hq), un .env par profil, droits par groupe `voidstation`.
- DEC-022 [P] Sessions en base, créées uniquement par les routes qui en ont besoin (aucune session anonyme gratuite).
- DEC-023 [P] Domaines : voidstation.shendow.fr (jeu) et hq-voidstation.shendow.fr (HQ).
- DEC-024 [P] Inscriptions fermées par défaut (REGISTRATION_OPEN). Ouverture après validation de l'envoi des e-mails.
- DEC-019 [O] Écart de production assidu / occasionnel (plafond de stock) : toujours à arbitrer avant 0.1a.
- DEC-025 [P] Courriels : file `jobs` en base, envoyés par le cron (SMTP 465, certificat vérifié). Aucun envoi dans la requête web.
- DEC-026 [P] Cron : lancé chaque minute sur les DEUX VM sous `vs-game`, verrou MariaDB GET_LOCK('voidstation_cron') partagé (G4).
- DEC-027 [P] Un changement de mot de passe ferme toutes les sessions du compte (colonne pw_version).
- DEC-028 [P] Registre du métal : écritures en ajout seul, solde verrouillé (FOR UPDATE), clé d'idempotence par joueur, chaîne HMAC (clé LEDGER_KEY réservée au pool du jeu). Montants décidés par le serveur uniquement.
- DEC-029 [O] Ajustements du HQ (H5) : le HQ n'a pas LEDGER_KEY. À trancher à l'étape 11 : demandes d'ajustement validées puis appliquées par le côté jeu, ou clé HQ distincte.
- DEC-030 [P] Métal initial (40) crédité à la vérification de l'e-mail ; capacité 200 (valeurs de test de la feuille d'économie, modifiables par METAL_INITIAL et METAL_CAP).
- DEC-031 [P] Station : le temps vient de MariaDB (UNIX_TIMESTAMP), jamais du client ni de l'horloge des VM. Extraction créditée à la lecture suivante, par unités de 30 s, clé d'idempotence par fenêtre.
- DEC-032 [P] Verrouillage : station puis portefeuille, toujours dans cet ordre. Ledger::apply s'insère dans la transaction de l'appelant.
- DEC-033 [P] Énergie 0.1a : puissance constante (30 UP, demande 8 + 12 avec extracteur). Le scénario de panne et le délestage (0.1b) ne sont pas encore codés.
