-- Droits du cycle de vie des guildes (migration 021_guild_lifecycle, lot 0.2-5). Depuis web-vm-01 (root), APRES la migration :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/021_guild_lifecycle.sql
-- Ce fichier s'execute en root sur le serveur MariaDB (il remplace le declencheur guilds_guard_update de 020).
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git). Rejouable sans risque.
--
-- JEU (void_app) : modification de l'embleme seulement (emblem_symbol, emblem_color) en plus de ce qu'il avait.
--   users.last_seen_at : deja couvert par le droit UPDATE de 003 sur la table users (aucun droit nouveau).
--   La dissolution et le partage utilisent les droits existants (registre du joueur, registre et stock de la guilde, membres).
-- HQ (void_hq) : lecture de users.last_seen_at (fiche de guilde : absence du fondateur) ; hq_dissolve_requests : lecture, ajout,
--   modification de la decision seulement. Le HQ met une guilde en « dissolving » avec son droit UPDATE (status) de 020 ; il ne
--   touche ni aux membres, ni au stock, ni aux registres : le partage est fait par le cron du jeu.
-- Declencheur : le jeu ne met jamais une guilde en « dissolving » et n'en sort que vers « dissolved » ; le HQ ne modifie plus une
--   guilde en « dissolving ».
-- Retour arriere (AVANT le DOWN de la migration) : grants/021_guild_lifecycle_revoke.sql.

GRANT UPDATE (emblem_symbol, emblem_color) ON voidstation.guilds TO 'void_app'@'@WEB_VM1@';
GRANT UPDATE (emblem_symbol, emblem_color) ON voidstation.guilds TO 'void_app'@'@WEB_VM2@';
GRANT SELECT (last_seen_at) ON voidstation.users TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT (last_seen_at) ON voidstation.users TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT ON voidstation.hq_dissolve_requests TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT ON voidstation.hq_dissolve_requests TO 'void_hq'@'@WEB_VM2@';
GRANT INSERT (guild_id, reason, requested_by, expires_at) ON voidstation.hq_dissolve_requests TO 'void_hq'@'@WEB_VM1@';
GRANT INSERT (guild_id, reason, requested_by, expires_at) ON voidstation.hq_dissolve_requests TO 'void_hq'@'@WEB_VM2@';
GRANT UPDATE (status, is_pending, decided_by, decided_at) ON voidstation.hq_dissolve_requests TO 'void_hq'@'@WEB_VM1@';
GRANT UPDATE (status, is_pending, decided_by, decided_at) ON voidstation.hq_dissolve_requests TO 'void_hq'@'@WEB_VM2@';

DELIMITER //
CREATE OR REPLACE TRIGGER voidstation.guilds_guard_update BEFORE UPDATE ON voidstation.guilds FOR EACH ROW
BEGIN
  -- 020 : le jeu ne gele ni ne degele (sauf dissolution d'une guilde gelee par son dernier membre)
  IF SUBSTRING_INDEX(USER(), '@', 1) = 'void_app' AND (OLD.status <=> 'frozen') <> (NEW.status <=> 'frozen')
     AND NOT (OLD.status = 'frozen' AND NEW.status = 'dissolved') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'void_app ne gele ni ne degele une guilde';
  END IF;
  -- 021 : le jeu ne met jamais une guilde en dissolution ; une guilde en dissolution ne peut que finir dissoute
  IF SUBSTRING_INDEX(USER(), '@', 1) = 'void_app' AND (
       (NEW.status = 'dissolving' AND NOT (OLD.status <=> 'dissolving'))
    OR (OLD.status = 'dissolving' AND NEW.status NOT IN ('dissolving', 'dissolved'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'void_app ne decide pas une dissolution par la moderation';
  END IF;
  IF SUBSTRING_INDEX(USER(), '@', 1) = 'void_hq' AND (OLD.status = 'dissolved' OR NEW.status = 'dissolved') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'void_hq ne dissout pas et ne modifie pas une guilde dissoute';
  END IF;
  -- 021 : le HQ ne touche plus a une guilde en dissolution (ni nom, ni gel) ; le cron du jeu la termine
  IF SUBSTRING_INDEX(USER(), '@', 1) = 'void_hq' AND OLD.status = 'dissolving' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'void_hq ne modifie pas une guilde en dissolution';
  END IF;
END//
DELIMITER ;
