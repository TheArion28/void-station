-- RETOUR ARRIERE des droits 019_guild_events (a lancer AVANT le DOWN de la migration 019). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/019_guild_events_revoke.sql
-- Retire exactement ce que 019_guild_events.sql accorde, et rien d'autre.
REVOKE SELECT, INSERT, UPDATE (status, is_open, closed_at, installed_by) ON voidstation.guild_events FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, UPDATE (status, is_open, closed_at, installed_by) ON voidstation.guild_events FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT ON voidstation.guild_event_analyses FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT ON voidstation.guild_event_analyses FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT ON voidstation.guild_unlocks FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT ON voidstation.guild_unlocks FROM 'void_app'@'@WEB_VM2@';
