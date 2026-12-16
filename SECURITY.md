# Politique de sécurité de VOID STATION

## Versions prises en charge

VOID STATION est actuellement en phase Alpha 0.1b.

Les correctifs de sécurité sont principalement appliqués à la dernière version de développement.

Les anciennes versions et les tags historiques ne bénéficient pas nécessairement de mises à jour de sécurité.

## Signaler une vulnérabilité

La sécurité de VOID STATION est importante.

Si vous découvrez une vulnérabilité, merci de ne pas la divulguer publiquement avant son examen.

Utilisez de préférence le système de signalement privé des vulnérabilités de GitHub, lorsqu'il est disponible.

Dépôt GitHub :

https://github.com/TheArion28/void-station

Votre signalement devrait contenir :

- Une description du problème
- Le composant concerné
- Les étapes permettant de reproduire le problème
- Les conséquences potentielles
- Une proposition de correction, si possible

Ne transmettez jamais de véritables identifiants, mots de passe ou données personnelles.

## Principes de sécurité

VOID STATION suit une démarche de développement orientée vers la sécurité.

Les principes comprennent notamment :

- Aucun secret de production dans Git
- Configuration spécifique à chaque environnement
- Permissions MariaDB limitées
- Authentification et autorisation
- Authentification à deux facteurs
- Journalisation des opérations administratives
- Tests de sécurité progressifs
- Modifications contrôlées en production

## Avertissement

VOID STATION est un projet en développement.

Les fonctionnalités de sécurité continuent d'évoluer.

Le code ne doit pas être déployé en production sans vérification préalable de sa configuration, de ses dépendances et de ses permissions.

Les configurations d'exemple ne doivent pas être utilisées directement en production.

## Divulgation responsable

Merci de laisser un délai raisonnable pour examiner et corriger une vulnérabilité avant toute publication de ses détails.