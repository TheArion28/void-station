-- 018 : CITADEL persistante, stock de metal de la guilde et dons plafonnes (Alpha 0.2-2). Cahier V1.5 3.3 et 4.3. ASCII pur.
-- Tables nouvelles et deux lignes de reglages : aucune donnee existante n'est modifiee, l'ancien code les ignore sans risque.
--
-- guild_wallets        : stock de metal de chaque guilde (une ligne par guilde, creee a la fondation ou au premier don).
-- guild_ledger_entries : registre de la guilde, ajout seul, chaine HMAC comme le registre des joueurs (meme cle LEDGER_KEY,
--                        domaine separe « guild| »). Un don = une ecriture DEBIT au registre du joueur et une ecriture CREDIT au
--                        registre de la guilde, de MEME cle, dans la meme transaction. Aucun transfert implicite (cahier 3.3).
-- Reglages (game_tunables, lus par le jeu, modifiables plus tard par le HQ) :
--   guild_donation_daily_cap : metal qu'un joueur peut donner par 24 h glissantes, toutes guildes confondues (decision 19/12 : plafond
--                              par jour, sans frais) ; guild_metal_cap : capacite du stock d'une guilde.

CREATE TABLE guild_wallets (
  guild_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  metal       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  seq         BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_hash   CHAR(64) NOT NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_guild_wallets_guild FOREIGN KEY (guild_id) REFERENCES guilds(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guild_ledger_entries (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guild_id      BIGINT UNSIGNED NOT NULL,
  seq           BIGINT UNSIGNED NOT NULL,
  delta         BIGINT NOT NULL,
  balance_after BIGINT UNSIGNED NOT NULL,
  reason        VARCHAR(30) NOT NULL,
  idem_key      VARCHAR(64) NOT NULL,
  actor_id      BIGINT UNSIGNED NULL,
  prev_hash     CHAR(64) NOT NULL,
  entry_hash    CHAR(64) NOT NULL,
  created_at    DATETIME(6) NOT NULL,
  UNIQUE KEY uq_guild_ledger_seq (guild_id, seq),
  UNIQUE KEY uq_guild_ledger_idem (guild_id, idem_key),
  INDEX idx_guild_ledger_actor (actor_id, created_at),
  CONSTRAINT ck_guild_ledger_delta CHECK (delta <> 0),
  CONSTRAINT ck_guild_ledger_reason CHECK (reason REGEXP '^[a-z][a-z_]{0,29}$'),
  CONSTRAINT fk_guild_ledger_guild FOREIGN KEY (guild_id) REFERENCES guilds(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO game_tunables (name, int_value, min_value, max_value) VALUES
  ('guild_donation_daily_cap', 100, 1, 100000),
  ('guild_metal_cap', 5000, 100, 10000000);

-- DOWN (apres grants/018_citadel_revoke.sql) :
--   DROP TABLE guild_ledger_entries; DROP TABLE guild_wallets;
--   DELETE FROM game_tunables WHERE name IN ('guild_donation_daily_cap', 'guild_metal_cap');
--   DELETE FROM schema_migrations WHERE version = '018_citadel';
-- ATTENTION : le DOWN efface le stock des guildes ; les debits « guild_donation » restent au registre des joueurs (rien n'est rembourse).
