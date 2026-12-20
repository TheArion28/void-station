# Recette navigateur de l'Alpha 0.2 (lot 0.2-6)

**But.** Voir en vrai, sur la production, les écrans de guilde et du HQ que seuls les tests automatiques avaient vus : un don, la station de guilde, l'événement du réacteur, l'emblème, les pages Guildes, Réglages et Dissolution du HQ, une approbation par un second compte.

**Durée :** 45 minutes environ. **Pendant la recette, ne lancez ni `run-all.sh` ni aucun test** : ils suppriment les comptes `zz_test_*`.

## Préparer (web-vm-01, root, `su -`)

```
bash /var/www/voidstation.shendow.fr/database/tests/recette-0.2.sh preparer --hq
```

`--hq` crée un second compte du HQ, `zz_test_rhq` (grade administrateur), pour les approbations en double validation. Sans `--hq`, utilisez votre propre second compte si vous en avez un.

- **Attendu :** `=== RECETTE PRETE`, le mot de passe commun des comptes du jeu et celui de `zz_test_rhq`.
- **Arrêt :** une ligne `ARRET`.
- Notez les mots de passe le temps de la recette seulement, jamais dans un fichier du dépôt.

Ce que le script met en place :

| Compte du jeu | Rôle |
|---|---|
| `zz_test_rf` | fondateur de « Zz Recette » |
| `zz_test_ro` | officier de « Zz Recette » |
| `zz_test_rm` | membre de « Zz Recette » |
| `zz_test_rs` | seul membre de « Zz Recette Solo » |

- Chacun a un stock rempli par l'extraction : aucun ajustement, donc rien ne ressort au rapprochement de 03:00.
- « Zz Recette » a 150 métal et un événement du réacteur ouvert. L'officier et le membre ont fait leur analyse.
- L'objectif de l'événement est ramené à 160 métal, pour cette guilde de test seulement : il manque l'analyse du fondateur et un don de 10.

Pendant la recette :
- `recette-0.2.sh etat` montre où en sont les comptes, les guildes, les notifications et les demandes du HQ ;
- `recette-0.2.sh code` donne le code 2FA du moment de `zz_test_rhq`.

## Parcours

Pour chaque ligne, notez OK ou KO. Pour un KO, faites une capture et notez ce que vous voyez. Les parcours « téléphone » se font avec la vue mobile du navigateur (F12, 390 × 844).

Je peux aussi piloter le navigateur intégré pour les parcours du jeu : connectez-vous, puis dites-le moi. Je ne tape jamais de mot de passe. Les parcours du HQ (mot de passe et code 2FA à chaque action sensible) restent entre vos mains.

### Jeu : https://voidstation.shendow.fr

| N° | Compte, écran | Action | Attendu | OK/KO |
|---|---|---|---|---|
| J1 | `zz_test_rf`, bureau | Se connecter | Station visible ; bloc « Guilde : Zz Recette » avec 3 membres et les boutons de gestion (rétrograder, exclure, mode d'entrée, inviter) | |
| J2 | `zz_test_rf` | Bouton « Station de guilde » | HUD « VOID CITADEL · Zz Recette » ; stock 150 / 5000 ; « Votre station : N métal (stock séparé, jamais mélangé) » ; « Vous pouvez encore donner 50 métal aujourd'hui » ; événement 150 / 160, analyses 2 / 3 | |
| J3 | `zz_test_rf` | Quantité 10, « Donner 10 métal » | Le bouton devient « Confirmer : 10 métal de votre station vont à la guilde » ; rien n'est encore donné | |
| J4 | `zz_test_rf` | « Confirmer… » | Message **« Don enregistré : 10 métal. »** ; stock 160 ; votre station −10 ; « encore 40 » ; vous dans les contributions avec 60 | |
| J5 | `zz_test_rf` | Taper 50 dans Quantité | Le bouton « Donner » reste inactif (plafond : 40 restants) | |
| J6 | `zz_test_rf` | « Faire mon analyse » | « Votre analyse est faite. » ; analyses 3 / 3 ; l'installation devient possible | |
| J7 | `zz_test_rf` | « Lancer l'installation (160 métal de la guilde) », puis « Confirmer… » | « Réacteur restauré. Bravo à la guilde. » ; débloqués : emblème « Cœur rallumé » et stock agrandi ; stock 0 / 7500 | |
| J8 | `zz_test_rf` | « Ma station », bloc Guilde, « Choisir l'emblème de la guilde » : Comète, émeraude, « Enregistrer l'emblème » | L'emblème apparaît dans le bloc Guilde et dans le titre de la station de guilde | |
| J9 | `zz_test_rf` | Journal de bord | Notifications de l'événement (ouvert, réussi) | |
| J10 | `zz_test_rm`, téléphone | Se connecter, « Station de guilde » | Pas de bouton d'installation ni de gestion ; « Réacteur restauré » ; rien ne déborde de l'écran | |
| J11 | `zz_test_rs`, téléphone | Bloc Guilde : « Quitter et dissoudre la guilde », puis « Confirmer » | « Guilde dissoute : N métal versé » (et « M métal perdu faute de place » si son stock était presque plein) ; **le métal de la station change tout de suite** (correctif 0.2-6, voir DEC-178) | |
| J12 | succession | Déconnectez `zz_test_rf` du navigateur, puis sur web-vm-01 : `recette-0.2.sh succession` | La sortie montre `zz_test_ro` fondateur, `zz_test_rf` officier | |
| J13 | `zz_test_ro`, bureau | Se connecter | Il est fondateur (boutons de fondateur) ; notification de succession dans le journal | |

### HQ : https://hq-voidstation.shendow.fr

Les demandes se font avec **votre** compte ; les approbations avec `zz_test_rhq`, dans une autre fenêtre de navigation privée.

| N° | Compte | Action | Attendu | OK/KO |
|---|---|---|---|---|
| H1 | vous | Guildes, puis « Zz Recette » | Fiche : état, fondateur, stock, emblème, « Fondateur vu », débloqués ; membres ; événements (objectif figé) ; historique | |
| H2 | vous | « Renommer » : « Zz Recette Bis », motif, ressaisie du mot de passe et du code | « Guilde renommée. » Dans le jeu (`zz_test_ro`), historique « Renommée par la modération », sans votre nom | |
| H3 | vous | « Geler », motif, ressaisie | « Guilde gelée » ; dans le jeu : bandeau de gel, le don est refusé ; « Quitter » reste possible | |
| H4 | vous | « Dégeler », motif, ressaisie | « Guilde dégelée. » ; le don redevient possible | |
| H5 | vous | Réglages, « Demander un changement » sur le plafond de dons : 120, motif, ressaisie | « Demande déposée. » La demande est en attente ; vous ne pouvez pas l'approuver vous-même | |
| H6 | `zz_test_rhq` | Se connecter (code : `recette-0.2.sh code`), Réglages, « Examiner », Approuver, ressaisie, « Valider ma décision » | « Réglage changé. » ; dans le jeu, la station de guilde dit « Jusqu'à 120 métal par 24 heures » | |
| H7 | vous, puis `zz_test_rhq` | Remettre le plafond à 100 (demande, puis approbation) | Valeur 100 ; `recette-0.2.sh etat` : « 100 -> 100 » | |
| H8 | vous | Fiche « Zz Recette Bis », « Demander la dissolution », motif, ressaisie | « Dissolution demandée. » ; la fiche montre la demande et « Retirer ma demande » | |
| H9 | `zz_test_rhq` | « Examiner la demande », Approuver, ressaisie, « Valider ma décision » | « Votre approbation est enregistrée. » et le bandeau « Dissolution approuvée… », **affiché une seule fois** (correctif 0.2-6) | |
| H10 | vous | Attendre une minute, recharger la fiche | État « Dissoute », aucun membre ; dans le jeu, les membres ont la notification et leur part | |
| H11 | vous | Journal, puis Intégrité | Entrées `guild.rename`, `guild.freeze`, `guild.unfreeze`, `settings.*`, `guild.dissolve.*` ; « Journal intègre » | |

## Finir (web-vm-01, root)

```
bash /var/www/voidstation.shendow.fr/database/tests/recette-0.2.sh etat
bash /var/www/voidstation.shendow.fr/database/tests/recette-0.2.sh nettoyer
```

- **Attendu :** `etat` ne montre aucune ligne « CHANGE » dans les réglages (sinon, remettez la valeur par le HQ). Puis `=== RECETTE NETTOYEE : comptes zz_test_r* 0, compte HQ zz_test_rhq 0`.
- Les entrées du journal d'audit restent : c'est voulu (ajout seul).

Envoyez-moi :
- le tableau rempli (OK ou KO), avec les captures des KO ;
- la sortie de `etat` avant `nettoyer`.

Les défauts trouvés deviendront les correctifs du lot (deuxième livraison).

## Déjà vu au banc de Claude (navigateur sans tête, pas la production)

Le banc reproduit l'installation : Apache, PHP-FPM, deux profils, MariaDB 10.11 au lieu de 11.8 en production.

**Joués au banc :**
- J1 à J8, J11, J12 et J13 ;
- J10 avec `zz_test_ro` au lieu de `zz_test_rm` ;
- J9 en partie : le journal de `zz_test_ro`, avec les notifications de succession et d'événement ;
- H1 à H11, côté HQ.

**Non regardé dans le navigateur au banc :** les effets côté jeu de H2, H3, H6 et H10. Ils sont couverts côté serveur par test-21 et test-22.

Quatre défauts y ont été trouvés et corrigés dans ce lot (DEC-178), dont un interblocage qui pouvait répondre 500 à un don. Le banc n'est pas une preuve en production : c'est l'objet de cette recette.
