-- 006 : station du joueur (relais, extracteur). Le temps est celui de MariaDB (UTC).
CREATE TABLE stations (
  user_id              BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  relay_state          ENUM('broken','repairing','repaired') NOT NULL DEFAULT 'broken',
  repair_started_at    DATETIME NULL,
  repair_ready_at      DATETIME NULL,
  extractor_active     TINYINT(1) NOT NULL DEFAULT 0,
  extractor_started_at DATETIME NULL,
  last_extracted_at    DATETIME NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_stations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN : DROP TABLE stations;
