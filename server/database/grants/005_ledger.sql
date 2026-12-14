-- Droits de l'étape 7. Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/005_ledger.sql
-- ledger_entries : jamais d'UPDATE ni de DELETE pour les comptes applicatifs (ajout seul).
-- void_hq : lecture seule. Ses ajustements (étape 11) passeront par un compte et une procédure dédiés.

GRANT SELECT, INSERT, UPDATE ON voidstation.wallets TO 'void_app'@'192.0.2.10';
GRANT SELECT, INSERT ON voidstation.ledger_entries TO 'void_app'@'192.0.2.10';
GRANT SELECT ON voidstation.wallets TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.ledger_entries TO 'void_hq'@'192.0.2.10';

GRANT SELECT, INSERT, UPDATE ON voidstation.wallets TO 'void_app'@'192.0.2.10';
GRANT SELECT, INSERT ON voidstation.ledger_entries TO 'void_app'@'192.0.2.10';
GRANT SELECT ON voidstation.wallets TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.ledger_entries TO 'void_hq'@'192.0.2.10';
