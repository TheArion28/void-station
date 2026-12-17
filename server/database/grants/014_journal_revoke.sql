-- RETOUR ARRIERE des droits 014_journal (a lancer AVANT le DOWN de la migration 014). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/014_journal_revoke.sql
-- Retire exactement ce que 014_journal.sql accorde, et rien d'autre.

REVOKE SELECT, INSERT, DELETE ON voidstation.game_events FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, DELETE, UPDATE (read_at) ON voidstation.notifications FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, UPDATE (mute_info, report_ack_at) ON voidstation.notification_prefs FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT ON voidstation.game_settings FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, DELETE ON voidstation.game_events FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT, DELETE, UPDATE (read_at) ON voidstation.notifications FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT, UPDATE (mute_info, report_ack_at) ON voidstation.notification_prefs FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT, INSERT ON voidstation.game_settings FROM 'void_app'@'@WEB_VM2@';
