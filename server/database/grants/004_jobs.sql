-- Droits de l'étape 6B. Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/004_jobs.sql
-- void_hq ne peut PAS lire jobs.payload (qui contient des jetons) : droit par colonne.

GRANT SELECT, INSERT, UPDATE, DELETE ON voidstation.jobs TO 'void_app'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE, DELETE ON voidstation.cron_runs TO 'void_app'@'192.0.2.10';
GRANT DELETE ON voidstation.user_tokens TO 'void_app'@'192.0.2.10';
GRANT SELECT (id, type, status, attempts, run_after, locked_at, last_error, created_at, sent_at) ON voidstation.jobs TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.cron_runs TO 'void_hq'@'192.0.2.10';

GRANT SELECT, INSERT, UPDATE, DELETE ON voidstation.jobs TO 'void_app'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE, DELETE ON voidstation.cron_runs TO 'void_app'@'192.0.2.10';
GRANT DELETE ON voidstation.user_tokens TO 'void_app'@'192.0.2.10';
GRANT SELECT (id, type, status, attempts, run_after, locked_at, last_error, created_at, sent_at) ON voidstation.jobs TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.cron_runs TO 'void_hq'@'192.0.2.10';
