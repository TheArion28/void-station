-- 014 : journal du joueur (game_events), notifications internes (inbox), preferences et acquittement du rapport de retour.
-- Cahier V1.5 9.2 et 9.3. Tout est ecrit par le JEU ; le HQ n'a aucun droit sur ces tables.
-- Suppression en cascade avec le joueur : ce sont des donnees derivees (le registre du metal, lui, reste en RESTRICT).
-- Descriptions en ASCII pur.

-- Faits constates par le serveur. Ecriture idempotente : la cle de deduplication decrit CE QUI S'EST PASSE (ex. la cle
-- du registre pour une extraction), jamais l'heure de la lecture. Aucune mise a jour : un fait ne change pas.
-- Le type est controle par une liste blanche PHP (App\Game\Journal::TYPES) : 0.1b-8C ajoutera des types sans ALTER.
CREATE TABLE game_events (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     BIGINT UNSIGNED NOT NULL,
  type        VARCHAR(30) NOT NULL,
  dedupe_key  VARCHAR(80) NOT NULL,
  occurred_at DATETIME NOT NULL,
  v1          INT NOT NULL DEFAULT 0,
  v2          INT NOT NULL DEFAULT 0,
  v3          INT NOT NULL DEFAULT 0,
  v4          INT NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_game_events_dedupe (user_id, dedupe_key),
  INDEX idx_game_events_user (user_id, occurred_at),
  INDEX idx_game_events_purge (occurred_at),
  CONSTRAINT ck_game_events_type CHECK (type REGEXP '^[a-z][a-z_]{0,29}$'),
  CONSTRAINT ck_game_events_key CHECK (dedupe_key REGEXP '^[A-Za-z0-9:_.-]{3,80}$'),
  CONSTRAINT fk_game_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notifications internes. Contenu IMMUABLE (seul read_at change, droit par colonne). Aucun texte venant du serveur :
-- le front affiche un texte choisi par le type (identifiant de chaine) et au plus 4 entiers positifs.
CREATE TABLE notifications (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    BIGINT UNSIGNED NOT NULL,
  kind       VARCHAR(30) NOT NULL,
  priority   ENUM('critical','important','info') NOT NULL,
  dedupe_key VARCHAR(80) NOT NULL,
  p1         INT UNSIGNED NOT NULL DEFAULT 0,
  p2         INT UNSIGNED NOT NULL DEFAULT 0,
  p3         INT UNSIGNED NOT NULL DEFAULT 0,
  p4         INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  read_at    DATETIME NULL,
  UNIQUE KEY uq_notifications_dedupe (user_id, dedupe_key),
  INDEX idx_notifications_user (user_id, created_at),
  INDEX idx_notifications_purge (created_at),
  CONSTRAINT ck_notifications_kind CHECK (kind REGEXP '^[a-z][a-z_]{0,29}$'),
  CONSTRAINT ck_notifications_key CHECK (dedupe_key REGEXP '^[A-Za-z0-9:_.-]{3,80}$'),
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preferences et acquittement du rapport. Deux colonnes modifiees par des requetes SEPAREES qui ne touchent que la leur.
-- report_ack_at est monotone (garanti par la requete : il ne recule jamais).
CREATE TABLE notification_prefs (
  user_id       BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  mute_info     TINYINT(1) NOT NULL DEFAULT 0,
  report_ack_at DATETIME NULL,
  CONSTRAINT ck_notification_prefs_mute CHECK (mute_info IN (0, 1)),
  CONSTRAINT fk_notification_prefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reglages du jeu ecrits une seule fois (jamais modifies ni supprimes par le jeu). Premier usage : 'journal_cutoff',
-- date de coupure a partir de laquelle "somme des faits d extraction = somme du registre" est exigee (sans
-- retro-remplissage). Posee par `php app/cli_journal.php cutoff` APRES le deploiement du code.
CREATE TABLE game_settings (
  name   VARCHAR(40) NOT NULL PRIMARY KEY,
  value  VARCHAR(64) NOT NULL,
  set_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT ck_game_settings_name CHECK (name REGEXP '^[a-z][a-z_]{0,39}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN :
--   DROP TABLE game_settings; DROP TABLE notification_prefs; DROP TABLE notifications; DROP TABLE game_events;
--   DELETE FROM schema_migrations WHERE version = '014_journal';
