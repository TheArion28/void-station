-- 002 : limitation de débit et événements de sécurité (G5, H7, H15)
CREATE TABLE rate_limits (
  bucket       VARCHAR(120)      NOT NULL,
  window_start INT UNSIGNED      NOT NULL,
  hits         SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (bucket, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE security_events (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  profile    ENUM('game','hq','cli') NOT NULL,
  type       ENUM('csrf_fail','ratelimit','login_fail','2fa_fail','forbidden','scan_path') NOT NULL,
  ip         VARBINARY(16)     NOT NULL,
  user_id    BIGINT UNSIGNED   NULL,
  method     VARCHAR(8)        NOT NULL,
  uri        VARCHAR(500)      NOT NULL,
  ua         VARCHAR(255)      NULL,
  score      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_se_ip (ip, created_at),
  INDEX idx_se_type (type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN : DROP TABLE security_events; DROP TABLE rate_limits;
