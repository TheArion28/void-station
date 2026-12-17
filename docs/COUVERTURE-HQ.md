# Couverture du Prompt Admin (module HQ) apres l'etape 10A

Legende : OK = fait et teste ; PARTIEL ; NON = a traiter. Aucun point omis n'est cache : tout ce qui est NON figure ici.

| Domaine | Fait (10A) | A traiter |
|---|---|---|
| B1 Cloisonnement | vhost, pool FPM et utilisateur dedies ; cookie __Host- ; sessions dans une table dediee ; CSP default-src 'none' ; noindex ; aucune ressource tierce ; compte BDD distinct, droits par table | allowlist IP/VPN (choix actuel : acces public) ; SRI sans objet (aucun JS) |
| B2 Cycle de vie | creation du fondateur par la console ; 2FA obligatoire avant tout acces | invitations (10B) ; changement de grade a double validation ; desactivation en un clic (aujourd'hui : SQL) ; revue trimestrielle ; comptes dormants |
| B3 Authentification forte | TOTP obligatoire, anti-rejeu atomique, secret chiffre, 10 codes de secours hachés a usage unique, mot de passe 16 caracteres minimum, plafonds par compte+IP et par compte, aucune indication de l'element en echec | WebAuthn (optionnel) ; verrouillage progressif ; alerte sur rafale ; recuperation du 2FA avec validation d'un autre admin (aujourd'hui : procedure SSH, docs/HQ-RECUPERATION.md) ; interdiction de reutiliser le mot de passe du jeu (DEC-048) |
| B4 Sessions | 15 min d'inactivite, 8 h maximum, liaison a l'appareil (reseau /24 ou /48 + navigateur), revocation immediate (desactivation, version de session), no-store | reaction graduee (alerte, step-up) ; liste et revocation des sessions ; une session par appareil ; verrouillage d'ecran et re-saisie du 2FA ; avertissement avant expiration |
| B5 RBAC | permissions atomiques, refus par defaut, controle a chaque requete, refus journalises, separation journal/administration | regles anti-escalade (aucune action de gestion n'existe encore) ; plafonds ; elevation temporaire |
| B6 Actions critiques | classes A-D definies dans hq_permissions | moteur d'approbation (quatre yeux), step-up, plafonds |
| B7 Fonctions critiques | aucune n'existe encore | console distante, live editor (a SUPPRIMER ou limiter aux textes non executables), configuration SMTP, impersonation, moderation, economie |
| B8 Interface | CSRF, limitation de debit, controle de permission, CSP sans inline, contenu hostile echappe, pagination bornee | filtres/recherche valides en liste blanche ; proxy d'apercu (sans objet : aucun apercu) |
| B9 Supervision | tableau de bord minimal (evenements de securite 24 h, comptes, metal, courriels) ; alertes du compte de secours (hq_alerts, e-mail par le cron du jeu, 0.1b-8A) | catalogue d'alertes et canaux (au-dela du compte de secours) ; detection de menace interne ; honeytokens ; controle d'integrite des fichiers |
| B10 Audit | journal chaine et signe, ajout seul, visionneuse paginee, verification d'integrite, consultation journalisee, identifiant de correlation X-Request-Id | copie periodique hors machine ; retention et pseudonymisation des IP (RGPD) ; correlation avec les journaux Apache ; recherche/filtres ; export trace |
| B11 Secrets | cles separees de la base ; rotation du chiffrement (HQ_ENC_KEY_OLD) | inventaire ; procedure de rotation de HQ_AUDIT_KEY (re-signature) ; sauvegarde des cles hors serveur |
| B12 Incident | - | bouton rouge (lockdown), runbooks, conservation des preuves |
| B13 Break-glass | compte de secours scelle (0.1b-8A, DEC-055) : commande SSH seulement, 5 a 120 min, fermeture automatique, scelle HMAC, alertes, rotation obligatoire (docs/COMPTE-DE-SECOURS.md) | procedure signee de recuperation du fondateur (docs/HQ-RECUPERATION.md reste provisoire) |
| B14 Resilience | - | sauvegardes chiffrees testees, copie hors site, RPO/RTO |

Hors module : le crédit de l'extracteur, l'autoban, le test de bascule OPNsense, TLS vers MariaDB (voir le reste a traiter general).
