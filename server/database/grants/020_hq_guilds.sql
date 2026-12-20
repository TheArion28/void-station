-- Droits du HQ des guildes (migration 020_hq_guilds, lot 0.2-4). Depuis web-vm-01 (root), APRES la migration :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/020_hq_guilds.sql
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git). Rejouable sans risque.
-- Ce fichier s'execute en root sur le serveur MariaDB (il cree un declencheur).
--
-- HQ (void_hq) :
--   lecture des guildes, de leurs membres, de leur historique, de leur stock et de leurs evenements, et des reglages ;
--   guilds : modification de name, name_key et status seulement (renommer, geler, degeler) ; jamais le createur, le cout, la date ;
--   guild_log : ajout seulement, et seulement guild_id, action, detail (l'acteur reste NULL : « la moderation ») ;
--   game_tunables : modification de la valeur, de sa date et de son auteur seulement (bornes : contrainte CHECK en base) ;
--   hq_tunable_requests : lecture, ajout, modification de la decision seulement.
-- JEU (void_app) : rien de nouveau. Le declencheur guilds_guard_update l'empeche de geler ou de degeler une guilde (seul le HQ
--   le fait), et empeche le HQ de dissoudre une guilde ou de toucher a une guilde dissoute.
-- Retour arriere (AVANT le DOWN de la migration) : grants/020_hq_guilds_revoke.sql.

GRANT SELECT ON voidstation.guilds TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.guilds TO 'void_hq'@'@WEB_VM2@';
GRANT UPDATE (name, name_key, status) ON voidstation.guilds TO 'void_hq'@'@WEB_VM1@';
GRANT UPDATE (name, name_key, status) ON voidstation.guilds TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT ON voidstation.guild_members TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.guild_members TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT ON voidstation.guild_log TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.guild_log TO 'void_hq'@'@WEB_VM2@';
GRANT INSERT (guild_id, action, detail) ON voidstation.guild_log TO 'void_hq'@'@WEB_VM1@';
GRANT INSERT (guild_id, action, detail) ON voidstation.guild_log TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT ON voidstation.guild_wallets TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.guild_wallets TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT ON voidstation.guild_events TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.guild_events TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT ON voidstation.guild_unlocks TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.guild_unlocks TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT ON voidstation.game_tunables TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.game_tunables TO 'void_hq'@'@WEB_VM2@';
GRANT UPDATE (int_value, updated_at, updated_by) ON voidstation.game_tunables TO 'void_hq'@'@WEB_VM1@';
GRANT UPDATE (int_value, updated_at, updated_by) ON voidstation.game_tunables TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT ON voidstation.hq_tunable_requests TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.hq_tunable_requests TO 'void_hq'@'@WEB_VM2@';
GRANT INSERT (name, old_value, new_value, reason, requested_by, expires_at) ON voidstation.hq_tunable_requests TO 'void_hq'@'@WEB_VM1@';
GRANT INSERT (name, old_value, new_value, reason, requested_by, expires_at) ON voidstation.hq_tunable_requests TO 'void_hq'@'@WEB_VM2@';
GRANT UPDATE (status, is_pending, decided_by, decided_at) ON voidstation.hq_tunable_requests TO 'void_hq'@'@WEB_VM1@';
GRANT UPDATE (status, is_pending, decided_by, decided_at) ON voidstation.hq_tunable_requests TO 'void_hq'@'@WEB_VM2@';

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
