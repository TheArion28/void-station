-- 021 : cycle de vie des guildes (Alpha 0.2-5) : succession du fondateur absent, dissolution avec partage du stock, dissolution
-- par la moderation (classe C), embleme collectif choisi dans un catalogue fixe.
-- ASCII pur. Aucune donnee de jeu n'est modifiee, sauf users.last_seen_at initialise a partir de last_login_at.
-- Deux listes ENUM sont allongees EN FIN (les valeurs existantes ne changent pas).
--
-- users.last_seen_at : derniere presence d'un joueur (connexion, ou requete du jeu, au plus une ecriture par heure). Sert a la
--   succession : un fondateur absent depuis guild_succession_days jours est remplace (le cookie de session peut vivre plus
--   longtemps que la derniere connexion, d'ou cette colonne plutot que last_login_at).
-- guilds.status : + 'dissolving' (dissolution approuvee par le HQ, executee par le cron du jeu : plus aucune action, pas meme
--   quitter, le temps du partage). La contrainte d'etat accepte « dissolving » comme une guilde vivante (nom reserve).
-- guilds.emblem_symbol / emblem_color : embleme collectif (catalogue fixe : 12 symboles, 8 couleurs), NULL tant qu'il n'est pas
--   choisi. Les deux ensemble, ou aucun.
-- guild_log.action : + 'founder_succeeded' (succession automatique), 'emblem_set', 'dissolving' (ecrite par le HQ).
-- hq_dissolve_requests : dissolution demandee par un compte du HQ, approuvee par un AUTRE (une seule demande en attente par guilde).
-- Reglages : guild_succession_days (14), guild_share_min_days (7 : anciennete minimale pour recevoir une part du stock).
-- Permissions : hq.guild.dissolve.request et hq.guild.dissolve.approve (C).

ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL AFTER last_login_at;
UPDATE users SET last_seen_at = last_login_at WHERE last_login_at IS NOT NULL;

ALTER TABLE guilds MODIFY status ENUM('active','dissolved','frozen','dissolving') NOT NULL DEFAULT 'active';
ALTER TABLE guilds DROP CONSTRAINT ck_guilds_state;
ALTER TABLE guilds ADD CONSTRAINT ck_guilds_state CHECK (
     (status IN ('active', 'frozen', 'dissolving') AND name_key IS NOT NULL AND dissolved_at IS NULL)
  OR (status = 'dissolved' AND name_key IS NULL AND dissolved_at IS NOT NULL));
ALTER TABLE guilds ADD COLUMN emblem_symbol TINYINT UNSIGNED NULL, ADD COLUMN emblem_color TINYINT UNSIGNED NULL;
ALTER TABLE guilds ADD CONSTRAINT ck_guilds_emblem CHECK (
     (emblem_symbol IS NULL AND emblem_color IS NULL)
  OR (emblem_symbol IS NOT NULL AND emblem_color IS NOT NULL AND emblem_symbol BETWEEN 1 AND 12 AND emblem_color BETWEEN 1 AND 8));
-- (IS NOT NULL explicite : une contrainte qui vaut NULL passe, piege connu ; testee par test-grants-021)

ALTER TABLE guild_log MODIFY action ENUM('created','joined','left','kicked','invited','requested','accepted','declined','cancelled',
  'role_changed','founder_transferred','mode_changed','dissolved','event_opened','event_succeeded','event_failed',
  'renamed','frozen','unfrozen','founder_succeeded','emblem_set','dissolving') NOT NULL;

CREATE TABLE hq_dissolve_requests (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guild_id      BIGINT UNSIGNED NOT NULL,
  reason        VARCHAR(255) NOT NULL,
  requested_by  BIGINT UNSIGNED NOT NULL,
  status        ENUM('pending','approved','rejected','cancelled','stale') NOT NULL DEFAULT 'pending',
  is_pending    TINYINT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at    DATETIME NOT NULL,
  decided_by    BIGINT UNSIGNED NULL,
  decided_at    DATETIME NULL,
  UNIQUE KEY uq_hq_dissolve_pending (guild_id, is_pending),
  INDEX idx_hq_dissolve_status (status, id),
  CONSTRAINT ck_hq_dissolve_state CHECK (
       (status = 'pending' AND is_pending <=> 1 AND decided_at IS NULL)
    OR (status <> 'pending' AND is_pending IS NULL AND decided_at IS NOT NULL)),
  CONSTRAINT fk_hq_dissolve_guild FOREIGN KEY (guild_id) REFERENCES guilds(id) ON DELETE RESTRICT,
  CONSTRAINT fk_hq_dissolve_req FOREIGN KEY (requested_by) REFERENCES hq_staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO game_tunables (name, int_value, min_value, max_value) VALUES
  ('guild_succession_days', 14, 7, 90),
  ('guild_share_min_days', 7, 0, 90);

INSERT INTO hq_permissions (slug, action_class, description) VALUES
  ('hq.guild.dissolve.request', 'C', 'Demander la dissolution d une guilde (ressaisie, motif, puis approbation par un autre compte)'),
  ('hq.guild.dissolve.approve', 'C', 'Approuver ou refuser la dissolution d une guilde demandee par un autre compte');

-- Fondateur et administrateur : demander et approuver. Moderateur : demander seulement. Auditeur : rien de plus.
INSERT INTO hq_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM hq_roles r JOIN hq_permissions p ON (
     (r.slug IN ('founder', 'admin') AND p.slug IN ('hq.guild.dissolve.request', 'hq.guild.dissolve.approve'))
  OR (r.slug = 'moderator' AND p.slug = 'hq.guild.dissolve.request')
);

-- DOWN (apres grants/021_guild_lifecycle_revoke.sql, et seulement si aucune guilde n'est « dissolving » ni n'a d'embleme) :
--   DELETE FROM hq_permissions WHERE slug LIKE 'hq.guild.dissolve.%';  (droits des grades : en cascade)
--   DROP TABLE hq_dissolve_requests;
--   DELETE FROM game_tunables WHERE name IN ('guild_succession_days', 'guild_share_min_days');
--   ALTER TABLE guilds DROP CONSTRAINT ck_guilds_emblem, DROP COLUMN emblem_symbol, DROP COLUMN emblem_color;
--   ALTER TABLE users DROP COLUMN last_seen_at;
--   (les listes ENUM et ck_guilds_state allongees peuvent rester : elles acceptent tout ce qu'acceptait 020)
--   DELETE FROM schema_migrations WHERE version = '021_guild_lifecycle';
-- Les parts deja versees restent au registre (ecritures signees, jamais effacees).
