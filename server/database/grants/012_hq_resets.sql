-- Droits de la reinitialisation des membres du HQ (migration 012_hq_resets, DEC-056). Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/012_hq_resets.sql
-- hq_resets : jamais de DELETE. Le compte du jeu (void_app) n'a aucun droit sur cette table.
-- Aucun nouveau droit sur hq_mfa_totp ni hq_mfa_backup_codes : une reinitialisation INVALIDE l'ancien 2FA (UPDATE), sans rien supprimer.
-- Retour arriere : REVOKE SELECT, INSERT, UPDATE ON voidstation.hq_resets FROM 'void_hq'@'192.0.2.10'; (idem .202)

GRANT SELECT, INSERT, UPDATE ON voidstation.hq_resets TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, UPDATE ON voidstation.hq_resets TO 'void_hq'@'192.0.2.10';
