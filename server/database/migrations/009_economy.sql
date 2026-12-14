-- 009 : economie du HQ (H5). Demandes d'ajustement de metal (classe C) et resultats du rapprochement du registre.
-- Le HQ ne touche jamais au registre (il n'a pas LEDGER_KEY) : il cree des demandes, le JEU les applique.

CREATE TABLE hq_adjustments (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      BIGINT UNSIGNED NOT NULL,
  delta        INT NOT NULL,
  reason       VARCHAR(255) NOT NULL,
  requested_by BIGINT UNSIGNED NOT NULL,
  status       ENUM('pending','approved','applied','rejected','cancelled','expired','failed') NOT NULL DEFAULT 'pending',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at   DATETIME NOT NULL,
  decided_by   BIGINT UNSIGNED NULL,
  decided_at   DATETIME NULL,
  applied_at   DATETIME NULL,
  ledger_seq   BIGINT UNSIGNED NULL,
  result_code  VARCHAR(40) NULL,
  INDEX idx_hq_adj_status (status, id),
  INDEX idx_hq_adj_user (user_id, status),
  INDEX idx_hq_adj_applied (status, applied_at),
  CONSTRAINT fk_hq_adj_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_hq_adj_req FOREIGN KEY (requested_by) REFERENCES hq_staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reconciliation_runs (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  started_at      DATETIME NOT NULL,
  finished_at     DATETIME NOT NULL,
  host            VARCHAR(60) NOT NULL,
  status          ENUM('ok','anomalies','error') NOT NULL,
  wallets_checked INT UNSIGNED NOT NULL DEFAULT 0,
  entries_checked BIGINT UNSIGNED NOT NULL DEFAULT 0,
  anomalies       INT UNSIGNED NOT NULL DEFAULT 0,
  metal_wallets   BIGINT NOT NULL DEFAULT 0,
  metal_ledger    BIGINT NOT NULL DEFAULT 0,
  summary         VARCHAR(1000) NULL,
  INDEX idx_recon_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Descriptions en ASCII pur (les accents sont retablis a l'affichage par Hq\Labels).
INSERT INTO hq_permissions (slug, action_class, description) VALUES
  ('hq.economy.view',           'A', 'Consulter les joueurs, leur registre de metal et les ajustements'),
  ('hq.economy.adjust.request', 'C', 'Demander un ajustement de metal (ressaisie, puis approbation par un autre compte)'),
  ('hq.economy.adjust.approve', 'C', 'Approuver ou refuser un ajustement de metal demande par un autre compte');

-- Fondateur : tout. Administrateur : tout (separation des taches : pas le journal). Auditeur : consultation seule.
INSERT INTO hq_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM hq_roles r JOIN hq_permissions p ON (
     (r.slug IN ('founder', 'admin') AND p.slug LIKE 'hq.economy.%')
  OR (r.slug = 'auditor' AND p.slug = 'hq.economy.view')
);

-- DOWN : DROP TABLE reconciliation_runs; DROP TABLE hq_adjustments; DELETE FROM hq_permissions WHERE slug LIKE 'hq.economy.%';
