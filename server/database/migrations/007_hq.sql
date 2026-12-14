-- 007 : HQ minimal (B2, B3, B4, B5, B10). Comptes staff, roles, permissions, 2FA, journal d'audit chaine.
-- Sessions du HQ : table SEPAREE de celle du jeu (le compte MariaDB du jeu n'y a aucun acces).

CREATE TABLE hq_roles (
  id     SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug   VARCHAR(40) NOT NULL,
  name   VARCHAR(60) NOT NULL,
  weight SMALLINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_hq_roles_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hq_permissions (
  id           SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug         VARCHAR(80) NOT NULL,
  action_class ENUM('A','B','C','D') NOT NULL DEFAULT 'A',
  description  VARCHAR(255) NOT NULL,
  UNIQUE KEY uq_hq_permissions_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hq_role_permissions (
  role_id       SMALLINT UNSIGNED NOT NULL,
  permission_id SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_hqrp_role FOREIGN KEY (role_id) REFERENCES hq_roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_hqrp_perm FOREIGN KEY (permission_id) REFERENCES hq_permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hq_staff (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(40)  NOT NULL,
  email         VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NULL,
  role_id       SMALLINT UNSIGNED NOT NULL,
  status        ENUM('invited','pending_mfa','active','disabled') NOT NULL DEFAULT 'pending_mfa',
  sess_version  INT UNSIGNED NOT NULL DEFAULT 1,
  created_by    BIGINT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL,
  last_login_ip VARBINARY(16) NULL,
  disabled_at   DATETIME NULL,
  UNIQUE KEY uq_hq_staff_username (username),
  UNIQUE KEY uq_hq_staff_email (email),
  CONSTRAINT fk_hq_staff_role FOREIGN KEY (role_id) REFERENCES hq_roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hq_mfa_totp (
  staff_id     BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  secret_enc   VARCHAR(255) NOT NULL,
  last_step    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  confirmed_at DATETIME NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_hq_totp_staff FOREIGN KEY (staff_id) REFERENCES hq_staff(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hq_mfa_backup_codes (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  staff_id   BIGINT UNSIGNED NOT NULL,
  code_hash  CHAR(64) NOT NULL,
  used_at    DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_hq_backup (staff_id, code_hash),
  CONSTRAINT fk_hq_backup_staff FOREIGN KEY (staff_id) REFERENCES hq_staff(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE hq_sessions (
  id            VARCHAR(128) NOT NULL PRIMARY KEY,
  profile       ENUM('game','hq') NOT NULL,
  data          MEDIUMBLOB NOT NULL,
  last_activity INT UNSIGNED NOT NULL,
  INDEX idx_hq_sessions_gc (profile, last_activity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- En-tete du journal : une seule ligne, verrouillee a chaque ajout (serialise la chaine)
CREATE TABLE hq_audit_head (
  id        TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  seq       BIGINT UNSIGNED NOT NULL,
  last_hash CHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal : ajout seul (aucun UPDATE ni DELETE pour les comptes applicatifs). Aucune cle etrangere : un compte
-- staff supprime ne doit jamais emporter ses traces.
CREATE TABLE hq_audit_log (
  seq         BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  created_at  DATETIME(6) NOT NULL,
  staff_id    BIGINT UNSIGNED NULL,
  actor       VARCHAR(40) NULL,
  role        VARCHAR(40) NULL,
  ip          VARBINARY(16) NOT NULL,
  ua          VARCHAR(255) NULL,
  request_id  CHAR(16) NOT NULL,
  action      VARCHAR(60) NOT NULL,
  target_type VARCHAR(40) NULL,
  target_id   VARCHAR(64) NULL,
  result      ENUM('ok','denied','error') NOT NULL,
  details     VARCHAR(2000) NULL,
  prev_hash   CHAR(64) NOT NULL,
  entry_hash  CHAR(64) NOT NULL,
  INDEX idx_hq_audit_created (created_at),
  INDEX idx_hq_audit_action (action, seq),
  INDEX idx_hq_audit_staff (staff_id, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO hq_audit_head (id, seq, last_hash) VALUES (1, 0, '0000000000000000000000000000000000000000000000000000000000000000');

-- Grades (poids : on ne peut agir que sur un grade strictement inferieur au sien)
INSERT INTO hq_roles (slug, name, weight) VALUES
  ('founder',   'Fondateur',    100),
  ('admin',     'Administrateur', 80),
  ('auditor',   'Auditeur',       60),
  ('moderator', 'Moderateur',     40);

INSERT INTO hq_permissions (slug, action_class, description) VALUES
  ('hq.dashboard.view', 'A', 'Voir le tableau de bord'),
  ('hq.audit.view',     'A', 'Consulter le journal d audit (la consultation est journalisee)'),
  ('hq.audit.verify',   'A', 'Verifier l integrite du journal d audit');

-- Separation des taches : seuls le fondateur et l auditeur voient le journal. L administrateur ne le voit pas.
INSERT INTO hq_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM hq_roles r JOIN hq_permissions p ON (
     r.slug = 'founder'
  OR (r.slug = 'auditor'   AND p.slug IN ('hq.dashboard.view', 'hq.audit.view', 'hq.audit.verify'))
  OR (r.slug IN ('admin', 'moderator') AND p.slug = 'hq.dashboard.view')
);

-- DOWN : DROP TABLE hq_audit_log, hq_audit_head, hq_sessions, hq_mfa_backup_codes, hq_mfa_totp, hq_staff, hq_role_permissions, hq_permissions, hq_roles;
