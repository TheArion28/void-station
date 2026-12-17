-- Droits du compte de secours et des alertes du HQ (migration 013_hq_breakglass, DEC-055). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/013_hq_breakglass.sql
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git).
--
-- hq_breakglass : le HQ (commande SSH et controle d'expiration) lit, cree et modifie l'etat ; jamais de DELETE ;
--                 ni l'id ni le compte rattache (staff_id) ne sont modifiables. Le jeu n'a aucun droit.
-- hq_alerts     : le HQ lit et depose (level, kind, message, staff_id seulement : il ne choisit ni la date ni l'etat d'envoi),
--                 jamais de mise a jour ni de suppression. Le jeu lit les colonnes utiles a l'envoi (pas staff_id)
--                 et ne modifie que mail_state et mailed_at. Personne ne supprime.
--
-- Retour arriere (a lancer AVANT le DOWN de la migration) : grants/013_hq_breakglass_revoke.sql, par apply-grants.sh.

GRANT SELECT, INSERT ON voidstation.hq_breakglass TO 'void_hq'@'@WEB_VM1@';
GRANT UPDATE (state, generation, sealed_at, opened_at, expires_at, closed_at, open_reason, close_cause, seal_mac) ON voidstation.hq_breakglass TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT, INSERT (level, kind, message, staff_id) ON voidstation.hq_alerts TO 'void_hq'@'@WEB_VM1@';
GRANT SELECT (id, level, kind, message, created_at, mail_state, mailed_at), UPDATE (mail_state, mailed_at) ON voidstation.hq_alerts TO 'void_app'@'@WEB_VM1@';

GRANT SELECT, INSERT ON voidstation.hq_breakglass TO 'void_hq'@'@WEB_VM2@';
GRANT UPDATE (state, generation, sealed_at, opened_at, expires_at, closed_at, open_reason, close_cause, seal_mac) ON voidstation.hq_breakglass TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT, INSERT (level, kind, message, staff_id) ON voidstation.hq_alerts TO 'void_hq'@'@WEB_VM2@';
GRANT SELECT (id, level, kind, message, created_at, mail_state, mailed_at), UPDATE (mail_state, mailed_at) ON voidstation.hq_alerts TO 'void_app'@'@WEB_VM2@';
