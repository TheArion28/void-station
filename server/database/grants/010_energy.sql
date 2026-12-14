-- Droits de l'etape 0.1b. Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/010_energy.sql
--
-- station_faults : le HQ DEMANDE et DECIDE (il cree la demande et ne modifie que son statut et la decision). Le JEU lit et ne peut
-- modifier QUE son propre resultat (statut, debut et fin de la panne, batterie de depart, code de resultat). Le jeu ne peut rien creer.
-- Personne ne peut supprimer. Aucun verrou de ligne n'est pris sur cette table (la station verrouillee sert de verrou).

GRANT SELECT ON voidstation.station_faults TO 'void_hq'@'192.0.2.10';
GRANT INSERT (user_id, duration_min, reason, requested_by, expires_at) ON voidstation.station_faults TO 'void_hq'@'192.0.2.10';
GRANT UPDATE (status, decided_by, decided_at) ON voidstation.station_faults TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.station_faults TO 'void_app'@'192.0.2.10';
GRANT UPDATE (status, fault_from, fault_until, start_battery, result_code) ON voidstation.station_faults TO 'void_app'@'192.0.2.10';

GRANT SELECT ON voidstation.station_faults TO 'void_hq'@'192.0.2.10';
GRANT INSERT (user_id, duration_min, reason, requested_by, expires_at) ON voidstation.station_faults TO 'void_hq'@'192.0.2.10';
GRANT UPDATE (status, decided_by, decided_at) ON voidstation.station_faults TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.station_faults TO 'void_app'@'192.0.2.10';
GRANT UPDATE (status, fault_from, fault_until, start_battery, result_code) ON voidstation.station_faults TO 'void_app'@'192.0.2.10';

