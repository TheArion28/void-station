-- 019 : premier evenement de guilde, la restauration du reacteur de la CITADEL (Alpha 0.2-3). Cahier V1.5 7.2 et 8.3. ASCII pur.
-- Tables nouvelles, deux valeurs ajoutees a la liste des actions de guild_log, des reglages : aucune donnee existante n'est modifiee.
--
-- guild_events          : un evenement de guilde. Ouvert par le cron (decision du 19/12 : automatique) pour une guilde d'au
--                         moins 7 jours. L'objectif est FIGE a l'ouverture (cahier 7.2) : nombre de membres actifs des 7 jours
--                         precedents (active_snapshot), membres retenus (effective_members = max(1, min(actifs, 20))), metal
--                         et analyses a atteindre, version de la formule. Rien de tout cela ne change ensuite (droits : ces
--                         colonnes ne sont pas modifiables). Un seul evenement ouvert par guilde (is_open, index unique).
-- guild_event_analyses  : etape « recherche simplifiee » : une analyse par membre et par evenement (cle primaire).
-- guild_unlocks         : ce que la guilde a debloque (premier embleme collectif, stock agrandi). Une seule fois chacun.
-- ATTENTION (piege connu) : un CHECK qui vaut NULL est accepte ; les colonnes NULL sont comparees avec <=>.

CREATE TABLE guild_events (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guild_id           BIGINT UNSIGNED NOT NULL,
  kind               ENUM('reactor') NOT NULL,
  status             ENUM('open','succeeded','failed') NOT NULL DEFAULT 'open',
  is_open            TINYINT NULL DEFAULT 1,
  origin             ENUM('auto','manual') NOT NULL,
  opened_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at         DATETIME NOT NULL,
  closed_at          DATETIME NULL,
  active_snapshot    SMALLINT UNSIGNED NOT NULL,
  effective_members  SMALLINT UNSIGNED NOT NULL,
  metal_target       INT UNSIGNED NOT NULL,
  analyses_target    SMALLINT UNSIGNED NOT NULL,
  formula            VARCHAR(20) NOT NULL,
  installed_by       BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_guild_events_open (guild_id, is_open),
  INDEX idx_guild_events_expiry (is_open, expires_at),
  INDEX idx_guild_events_guild (guild_id, kind, status),
  CONSTRAINT ck_guild_events_dates CHECK (expires_at > opened_at),
  CONSTRAINT ck_guild_events_targets CHECK (effective_members BETWEEN 1 AND 100 AND metal_target > 0 AND analyses_target >= 1),
  CONSTRAINT ck_guild_events_state CHECK (
       (status = 'open' AND is_open <=> 1 AND closed_at IS NULL AND installed_by IS NULL)
    OR (status = 'succeeded' AND is_open IS NULL AND closed_at IS NOT NULL AND installed_by IS NOT NULL)
    OR (status = 'failed' AND is_open IS NULL AND closed_at IS NOT NULL AND installed_by IS NULL)),
  CONSTRAINT fk_guild_events_guild FOREIGN KEY (guild_id) REFERENCES guilds(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guild_event_analyses (
  event_id    BIGINT UNSIGNED NOT NULL,
  user_id     BIGINT UNSIGNED NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_id, user_id),
  CONSTRAINT fk_guild_event_analyses_event FOREIGN KEY (event_id) REFERENCES guild_events(id) ON DELETE RESTRICT,
  CONSTRAINT fk_guild_event_analyses_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guild_unlocks (
  guild_id    BIGINT UNSIGNED NOT NULL,
  unlock_code ENUM('emblem_reactor','storage_bonus') NOT NULL,
  value       INT UNSIGNED NOT NULL DEFAULT 0,
  event_id    BIGINT UNSIGNED NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (guild_id, unlock_code),
  CONSTRAINT fk_guild_unlocks_guild FOREIGN KEY (guild_id) REFERENCES guilds(id) ON DELETE RESTRICT,
  CONSTRAINT fk_guild_unlocks_event FOREIGN KEY (event_id) REFERENCES guild_events(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Historique : trois actions de plus, ajoutees EN FIN de liste (les valeurs existantes ne changent pas)
ALTER TABLE guild_log MODIFY action ENUM('created','joined','left','kicked','invited','requested','accepted','declined','cancelled',
  'role_changed','founder_transferred','mode_changed','dissolved','event_opened','event_succeeded','event_failed') NOT NULL;

INSERT INTO game_tunables (name, int_value, min_value, max_value) VALUES
  ('guild_reactor_base', 300, 1, 1000000),
  ('guild_reactor_step', 100, 0, 1000000),
  ('guild_reactor_days', 7, 1, 60),
  ('guild_reactor_min_age_days', 7, 0, 365),
  ('guild_reactor_retry_hours', 24, 1, 720),
  ('guild_reactor_storage_bonus', 2500, 0, 10000000);

-- DOWN (apres grants/019_guild_events_revoke.sql) :
--   DROP TABLE guild_unlocks; DROP TABLE guild_event_analyses; DROP TABLE guild_events;
--   DELETE FROM game_tunables WHERE name LIKE 'guild\_reactor\_%';
--   (guild_log : laisser la liste etendue ; la raccourcir echoue si une ligne utilise une nouvelle valeur)
--   DELETE FROM schema_migrations WHERE version = '019_guild_events';
-- ATTENTION : le metal consomme par une installation reste au registre de la guilde (motif reactor_install) ; rien n'est rendu.
