-- RETOUR ARRIERE des droits 013_hq_breakglass (a lancer AVANT le DOWN de la migration 013). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/013_hq_breakglass_revoke.sql
-- Retire exactement ce que 013_hq_breakglass.sql accorde, et rien d'autre.

REVOKE SELECT, INSERT ON voidstation.hq_breakglass FROM 'void_hq'@'@WEB_VM1@';
REVOKE UPDATE (state, generation, sealed_at, opened_at, expires_at, closed_at, open_reason, close_cause, seal_mac) ON voidstation.hq_breakglass FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT, INSERT (level, kind, message, staff_id) ON voidstation.hq_alerts FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT (id, level, kind, message, created_at, mail_state, mailed_at), UPDATE (mail_state, mailed_at) ON voidstation.hq_alerts FROM 'void_app'@'@WEB_VM1@';

REVOKE SELECT, INSERT ON voidstation.hq_breakglass FROM 'void_hq'@'@WEB_VM2@';
REVOKE UPDATE (state, generation, sealed_at, opened_at, expires_at, closed_at, open_reason, close_cause, seal_mac) ON voidstation.hq_breakglass FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT, INSERT (level, kind, message, staff_id) ON voidstation.hq_alerts FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT (id, level, kind, message, created_at, mail_state, mailed_at), UPDATE (mail_state, mailed_at) ON voidstation.hq_alerts FROM 'void_app'@'@WEB_VM2@';
