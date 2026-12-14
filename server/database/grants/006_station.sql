-- Droits de l'étape 8. Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/006_station.sql
-- Jamais de DELETE sur stations. void_hq : lecture seule.

GRANT SELECT, INSERT, UPDATE ON voidstation.stations TO 'void_app'@'192.0.2.10';
GRANT SELECT ON voidstation.stations TO 'void_hq'@'192.0.2.10';

GRANT SELECT, INSERT, UPDATE ON voidstation.stations TO 'void_app'@'192.0.2.10';
GRANT SELECT ON voidstation.stations TO 'void_hq'@'192.0.2.10';
