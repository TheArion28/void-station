-- 005 : registre du métal (G1, G2, G3, H5, H6, H15)
CREATE TABLE wallets (
  user_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  metal      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  seq        BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_hash  CHAR(64)        NOT NULL,
  updated_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_wallets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ledger_entries (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id       BIGINT UNSIGNED NOT NULL,
  seq           BIGINT UNSIGNED NOT NULL,
  delta         BIGINT          NOT NULL,
  balance_after BIGINT UNSIGNED NOT NULL,
  reason        VARCHAR(30)     NOT NULL,
  ref_type      VARCHAR(30)     NULL,
  ref_id        VARCHAR(64)     NULL,
  idem_key      VARCHAR(64)     NOT NULL,
  actor         ENUM('system','player','staff') NOT NULL DEFAULT 'system',
  actor_id      BIGINT UNSIGNED NULL,
  prev_hash     CHAR(64)        NOT NULL,
  entry_hash    CHAR(64)        NOT NULL,
  created_at    DATETIME(6)     NOT NULL,
  UNIQUE KEY uq_ledger_seq (user_id, seq),
  UNIQUE KEY uq_ledger_idem (user_id, idem_key),
  INDEX idx_ledger_created (created_at),
  CONSTRAINT chk_ledger_delta CHECK (delta <> 0),
  CONSTRAINT fk_ledger_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN : DROP TABLE ledger_entries; DROP TABLE wallets;
