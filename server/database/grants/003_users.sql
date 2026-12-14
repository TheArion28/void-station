-- Droits de l'étape 6A. À exécuter en root sur lxc-mariadb-01 : mariadb < 003_users.sql
-- void_hq ne peut PAS lire password_hash (droit par colonne) ; login_history est en ajout seul pour le jeu.

GRANT SELECT, INSERT, UPDATE ON voidstation.users TO 'void_app'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.user_tokens TO 'void_app'@'192.0.2.10';
GRANT INSERT ON voidstation.login_history TO 'void_app'@'192.0.2.10';
GRANT SELECT (id, username, email, status, email_verified_at, created_at, last_login_at) ON voidstation.users TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.login_history TO 'void_hq'@'192.0.2.10';

GRANT SELECT, INSERT, UPDATE ON voidstation.users TO 'void_app'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.user_tokens TO 'void_app'@'192.0.2.10';
GRANT INSERT ON voidstation.login_history TO 'void_app'@'192.0.2.10';
GRANT SELECT (id, username, email, status, email_verified_at, created_at, last_login_at) ON voidstation.users TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.login_history TO 'void_hq'@'192.0.2.10';
