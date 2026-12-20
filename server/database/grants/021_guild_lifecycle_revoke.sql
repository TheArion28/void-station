-- RETOUR ARRIERE des droits 021_guild_lifecycle (a lancer AVANT le DOWN de la migration 021). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/021_guild_lifecycle_revoke.sql
-- Retire exactement ce que 021_guild_lifecycle.sql accorde et remet le declencheur de 020.

REVOKE UPDATE (emblem_symbol, emblem_color) ON voidstation.guilds FROM 'void_app'@'@WEB_VM1@';
REVOKE UPDATE (emblem_symbol, emblem_color) ON voidstation.guilds FROM 'void_app'@'@WEB_VM2@';
REVOKE SELECT (last_seen_at) ON voidstation.users FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT (last_seen_at) ON voidstation.users FROM 'void_hq'@'@WEB_VM2@';
REVOKE SELECT ON voidstation.hq_dissolve_requests FROM 'void_hq'@'@WEB_VM1@';
REVOKE SELECT ON voidstation.hq_dissolve_requests FROM 'void_hq'@'@WEB_VM2@';
REVOKE INSERT (guild_id, reason, requested_by, expires_at) ON voidstation.hq_dissolve_requests FROM 'void_hq'@'@WEB_VM1@';
REVOKE INSERT (guild_id, reason, requested_by, expires_at) ON voidstation.hq_dissolve_requests FROM 'void_hq'@'@WEB_VM2@';
REVOKE UPDATE (status, is_pending, decided_by, decided_at) ON voidstation.hq_dissolve_requests FROM 'void_hq'@'@WEB_VM1@';
REVOKE UPDATE (status, is_pending, decided_by, decided_at) ON voidstation.hq_dissolve_requests FROM 'void_hq'@'@WEB_VM2@';

DELIMITER //
CREATE OR REPLACE TRIGGER voidstation.guilds_guard_update BEFORE UPDATE ON voidstation.guilds FOR EACH ROW
BEGIN
  IF SUBSTRING_INDEX(USER(), '@', 1) = 'void_app' AND (OLD.status <=> 'frozen') <> (NEW.status <=> 'frozen')
     AND NOT (OLD.status = 'frozen' AND NEW.status = 'dissolved') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'void_app ne gele ni ne degele une guilde';
  END IF;
  IF SUBSTRING_INDEX(USER(), '@', 1) = 'void_hq' AND (OLD.status = 'dissolved' OR NEW.status = 'dissolved') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'void_hq ne dissout pas et ne modifie pas une guilde dissoute';
  END IF;
END//
DELIMITER ;
