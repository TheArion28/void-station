-- 012 : reinitialisation d'un membre du HQ (DEC-056), en classe C : un compte demande, un AUTRE compte approuve.
-- A l'approbation : mot de passe efface, 2FA et codes de secours invalides, sessions fermees, code a usage unique (24 h).
-- Le code n'est jamais stocke en clair : seule son empreinte (SHA-256) est en base. Aucune ligne n'est jamais supprimee.

CREATE TABLE hq_resets (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  target_id       BIGINT UNSIGNED NOT NULL,
  target_role_id  SMALLINT UNSIGNED NOT NULL,
  requested_by    BIGINT UNSIGNED NOT NULL,
  reason          VARCHAR(255) NOT NULL,
  status          ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at      DATETIME NOT NULL,
  decided_by      BIGINT UNSIGNED NULL,
  decided_at      DATETIME NULL,
  code_hash       CHAR(64) NULL,
  code_expires_at DATETIME NULL,
  used_at         DATETIME NULL,
  UNIQUE KEY uq_hq_resets_code (code_hash),
  INDEX idx_hq_resets_open (status, expires_at),
  INDEX idx_hq_resets_target (target_id, status),
  CONSTRAINT fk_hq_rs_target FOREIGN KEY (target_id) REFERENCES hq_staff(id),
  CONSTRAINT fk_hq_rs_role FOREIGN KEY (target_role_id) REFERENCES hq_roles(id),
  CONSTRAINT fk_hq_rs_req FOREIGN KEY (requested_by) REFERENCES hq_staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO hq_permissions (slug, action_class, description) VALUES
  ('hq.staff.reset.request', 'C', 'Demander la reinitialisation d un membre (ressaisie, puis approbation par un autre compte)'),
  ('hq.staff.reset.approve', 'C', 'Approuver ou refuser une reinitialisation demandee par un autre compte');

-- Memes grades que le changement de grade : fondateur et administrateur.
INSERT INTO hq_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM hq_roles r JOIN hq_permissions p ON p.slug IN ('hq.staff.reset.request', 'hq.staff.reset.approve')
WHERE r.slug IN ('founder', 'admin');

-- DOWN : DROP TABLE hq_resets; DELETE FROM hq_permissions WHERE slug LIKE 'hq.staff.reset.%';  (les lignes de hq_role_permissions partent en cascade)
