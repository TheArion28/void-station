-- Droits de la veille de l'extracteur (011). Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/011_station_pauses.sql
-- Le JEU cree une periode et la ferme (il ne modifie que la date de fin). Le HQ n'a aucun droit sur cette table.
-- Personne ne peut supprimer une periode (la suppression d'un joueur les emporte par la cle etrangere).

GRANT SELECT, INSERT ON voidstation.station_pauses TO 'void_app'@'192.0.2.10';
GRANT UPDATE (paused_until) ON voidstation.station_pauses TO 'void_app'@'192.0.2.10';

GRANT SELECT, INSERT ON voidstation.station_pauses TO 'void_app'@'192.0.2.10';
GRANT UPDATE (paused_until) ON voidstation.station_pauses TO 'void_app'@'192.0.2.10';

