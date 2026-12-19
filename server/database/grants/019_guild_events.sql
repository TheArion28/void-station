-- Droits de l'evenement de guilde (migration 019_guild_events, lot 0.2-3). Depuis web-vm-01 (root), APRES la migration :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/019_guild_events.sql
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git). Rejouable sans risque.
--
-- guild_events         : JEU lecture, ajout ; modification de la cloture seulement (status, is_open, closed_at, installed_by).
--                        L'objectif fige (actifs, membres retenus, metal, analyses, formule, echeance) n'est jamais modifiable.
-- guild_event_analyses : JEU lecture et ajout seulement.
-- guild_unlocks        : JEU lecture et ajout seulement (un deblocage ne se retire pas).
-- Aucune suppression. HQ : aucun droit (lot 0.2-4).
-- Retour arriere (AVANT le DOWN de la migration) : grants/019_guild_events_revoke.sql.

GRANT SELECT, INSERT, UPDATE (status, is_open, closed_at, installed_by) ON voidstation.guild_events TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT, UPDATE (status, is_open, closed_at, installed_by) ON voidstation.guild_events TO 'void_app'@'@WEB_VM2@';

GRANT SELECT, INSERT ON voidstation.guild_event_analyses TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT ON voidstation.guild_event_analyses TO 'void_app'@'@WEB_VM2@';

GRANT SELECT, INSERT ON voidstation.guild_unlocks TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT ON voidstation.guild_unlocks TO 'void_app'@'@WEB_VM2@';
