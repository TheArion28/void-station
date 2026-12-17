-- RETOUR ARRIERE des droits 015_instability (a lancer AVANT le DOWN de la migration 015). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/015_instability_revoke.sql
-- Retire exactement ce que 015_instability.sql accorde, et rien d'autre.

REVOKE SELECT, INSERT, UPDATE (status, is_open, closed_at, outcome, attempts, try1, try2, try3, effect, effect_applied_at)
  ON voidstation.station_events FROM 'void_app'@'@WEB_VM1@';
REVOKE SELECT, INSERT, UPDATE (status, is_open, closed_at, outcome, attempts, try1, try2, try3, effect, effect_applied_at)
  ON voidstation.station_events FROM 'void_app'@'@WEB_VM2@';
