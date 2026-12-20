-- 022 : niveaux du stock de metal (Alpha 0.2-7). La capacite du stock d'un joueur depend de son niveau (1 a 4) ; un agrandissement
-- se paie en metal au registre (motif « storage_upgrade ») et dure un temps de travaux, calcule par le serveur.
-- ASCII pur. Aucune donnee de jeu n'est modifiee : tous les joueurs existants sont au niveau 1 (capacite inchangee : 200).
--
-- stations.storage_level    : niveau atteint (1 a 4).
-- stations.storage_target   : niveau vise par les travaux en cours (toujours storage_level + 1), NULL sans travaux.
-- stations.storage_ready_at : fin des travaux (heure de MariaDB, UTC), NULL sans travaux. Les deux ensemble, ou aucun.
-- Les valeurs (capacites, couts, durees) sont dans le code (App\Game\StorageRules) : VALEURS DE TEST, comme Rules.
-- Les droits existants couvrent ces colonnes (006 : void_app SELECT, INSERT, UPDATE sur stations ; void_hq SELECT) ;
-- grants/022_storage_levels.sql ajoute un declencheur de garde (le niveau ne baisse jamais et ne monte que par des travaux).

ALTER TABLE stations
  ADD COLUMN storage_level TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER last_extracted_at,
  ADD COLUMN storage_target TINYINT UNSIGNED NULL AFTER storage_level,
  ADD COLUMN storage_ready_at DATETIME NULL AFTER storage_target;
ALTER TABLE stations ADD CONSTRAINT ck_stations_storage CHECK (
  storage_level BETWEEN 1 AND 4 AND (
       (storage_target IS NULL AND storage_ready_at IS NULL)
    OR (storage_target IS NOT NULL AND storage_ready_at IS NOT NULL AND storage_target = storage_level + 1 AND storage_target <= 4)));
-- (IS NOT NULL explicite : une contrainte qui vaut NULL passe, piege connu ; teste par test-grants-022)
-- Travaux dus : le cron cherche les stations dont les travaux sont finis
ALTER TABLE stations ADD INDEX idx_stations_storage_ready (storage_ready_at);

-- DOWN (apres grants/022_storage_levels_revoke.sql) :
--   Les agrandissements deja payes restent au registre (ecritures signees « storage_upgrade », jamais effacees).
--   ATTENTION : un joueur au niveau 2 ou plus retrouve la capacite 200 ; un solde au-dela reste tel quel (aucun debit), mais
--   l'extraction s'arrete (stock plein) jusqu'a ce qu'il redescende sous 200. Le code de 0.2-6 doit etre redeploye AVANT.
--   ALTER TABLE stations DROP INDEX idx_stations_storage_ready;
--   ALTER TABLE stations DROP CONSTRAINT ck_stations_storage;
--   ALTER TABLE stations DROP COLUMN storage_ready_at, DROP COLUMN storage_target, DROP COLUMN storage_level;
--   DELETE FROM schema_migrations WHERE version = '022_storage_levels';
