-- Droits de l'etape 10A. Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/007_hq.sql
-- Le compte du jeu (void_app) n'a AUCUN droit sur les tables hq_*.
-- hq_audit_log : INSERT et SELECT seulement (ajout seul). Aucune suppression nulle part dans le HQ.
-- La derniere section retire au HQ l'acces a la table de sessions du jeu (remplacee par hq_sessions).

GRANT SELECT ON voidstation.hq_roles TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.hq_permissions TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.hq_role_permissions TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_staff TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_mfa_totp TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_mfa_backup_codes TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE, DELETE ON voidstation.hq_sessions TO 'void_hq'@'192.0.2.10';
GRANT SELECT, UPDATE ON voidstation.hq_audit_head TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT ON voidstation.hq_audit_log TO 'void_hq'@'192.0.2.10';

GRANT SELECT ON voidstation.hq_roles TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.hq_permissions TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.hq_role_permissions TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_staff TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_mfa_totp TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_mfa_backup_codes TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE, DELETE ON voidstation.hq_sessions TO 'void_hq'@'192.0.2.10';
GRANT SELECT, UPDATE ON voidstation.hq_audit_head TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT ON voidstation.hq_audit_log TO 'void_hq'@'192.0.2.10';

-- A executer APRES le deploiement du code de l'etape 10A (le HQ n'utilise plus la table `sessions`).
REVOKE SELECT, INSERT, UPDATE, DELETE ON voidstation.sessions FROM 'void_hq'@'192.0.2.10';
REVOKE SELECT, INSERT, UPDATE, DELETE ON voidstation.sessions FROM 'void_hq'@'192.0.2.10';
