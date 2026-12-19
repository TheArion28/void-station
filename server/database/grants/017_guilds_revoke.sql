-- RETOUR ARRIERE des droits 017_guilds (a lancer AVANT le DOWN de la migration 017). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/017_guilds_revoke.sql
-- Retire exactement ce que 017_guilds.sql accorde, et rien d'autre.
REVOKE SELECT ON voidstation.game_tunables FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.game_tunables FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT, UPDATE (join_mode, status, name_key, dissolved_at) ON voidstation.guilds FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, UPDATE (join_mode, status, name_key, dissolved_at) ON voidstation.guilds FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT, UPDATE (role), DELETE ON voidstation.guild_members FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, UPDATE (role), DELETE ON voidstation.guild_members FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT, UPDATE (status, is_pending, decided_at, decided_by) ON voidstation.guild_requests FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, UPDATE (status, is_pending, decided_at, decided_by) ON voidstation.guild_requests FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT ON voidstation.guild_log FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT ON voidstation.guild_log FROM 'void_app'@'@WEB_VM2@';
