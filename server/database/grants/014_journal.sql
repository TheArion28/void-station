-- Droits du journal du joueur, des notifications et du rapport de retour (migration 014_journal). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/014_journal.sql
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git).
--
-- Tout est ecrit par le JEU. Le HQ n'a AUCUN droit sur ces quatre tables.
-- game_events        : lecture, ajout, suppression (purge a 90 jours). Jamais de mise a jour : un fait ne change pas.
-- notifications      : lecture, ajout, suppression (purge a 60 jours) ; seule la date de lecture est modifiable.
-- notification_prefs : lecture, creation ; seules les colonnes mute_info et report_ack_at sont modifiables.
-- game_settings      : lecture et ajout seulement (une valeur posee ne change plus).
-- Retour arriere (AVANT le DOWN de la migration) : grants/014_journal_revoke.sql, par apply-grants.sh.

GRANT SELECT, INSERT, DELETE ON voidstation.game_events TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT, DELETE, UPDATE (read_at) ON voidstation.notifications TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT, UPDATE (mute_info, report_ack_at) ON voidstation.notification_prefs TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT ON voidstation.game_settings TO 'void_app'@'@WEB_VM1@';

GRANT SELECT, INSERT, DELETE ON voidstation.game_events TO 'void_app'@'@WEB_VM2@';
GRANT SELECT, INSERT, DELETE, UPDATE (read_at) ON voidstation.notifications TO 'void_app'@'@WEB_VM2@';
GRANT SELECT, INSERT, UPDATE (mute_info, report_ack_at) ON voidstation.notification_prefs TO 'void_app'@'@WEB_VM2@';
GRANT SELECT, INSERT ON voidstation.game_settings TO 'void_app'@'@WEB_VM2@';
