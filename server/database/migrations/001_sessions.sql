-- 001 : sessions en base (G9, H2). Purge par le cron avec verrou.
CREATE TABLE sessions (
  id            VARCHAR(128)   NOT NULL PRIMARY KEY,
  profile       ENUM('game','hq') NOT NULL,
  data          MEDIUMBLOB     NOT NULL,
  last_activity INT UNSIGNED   NOT NULL,
  INDEX idx_sessions_gc (profile, last_activity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN : DROP TABLE sessions;
