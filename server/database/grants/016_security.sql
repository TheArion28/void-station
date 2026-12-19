-- Droits du lot 0.1b-10 (migration 016_security) : blocage automatique des IP et purge des comptes jamais actives.
-- Depuis web-vm-01 (root), APRES la migration :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/016_security.sql
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git). Rejouable sans risque.
-- Ce fichier s'execute en root sur le serveur MariaDB : c'est pourquoi le declencheur (qui peut demander des droits eleves
-- selon la configuration) est ici et non dans la migration.
--
-- ip_bans :
--   JEU : lecture et ajout seulement (il cree un blocage, il ne le leve jamais) ; ni UPDATE ni DELETE.
--   HQ  : lecture, ajout, et levee (lifted_at, lifted_by, lift_reason SEULEMENT : l'adresse, l'echeance et le compteur ne
--         changent plus). Aucun DELETE pour personne : l'historique des blocages est conserve.
-- security_events : les deux profils lisent les deux colonnes dont le compteur a besoin (adresse et date), rien d'autre.
--
-- users (purge des comptes en attente, DEC-039) : le jeu recoit DELETE. MariaDB ne sait pas limiter DELETE a certaines lignes ;
-- le declencheur users_guard_delete le fait a sa place : pour le compte void_app, la suppression est REFUSEE sauf si le compte
-- est « pending », sans e-mail verifie, et cree depuis plus de 7 jours. Les autres comptes MariaDB (migration, HQ, tests) ne
-- sont pas concernes. Les cles etrangeres RESTRICT (portefeuille, station, registre...) protegent en plus tout joueur qui a joue.
-- Retour arriere : grants/016_security_revoke.sql (AVANT le DOWN de la migration).

GRANT SELECT, INSERT ON voidstation.ip_bans TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT ON voidstation.ip_bans TO 'void_app'@'@WEB_VM2@';
GRANT SELECT (ip, created_at) ON voidstation.security_events TO 'void_app'@'@WEB_VM1@';
GRANT SELECT (ip, created_at) ON voidstation.security_events TO 'void_app'@'@WEB_VM2@';

GRANT SELECT, INSERT, UPDATE (lifted_at, lifted_by, lift_reason) ON voidstation.ip_bans TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT, INSERT, UPDATE (lifted_at, lifted_by, lift_reason) ON voidstation.ip_bans TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT (ip, created_at) ON voidstation.security_events TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT (ip, created_at) ON voidstation.security_events TO 'void_hq'@'@WEB_VM2@';

-- Le declencheur AVANT le droit : si la creation du declencheur echoue, le script s'arrete avant d'accorder DELETE.
DELIMITER //
CREATE OR REPLACE TRIGGER voidstation.users_guard_delete BEFORE DELETE ON voidstation.users FOR EACH ROW
BEGIN
  IF SUBSTRING_INDEX(USER(), '@', 1) = 'void_app'
     AND NOT (OLD.status = 'pending' AND OLD.email_verified_at IS NULL AND OLD.created_at < UTC_TIMESTAMP() - INTERVAL 7 DAY) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'void_app ne peut supprimer que des comptes en attente depuis plus de 7 jours';
  END IF;
END//
DELIMITER ;

GRANT DELETE ON voidstation.users TO 'void_app'@'@WEB_VM1@';
GRANT DELETE ON voidstation.users TO 'void_app'@'@WEB_VM2@';
