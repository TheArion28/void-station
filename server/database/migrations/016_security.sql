-- 016 : blocage automatique des adresses IP abusives (Alpha 0.1b-10). Table NOUVELLE : l'ancien code l'ignore sans risque.
-- Le blocage est decide par le code (App\Security\IpBan) a partir de security_events : 15 evenements d'une meme adresse en
-- 10 minutes -> blocage d'une heure. Les requetes d'une adresse bloquee sont refusees (403) avant toute lecture de session.
-- Une ligne = un blocage. Elle n'est jamais supprimee : levee (lifted_at) ou echue (expires_at), elle reste comme historique.
-- Les droits et le garde-fou de suppression des comptes en attente sont dans grants/016_security.sql (a appliquer apres).
-- Descriptions en ASCII pur.

CREATE TABLE IF NOT EXISTS ip_bans (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip          VARBINARY(16)     NOT NULL,
  profile     ENUM('game','hq','cli') NOT NULL,
  events      SMALLINT UNSIGNED NOT NULL,
  created_at  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at  DATETIME          NOT NULL,
  lifted_at   DATETIME          NULL,
  lifted_by   VARCHAR(40)       NULL,
  lift_reason VARCHAR(200)      NULL,
  INDEX idx_ban_ip (ip, expires_at),
  CONSTRAINT chk_ban_lift CHECK ((lifted_at IS NULL) = (lifted_by IS NULL)),
  CONSTRAINT chk_ban_dates CHECK (expires_at > created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN (apres le retour arriere des droits : grants/016_security_revoke.sql) :
--   DROP TABLE ip_bans;
--   DELETE FROM schema_migrations WHERE version = '016_security';
-- Aucun autre objet n'est touche. Le garde-fou de suppression (declencheur users_guard_delete) est retire par le fichier de
-- retour arriere des droits, pas par ce DOWN.
