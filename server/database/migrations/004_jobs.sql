-- 004 : file de tâches, journal du cron, version du mot de passe (G4, H15)
CREATE TABLE jobs (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type       VARCHAR(40) NOT NULL,
  payload    TEXT NULL,
  status     ENUM('pending','sending','sent','failed') NOT NULL DEFAULT 'pending',
  attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  run_after  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_at  DATETIME NULL,
  last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at    DATETIME NULL,
  INDEX idx_jobs_run (status, run_after)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cron_runs (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task        VARCHAR(60) NOT NULL,
  host        VARCHAR(60) NOT NULL,
  started_at  DATETIME NOT NULL,
  finished_at DATETIME NULL,
  status      ENUM('ok','error') NULL,
  output      VARCHAR(500) NULL,
  INDEX idx_cron (task, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users ADD COLUMN pw_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER password_hash;

-- DOWN : ALTER TABLE users DROP COLUMN pw_version; DROP TABLE cron_runs; DROP TABLE jobs;
