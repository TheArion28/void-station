-- Droits des niveaux du stock (migration 022_storage_levels, lot 0.2-7). Depuis web-vm-01 (root), APRES la migration :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/022_storage_levels.sql
-- Ce fichier s'execute en root sur le serveur MariaDB. Rejouable sans risque.
--
-- AUCUN droit nouveau : void_app a deja SELECT, INSERT, UPDATE sur stations (006) et void_hq SELECT seulement. Les colonnes
-- storage_* sont donc lues par le HQ (fiche du joueur, lecture seule) et ecrites par le jeu seul.
-- Declencheur de garde (defense en profondeur, en plus des controles du code) : pour void_app, le niveau ne baisse jamais et ne
-- monte que d'un cran, a la fin de travaux commences (storage_target = nouveau niveau). Les comptes d'administration (root,
-- void_migrate : scripts de test, reprise) ne sont pas concernes.
-- Retour arriere (AVANT le DOWN de la migration) : grants/022_storage_levels_revoke.sql.

DELIMITER //
CREATE OR REPLACE TRIGGER voidstation.stations_guard_storage BEFORE UPDATE ON voidstation.stations FOR EACH ROW
BEGIN
  IF SUBSTRING_INDEX(USER(), '@', 1) = 'void_app' AND NEW.storage_level <> OLD.storage_level
     AND NOT (NEW.storage_level = OLD.storage_level + 1 AND OLD.storage_target <=> NEW.storage_level AND NEW.storage_target IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'void_app ne change le niveau du stock qu a la fin de travaux';
  END IF;
END//
DELIMITER ;
