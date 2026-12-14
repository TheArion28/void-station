-- 008 : gestion du personnel du HQ (B2, B6) : invitations, demandes de changement de grade (classe C), role d'approbation.

CREATE TABLE hq_invitations (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username   VARCHAR(40)  NOT NULL,
  email      VARCHAR(190) NOT NULL,
  role_id    SMALLINT UNSIGNED NOT NULL,
  code_hash  CHAR(64) NOT NULL,
  invited_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at    DATETIME NULL,
  revoked_at DATETIME NULL,
  UNIQUE KEY uq_hq_invitations_code (code_hash),
  INDEX idx_hq_invitations_open (used_at, revoked_at, expires_at),
  CONSTRAINT fk_hq_inv_role FOREIGN KEY (role_id) REFERENCES hq_roles(id),
  CONSTRAINT fk_hq_inv_by FOREIGN KEY (invited_by) REFERENCES hq_staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hq_change_requests (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  target_id    BIGINT UNSIGNED NOT NULL,
  from_role_id SMALLINT UNSIGNED NOT NULL,
  to_role_id   SMALLINT UNSIGNED NOT NULL,
  requested_by BIGINT UNSIGNED NOT NULL,
  reason       VARCHAR(255) NOT NULL,
  status       ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at   DATETIME NOT NULL,
  decided_by   BIGINT UNSIGNED NULL,
  decided_at   DATETIME NULL,
  INDEX idx_hq_cr_open (status, expires_at),
  INDEX idx_hq_cr_target (target_id, status),
  CONSTRAINT fk_hq_cr_target FOREIGN KEY (target_id) REFERENCES hq_staff(id),
  CONSTRAINT fk_hq_cr_from FOREIGN KEY (from_role_id) REFERENCES hq_roles(id),
  CONSTRAINT fk_hq_cr_to FOREIGN KEY (to_role_id) REFERENCES hq_roles(id),
  CONSTRAINT fk_hq_cr_req FOREIGN KEY (requested_by) REFERENCES hq_staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Descriptions en ASCII pur (le client SQL peut ne pas lire l'UTF-8 : aucun risque de caracteres corrompus).
-- Les accents des descriptions de l'etape 10A seront restaures a l'affichage par la page elle-meme (Hq\Labels).
INSERT INTO hq_permissions (slug, action_class, description) VALUES
  ('hq.staff.view',          'A', 'Voir la liste du personnel et les demandes en cours'),
  ('hq.staff.invite',        'B', 'Inviter un nouveau membre du personnel (ressaisie du mot de passe et du code)'),
  ('hq.staff.disable',       'B', 'Desactiver un compte du personnel (ressaisie du mot de passe et du code)'),
  ('hq.staff.role.request',  'C', 'Demander un changement de grade (ressaisie, puis approbation par un autre compte)'),
  ('hq.staff.role.approve',  'C', 'Approuver ou refuser un changement de grade demande par un autre compte');

-- Fondateur : tout. Administrateur : gestion du personnel (sans le journal : separation des taches).
-- Auditeur : lecture du personnel seulement. Moderateur : rien de plus.
INSERT INTO hq_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM hq_roles r JOIN hq_permissions p ON (
     (r.slug = 'founder' AND p.slug LIKE 'hq.staff.%')
  OR (r.slug = 'admin'   AND p.slug IN ('hq.staff.view', 'hq.staff.invite', 'hq.staff.disable', 'hq.staff.role.request', 'hq.staff.role.approve'))
  OR (r.slug = 'auditor' AND p.slug = 'hq.staff.view')
);

-- DOWN : DROP TABLE hq_change_requests; DROP TABLE hq_invitations; DELETE FROM hq_permissions WHERE slug LIKE 'hq.staff.%';
