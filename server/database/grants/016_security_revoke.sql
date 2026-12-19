-- RETOUR ARRIERE des droits 016_security (a lancer AVANT le DOWN de la migration 016). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/016_security_revoke.sql
-- Retire exactement ce que 016_security.sql accorde, et rien d'autre. Les droits SELECT sur security_events retires ici sont
-- ceux de deux colonnes (ip, created_at) : si le HQ en avait deja un plus large avant ce lot (tableau de bord), le retour arriere
-- ne le restaure pas ; en cas de doute, comparer avec SHOW GRANTS avant.

REVOKE DELETE ON voidstation.users FROM 'void_app'@'@WEB_VM1@';
REVOKE DELETE ON voidstation.users FROM 'void_app'@'@WEB_VM2@';
DROP TRIGGER IF EXISTS voidstation.users_guard_delete;

REVOKE SELECT, INSERT ON voidstation.ip_bans FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT ON voidstation.ip_bans FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT (ip, created_at) ON voidstation.security_events FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT (ip, created_at) ON voidstation.security_events FROM 'void_app'@'@WEB_VM2@';

REVOKE SELECT, INSERT, UPDATE (lifted_at, lifted_by, lift_reason) ON voidstation.ip_bans FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT, INSERT, UPDATE (lifted_at, lifted_by, lift_reason) ON voidstation.ip_bans FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT (ip, created_at) ON voidstation.security_events FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT (ip, created_at) ON voidstation.security_events FROM 'void_hq'@'@WEB_VM2@';
