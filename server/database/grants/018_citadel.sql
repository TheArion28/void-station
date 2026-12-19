-- Droits de la CITADEL (migration 018_citadel, lot 0.2-2). Depuis web-vm-01 (root), APRES la migration :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/018_citadel.sql
-- Marqueurs @WEB_VM1@ et @WEB_VM2@ remplaces par apply-grants.sh (jamais d'adresse dans Git). Rejouable sans risque.
--
-- guild_wallets        : JEU lecture, ajout, modification du solde et de la chaine (metal, seq, last_hash, updated_at) ; jamais guild_id.
-- guild_ledger_entries : JEU lecture et ajout seulement (historique signe : ni UPDATE ni DELETE).
-- HQ : aucun droit (lot 0.2-4).
-- Retour arriere (AVANT le DOWN de la migration) : grants/018_citadel_revoke.sql.

GRANT SELECT, INSERT, UPDATE (metal, seq, last_hash, updated_at) ON voidstation.guild_wallets TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT, UPDATE (metal, seq, last_hash, updated_at) ON voidstation.guild_wallets TO 'void_app'@'@WEB_VM2@';

GRANT SELECT, INSERT ON voidstation.guild_ledger_entries TO 'void_app'@'@WEB_VM1@';
GRANT SELECT, INSERT ON voidstation.guild_ledger_entries TO 'void_app'@'@WEB_VM2@';
