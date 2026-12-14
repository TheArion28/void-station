-- Droits de l'etape 10B. Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/008_hq_staff.sql
-- hq_invitations et hq_change_requests : jamais de DELETE. Le compte du jeu n'a aucun droit sur ces tables.

GRANT SELECT, INSERT, UPDATE ON voidstation.hq_invitations TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_change_requests TO 'void_hq'@'192.0.2.10';

GRANT SELECT, INSERT, UPDATE ON voidstation.hq_invitations TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_change_requests TO 'void_hq'@'192.0.2.10';

