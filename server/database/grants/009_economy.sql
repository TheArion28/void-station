-- Droits de l'etape 11A. Depuis web-vm-01 (root) :
--   ssh root@192.0.2.10 mariadb < /var/www/voidstation.shendow.fr/database/grants/009_economy.sql
--
-- hq_adjustments : le HQ cree et decide (SELECT, INSERT, UPDATE). Le JEU lit les demandes approuvees et ne peut modifier QUE
-- les colonnes de son propre resultat (statut, date et numero d'ecriture d'application, code de resultat) : il ne peut
-- ni changer le montant, ni le joueur, ni le demandeur, ni l'approbateur. Aucun DELETE pour personne.
-- reconciliation_runs : le jeu ecrit et purge (le cron supprime apres 90 jours), le HQ lit.
-- Le HQ n'a TOUJOURS aucun droit d'ecriture sur wallets, ledger_entries ni users (il ne peut pas fabriquer du metal).

GRANT SELECT, INSERT, UPDATE ON voidstation.hq_adjustments TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.hq_adjustments TO 'void_app'@'192.0.2.10';
GRANT UPDATE (status, applied_at, ledger_seq, result_code) ON voidstation.hq_adjustments TO 'void_app'@'192.0.2.10';
GRANT SELECT ON voidstation.reconciliation_runs TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, DELETE ON voidstation.reconciliation_runs TO 'void_app'@'192.0.2.10';

GRANT SELECT, INSERT, UPDATE ON voidstation.hq_adjustments TO 'void_hq'@'192.0.2.10';
GRANT SELECT ON voidstation.hq_adjustments TO 'void_app'@'192.0.2.10';
GRANT UPDATE (status, applied_at, ledger_seq, result_code) ON voidstation.hq_adjustments TO 'void_app'@'192.0.2.10';
GRANT SELECT ON voidstation.reconciliation_runs TO 'void_hq'@'192.0.2.10';
GRANT SELECT, INSERT, DELETE ON voidstation.reconciliation_runs TO 'void_app'@'192.0.2.10';

