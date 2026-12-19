-- RETOUR ARRIERE des droits 018_citadel (a lancer AVANT le DOWN de la migration 018). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/018_citadel_revoke.sql
-- Retire exactement ce que 018_citadel.sql accorde, et rien d'autre.
REVOKE SELECT, INSERT, UPDATE (metal, seq, last_hash, updated_at) ON voidstation.guild_wallets FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, UPDATE (metal, seq, last_hash, updated_at) ON voidstation.guild_wallets FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT ON voidstation.guild_ledger_entries FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT ON voidstation.guild_ledger_entries FROM 'void_app'@'@WEB_VM2@';
