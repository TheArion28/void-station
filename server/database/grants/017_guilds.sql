-- Droits des guildes (migration 017_guilds, lot 0.2-1). Depuis web-vm-01 (root), APRES la migration :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/017_guilds.sql
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git). Rejouable sans risque.
--
-- Tout est ecrit par le JEU. Le HQ n'a encore AUCUN droit ici (la moderation des guildes et la page des reglages viennent au lot 0.2-4).
-- game_tunables  : JEU lecture seule (les reglages ne changent que par le HQ, plus tard, avec audit).
-- guilds         : lecture, ajout ; modification du mode d'entree et de la dissolution seulement (status, name_key, dissolved_at).
--                  Jamais le nom, le createur ni la date de creation. Aucune suppression.
-- guild_members  : lecture, ajout, suppression (quitter, exclure) ; modification du role seulement.
-- guild_requests : lecture, ajout ; modification de la decision seulement (status, is_pending, decided_at, decided_by). Aucune suppression.
-- guild_log      : lecture et ajout seulement (historique).
-- Retour arriere (AVANT le DOWN de la migration) : grants/017_guilds_revoke.sql.

GRANT SELECT ON voidstation.game_tunables TO 'void_app'@'@WEB_VM1@';
GRANT SELECT ON voidstation.game_tunables TO 'void_app'@'@WEB_VM2@';

GRANT SELECT, INSERT, UPDATE (join_mode, status, name_key, dissolved_at) ON voidstation.guilds TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT, UPDATE (join_mode, status, name_key, dissolved_at) ON voidstation.guilds TO 'void_app'@'@WEB_VM2@';

GRANT SELECT, INSERT, UPDATE (role), DELETE ON voidstation.guild_members TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT, UPDATE (role), DELETE ON voidstation.guild_members TO 'void_app'@'@WEB_VM2@';

GRANT SELECT, INSERT, UPDATE (status, is_pending, decided_at, decided_by) ON voidstation.guild_requests TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT, UPDATE (status, is_pending, decided_at, decided_by) ON voidstation.guild_requests TO 'void_app'@'@WEB_VM2@';

GRANT SELECT, INSERT ON voidstation.guild_log TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT ON voidstation.guild_log TO 'void_app'@'@WEB_VM2@';
