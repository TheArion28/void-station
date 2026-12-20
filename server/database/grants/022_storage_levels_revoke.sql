-- RETOUR ARRIERE des droits 022_storage_levels (a lancer AVANT le DOWN de la migration 022). Depuis web-vm-01 (root) :
--   /var/www/voidstation.shendow.fr/bin/apply-grants.sh /var/www/voidstation.shendow.fr/database/grants/022_storage_levels_revoke.sql
-- Retire exactement ce que 022_storage_levels.sql ajoute (le declencheur ; aucun droit n'avait ete accorde).

DROP TRIGGER IF EXISTS voidstation.stations_guard_storage;
