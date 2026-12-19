-- 017 : fondations des guildes (Alpha 0.2-1). Cahier V1.5 3.3, 3.4 et 14 (Alpha 0.2). Descriptions en ASCII pur.
-- Tables nouvelles uniquement : aucune donnee existante n'est modifiee, l'ancien code les ignore sans risque.
--
-- game_tunables  : reglages du jeu MODIFIABLES plus tard depuis le HQ (lot 0.2-4), avec bornes. Le jeu les LIT seulement.
--                  Distinct de game_settings (014), qui garde des valeurs posees une seule fois par le jeu (coupure du journal).
-- guilds         : une guilde. Le nom est unique sur sa forme normalisee (name_key : minuscules, sans accents, espaces simples),
--                  liberee quand la guilde est dissoute (name_key NULL ; plusieurs NULL sont permis par un index unique).
--                  create_cost garde le cout paye a la creation (le reglage peut changer ensuite) : cli_journal verify controle que
--                  chaque guilde payante a exactement son debit au registre, et chaque debit sa guilde.
-- guild_members  : UNE guilde au plus par joueur (cle primaire = user_id). Un seul fondateur par guilde (founder_mark vaut 1 pour
--                  le fondateur, NULL sinon, et UNIQUE (guild_id, founder_mark)). Quitter = supprimer la ligne ; l'historique reste
--                  dans guild_log.
-- guild_requests : invitations (envoyees par la guilde) et demandes (envoyees par un joueur). is_pending vaut 1 tant qu'elle est
--                  en attente, NULL ensuite : UNIQUE (guild_id, user_id, is_pending) refuse deux demandes en attente identiques.
-- guild_log      : historique en ajout seul (droits : INSERT et SELECT, jamais UPDATE ni DELETE).
--
-- ATTENTION (piege connu) : un CHECK dont le resultat est NULL est ACCEPTE par MariaDB. Les colonnes qui peuvent etre NULL
-- sont comparees avec <=> (egalite sure vis-a-vis de NULL).

CREATE TABLE game_tunables (
  name        VARCHAR(40) NOT NULL PRIMARY KEY,
  int_value   INT NOT NULL,
  min_value   INT NOT NULL,
  max_value   INT NOT NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by  VARCHAR(40) NOT NULL DEFAULT 'migration',
  CONSTRAINT ck_game_tunables_name CHECK (name REGEXP '^[a-z][a-z0-9_]{2,39}$'),
  CONSTRAINT ck_game_tunables_range CHECK (min_value <= max_value AND int_value BETWEEN min_value AND max_value)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO game_tunables (name, int_value, min_value, max_value) VALUES
  ('guild_create_cost', 150, 0, 100000),
  ('guild_max_members', 20, 2, 100);

CREATE TABLE guilds (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(24) NOT NULL,
  name_key      VARCHAR(24) NULL,
  join_mode     ENUM('open','invite','request') NOT NULL DEFAULT 'invite',
  status        ENUM('active','dissolved') NOT NULL DEFAULT 'active',
  created_by    BIGINT UNSIGNED NOT NULL,
  create_cost   INT UNSIGNED NOT NULL DEFAULT 0,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dissolved_at  DATETIME NULL,
  UNIQUE KEY uq_guilds_name_key (name_key),
  INDEX idx_guilds_status (status, join_mode),
  CONSTRAINT ck_guilds_name CHECK (CHAR_LENGTH(name) BETWEEN 3 AND 24),
  CONSTRAINT ck_guilds_state CHECK (
       (status = 'active' AND name_key IS NOT NULL AND dissolved_at IS NULL)
    OR (status = 'dissolved' AND name_key IS NULL AND dissolved_at IS NOT NULL)),
  CONSTRAINT fk_guilds_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guild_members (
  user_id       BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  guild_id      BIGINT UNSIGNED NOT NULL,
  role          ENUM('founder','officer','member') NOT NULL DEFAULT 'member',
  founder_mark  TINYINT AS (IF(role = 'founder', 1, NULL)) PERSISTENT,
  joined_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_guild_members_founder (guild_id, founder_mark),
  INDEX idx_guild_members_guild (guild_id, role),
  CONSTRAINT fk_guild_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_guild_members_guild FOREIGN KEY (guild_id) REFERENCES guilds(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guild_requests (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guild_id      BIGINT UNSIGNED NOT NULL,
  user_id       BIGINT UNSIGNED NOT NULL,
  kind          ENUM('invite','request') NOT NULL,
  status        ENUM('pending','accepted','declined','cancelled','expired') NOT NULL DEFAULT 'pending',
  is_pending    TINYINT NULL DEFAULT 1,
  created_by    BIGINT UNSIGNED NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at    DATETIME NOT NULL,
  decided_at    DATETIME NULL,
  decided_by    BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_guild_requests_pending (guild_id, user_id, is_pending),
  INDEX idx_guild_requests_user (user_id, is_pending),
  INDEX idx_guild_requests_expiry (is_pending, expires_at),
  CONSTRAINT ck_guild_requests_dates CHECK (expires_at > created_at),
  CONSTRAINT ck_guild_requests_state CHECK (
       (status = 'pending' AND is_pending <=> 1 AND decided_at IS NULL)
    OR (status <> 'pending' AND is_pending IS NULL AND decided_at IS NOT NULL)),
  CONSTRAINT fk_guild_requests_guild FOREIGN KEY (guild_id) REFERENCES guilds(id) ON DELETE RESTRICT,
  -- Une invitation vers un compte purge (jamais active) part avec lui ; les auteurs ne sont pas lies (historique conserve)
  CONSTRAINT fk_guild_requests_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guild_log (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guild_id      BIGINT UNSIGNED NOT NULL,
  action        ENUM('created','joined','left','kicked','invited','requested','accepted','declined','cancelled',
                     'role_changed','founder_transferred','mode_changed','dissolved') NOT NULL,
  actor_id      BIGINT UNSIGNED NULL,
  target_id     BIGINT UNSIGNED NULL,
  detail        VARCHAR(20) NULL,
  created_at    DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  INDEX idx_guild_log_guild (guild_id, id),
  CONSTRAINT ck_guild_log_detail CHECK (detail IS NULL OR detail REGEXP '^[a-z0-9_:]{1,20}$'),
  CONSTRAINT fk_guild_log_guild FOREIGN KEY (guild_id) REFERENCES guilds(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN (apres grants/017_guilds_revoke.sql) :
--   DROP TABLE guild_log; DROP TABLE guild_requests; DROP TABLE guild_members; DROP TABLE guilds; DROP TABLE game_tunables;
--   DELETE FROM schema_migrations WHERE version = '017_guilds';
-- ATTENTION : le DOWN efface les guildes creees. Le metal debite pour les creer reste au registre (motif guild_create) : le
-- retour arriere ne rembourse rien (aucune ecriture du registre ne s'efface).
