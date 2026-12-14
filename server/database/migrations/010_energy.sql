-- 010 : energie de la station et pannes de reacteur (Alpha 0.1b).
-- Le HQ DEMANDE une panne (classe C) ; un AUTRE compte l'approuve ; le JEU l'active apres avoir tout reverifie (App\Game\Station).
-- Colonnes ecrites par le jeu : fault_from, fault_until, start_battery, result_code (et status apres approbation) : ecrites par le jeu seul.

ALTER TABLE stations
  ADD COLUMN battery    INT UNSIGNED NOT NULL DEFAULT 600 AFTER last_extracted_at,
  ADD COLUMN battery_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER battery;

-- Stations deja existantes (anterieures a la 0.1b) : batterie pleine (30 UE = 1800 UP.minute). Les nouvelles stations
-- demarrent a 10 UE (600) : c'est le scenario de reference de la feuille d'economie.
UPDATE stations SET battery = 1800, battery_at = UTC_TIMESTAMP();

CREATE TABLE station_faults (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  duration_min  SMALLINT UNSIGNED NOT NULL,
  reason        VARCHAR(255) NOT NULL,
  requested_by  BIGINT UNSIGNED NOT NULL,
  status        ENUM('pending','approved','done','rejected','cancelled','expired','failed') NOT NULL DEFAULT 'pending',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at    DATETIME NOT NULL,
  decided_by    BIGINT UNSIGNED NULL,
  decided_at    DATETIME NULL,
  fault_from    DATETIME NULL,
  fault_until   DATETIME NULL,
  start_battery INT UNSIGNED NULL,
  result_code   VARCHAR(40) NULL,
  INDEX idx_faults_user (user_id, status),
  INDEX idx_faults_status (status, id),
  INDEX idx_faults_active (status, fault_until),
  CONSTRAINT fk_faults_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_faults_req FOREIGN KEY (requested_by) REFERENCES hq_staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Descriptions en ASCII pur (les accents sont retablis a l'affichage par Hq\Labels).
INSERT INTO hq_permissions (slug, action_class, description) VALUES
  ('hq.station.fault.view',    'A', 'Consulter les pannes de reacteur'),
  ('hq.station.fault.request', 'C', 'Demander une panne de reacteur (ressaisie, puis approbation par un autre compte)'),
  ('hq.station.fault.approve', 'C', 'Approuver ou refuser une panne de reacteur demandee par un autre compte');

-- Fondateur et administrateur : tout. Auditeur : consultation seule.
INSERT INTO hq_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM hq_roles r JOIN hq_permissions p ON (
     (r.slug IN ('founder', 'admin') AND p.slug LIKE 'hq.station.fault.%')
  OR (r.slug = 'auditor' AND p.slug = 'hq.station.fault.view')
);

-- DOWN : DROP TABLE station_faults; ALTER TABLE stations DROP COLUMN battery_at, DROP COLUMN battery;
--        DELETE FROM hq_permissions WHERE slug LIKE 'hq.station.fault.%';
