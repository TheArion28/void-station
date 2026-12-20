-- RETOUR ARRIERE des droits 020_hq_guilds (a lancer AVANT le DOWN de la migration 020). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/020_hq_guilds_revoke.sql
-- Retire exactement ce que 020_hq_guilds.sql accorde, et supprime le declencheur.

REVOKE SELECT ON voidstation.guilds FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.guilds FROM 'void_hq'@'@WEB_VM2@';
REVOKE UPDATE (name, name_key, status) ON voidstation.guilds FROM 'void_hq'@'@WEB_VM1@';
REVOKE UPDATE (name, name_key, status) ON voidstation.guilds FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT ON voidstation.guild_members FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.guild_members FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT ON voidstation.guild_log FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.guild_log FROM 'void_hq'@'@WEB_VM2@';
REVOKE INSERT (guild_id, action, detail) ON voidstation.guild_log FROM 'void_hq'@'@WEB_VM1@';
REVOKE INSERT (guild_id, action, detail) ON voidstation.guild_log FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT ON voidstation.guild_wallets FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.guild_wallets FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT ON voidstation.guild_events FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.guild_events FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT ON voidstation.guild_unlocks FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.guild_unlocks FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT ON voidstation.game_tunables FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.game_tunables FROM 'void_hq'@'@WEB_VM2@';
REVOKE UPDATE (int_value, updated_at, updated_by) ON voidstation.game_tunables FROM 'void_hq'@'@WEB_VM1@';
REVOKE UPDATE (int_value, updated_at, updated_by) ON voidstation.game_tunables FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT ON voidstation.hq_tunable_requests FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.hq_tunable_requests FROM 'void_hq'@'@WEB_VM2@';
REVOKE INSERT (name, old_value, new_value, reason, requested_by, expires_at) ON voidstation.hq_tunable_requests FROM 'void_hq'@'@WEB_VM1@';
REVOKE INSERT (name, old_value, new_value, reason, requested_by, expires_at) ON voidstation.hq_tunable_requests FROM 'void_hq'@'@WEB_VM2@';
REVOKE UPDATE (status, is_pending, decided_by, decided_at) ON voidstation.hq_tunable_requests FROM 'void_hq'@'@WEB_VM1@';
REVOKE UPDATE (status, is_pending, decided_by, decided_at) ON voidstation.hq_tunable_requests FROM 'void_hq'@'@WEB_VM2@';
DROP TRIGGER IF EXISTS voidstation.guilds_guard_update;
