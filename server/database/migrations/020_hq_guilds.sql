-- 020 : HQ des guildes (Alpha 0.2-4) : moderation des guildes (renommer, geler) et page des reglages (game_tunables).
-- ASCII pur. Aucune donnee existante n'est modifiee ; deux listes ENUM sont allongees EN FIN (les valeurs existantes ne changent pas).
--
-- guilds.status : + 'frozen' (gelee par la moderation : plus aucune action de jeu, sauf quitter ; pas d'evenement).
--   La contrainte d'etat est remplacee pour accepter « frozen » (nom reserve, pas de date de dissolution).
-- guild_log.action : + 'renamed', 'frozen', 'unfrozen' (ecrites par le HQ, acteur NULL : les membres voient « la moderation »).
-- hq_tunable_requests : changement d'un reglage en classe C (un compte demande, un AUTRE approuve). L'ancienne valeur est
--   gardee : l'approbation n'ecrit que si le reglage n'a pas change entre-temps (sinon la demande est perimee).
-- Permissions : hq.guild.view (A), hq.guild.moderate (B : ressaisie, motif), hq.settings.view (A),
--   hq.settings.request et hq.settings.approve (C).

ALTER TABLE guilds MODIFY status ENUM('active','dissolved','frozen') NOT NULL DEFAULT 'active';
ALTER TABLE guilds DROP CONSTRAINT ck_guilds_state;
ALTER TABLE guilds ADD CONSTRAINT ck_guilds_state CHECK (
     (status IN ('active', 'frozen') AND name_key IS NOT NULL AND dissolved_at IS NULL)
  OR (status = 'dissolved' AND name_key IS NULL AND dissolved_at IS NOT NULL));

ALTER TABLE guild_log MODIFY action ENUM('created','joined','left','kicked','invited','requested','accepted','declined','cancelled',
  'role_changed','founder_transferred','mode_changed','dissolved','event_opened','event_succeeded','event_failed',
  'renamed','frozen','unfrozen') NOT NULL;

CREATE TABLE hq_tunable_requests (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(40) NOT NULL,
  old_value     INT NOT NULL,
  new_value     INT NOT NULL,
  reason        VARCHAR(255) NOT NULL,
  requested_by  BIGINT UNSIGNED NOT NULL,
  status        ENUM('pending','approved','rejected','cancelled','stale') NOT NULL DEFAULT 'pending',
  is_pending    TINYINT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at    DATETIME NOT NULL,
  decided_by    BIGINT UNSIGNED NULL,
  decided_at    DATETIME NULL,
  UNIQUE KEY uq_hq_tunable_pending (name, is_pending),
  INDEX idx_hq_tunable_status (status, id),
  CONSTRAINT ck_hq_tunable_change CHECK (new_value <> old_value),
  CONSTRAINT ck_hq_tunable_state CHECK (
       (status = 'pending' AND is_pending <=> 1 AND decided_at IS NULL)
    OR (status <> 'pending' AND is_pending IS NULL AND decided_at IS NOT NULL)),
  CONSTRAINT fk_hq_tunable_name FOREIGN KEY (name) REFERENCES game_tunables(name) ON DELETE RESTRICT,
  CONSTRAINT fk_hq_tunable_req FOREIGN KEY (requested_by) REFERENCES hq_staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO hq_permissions (slug, action_class, description) VALUES
  ('hq.guild.view',        'A', 'Consulter les guildes, leurs membres, leur stock et leur historique'),
  ('hq.guild.moderate',    'B', 'Renommer, geler ou degeler une guilde (ressaisie du mot de passe et du code, motif)'),
  ('hq.settings.view',     'A', 'Consulter les reglages du jeu'),
  ('hq.settings.request',  'C', 'Demander le changement d un reglage du jeu (ressaisie, puis approbation par un autre compte)'),
  ('hq.settings.approve',  'C', 'Approuver ou refuser le changement d un reglage demande par un autre compte');

-- Fondateur et administrateur : tout. Moderateur : consulter et moderer les guildes, voir les reglages. Auditeur : consultation.
INSERT INTO hq_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM hq_roles r JOIN hq_permissions p ON (
     (r.slug IN ('founder', 'admin') AND (p.slug LIKE 'hq.guild.%' OR p.slug LIKE 'hq.settings.%'))
  OR (r.slug = 'moderator' AND p.slug IN ('hq.guild.view', 'hq.guild.moderate', 'hq.settings.view'))
  OR (r.slug = 'auditor' AND p.slug IN ('hq.guild.view', 'hq.settings.view'))
);

-- DOWN (apres grants/020_hq_guilds_revoke.sql) :
--   DELETE FROM hq_permissions WHERE slug LIKE 'hq.guild.%' OR slug LIKE 'hq.settings.%';  (droits des grades : en cascade)
--   DROP TABLE hq_tunable_requests;
--   UPDATE guilds SET status = 'active' WHERE status = 'frozen';  (puis remettre la contrainte et la liste d'avant si besoin)
--   DELETE FROM schema_migrations WHERE version = '020_hq_guilds';
-- Les reglages deja changes restent a leur nouvelle valeur (l'audit garde l'ancienne).
