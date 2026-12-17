-- 015 : evenement d'instabilite energetique (Alpha 0.1b-8C) : un evenement solo de 24 h, une micro-action de calibration.
-- Cahier V1.5 7.2. Tout est decide et ecrit par le JEU : le HQ n'a AUCUN droit sur cette table (il ne declenche ni ne resout rien).
-- Descriptions en ASCII pur. Aucune donnee existante n'est modifiee : la table est nouvelle, l'ancien code l'ignore sans risque.
--
-- Un evenement :
--   - s'ouvre (INSERT par le jeu : cible cachee tiree par le serveur, jamais envoyee au client avant la fin) ;
--   - recoit au plus 3 essais (try1..try3 : la VALEUR essayee ; le resultat low/high/ok se deduit de la cible, cote serveur) ;
--   - se ferme une seule fois : reussi (un essai a trouve la cible) ou rate (3 essais sans succes, ou delai depasse) ;
--   - porte un EFFET (batterie pleine + prime, ou batterie videe) pose a la fermeture et applique UNE SEULE fois par la station,
--     seulement hors panne : pendant une panne il reste en attente (effect_applied_at NULL) jusqu'a la fin de la panne.
-- Un seul evenement ouvert par joueur : is_open vaut 1 tant qu'il est ouvert, NULL ensuite (plusieurs NULL sont permis par un
-- index unique), donc UNIQUE (user_id, is_open) refuse un second evenement ouvert. La regle « un par semaine » (declenchement
-- automatique) est controlee par le code, sous le verrou de la station.

CREATE TABLE station_events (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id           BIGINT UNSIGNED NOT NULL,
  kind              VARCHAR(20) NOT NULL DEFAULT 'instability',
  origin            ENUM('auto','manual') NOT NULL,
  status            ENUM('open','succeeded','failed') NOT NULL DEFAULT 'open',
  is_open           TINYINT NULL DEFAULT 1,
  opened_at         DATETIME NOT NULL,
  expires_at        DATETIME NOT NULL,
  closed_at         DATETIME NULL,
  outcome           ENUM('success','attempts','timeout') NULL,
  target            TINYINT UNSIGNED NOT NULL,
  attempts          TINYINT UNSIGNED NOT NULL DEFAULT 0,
  try1              TINYINT UNSIGNED NULL,
  try2              TINYINT UNSIGNED NULL,
  try3              TINYINT UNSIGNED NULL,
  effect            ENUM('success','failure') NULL,
  effect_applied_at DATETIME NULL,
  UNIQUE KEY uq_station_events_open (user_id, is_open),
  INDEX idx_station_events_user (user_id, id),
  INDEX idx_station_events_expiry (is_open, expires_at),
  CONSTRAINT ck_station_events_kind CHECK (kind REGEXP '^[a-z][a-z_]{0,19}$'),
  CONSTRAINT ck_station_events_target CHECK (target BETWEEN 1 AND 7),
  CONSTRAINT ck_station_events_attempts CHECK (attempts BETWEEN 0 AND 3),
  CONSTRAINT ck_station_events_tries CHECK (
        (try1 IS NULL OR try1 BETWEEN 1 AND 7) AND (try2 IS NULL OR try2 BETWEEN 1 AND 7) AND (try3 IS NULL OR try3 BETWEEN 1 AND 7)
    AND ((try1 IS NOT NULL) = (attempts >= 1)) AND ((try2 IS NOT NULL) = (attempts >= 2)) AND ((try3 IS NOT NULL) = (attempts >= 3))),
  CONSTRAINT ck_station_events_dates CHECK (expires_at > opened_at),
  -- Etats coherents : ouvert (rien de ferme, aucun effet), reussi (la cible a ete trouvee, effet de reussite), rate (effet d'echec ;
  -- « essais epuises » exige 3 essais). Une base alteree hors procedure est refusee des l'ecriture.
  -- ATTENTION : un CHECK dont le resultat est NULL (inconnu) est ACCEPTE par MariaDB. Toutes les comparaisons des colonnes
  -- qui peuvent etre NULL utilisent donc <=> (egalite sure vis-a-vis de NULL) : chaque terme vaut 0 ou 1, jamais NULL.
  CONSTRAINT ck_station_events_state CHECK (
       (status = 'open' AND is_open <=> 1 AND closed_at IS NULL AND outcome IS NULL AND effect IS NULL AND effect_applied_at IS NULL)
    OR (status = 'succeeded' AND is_open IS NULL AND closed_at IS NOT NULL AND outcome <=> 'success' AND effect <=> 'success'
        AND attempts >= 1 AND (CASE attempts WHEN 1 THEN try1 WHEN 2 THEN try2 ELSE try3 END) <=> target)
    OR (status = 'failed' AND is_open IS NULL AND closed_at IS NOT NULL AND effect <=> 'failure'
        AND ((outcome <=> 'timeout') OR (outcome <=> 'attempts' AND attempts = 3)))),
  CONSTRAINT ck_station_events_applied CHECK (effect_applied_at IS NULL OR effect IS NOT NULL),
  CONSTRAINT fk_station_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN (apres grants/015_instability_revoke.sql) :
--   DROP TABLE station_events;
--   DELETE FROM schema_migrations WHERE version = '015_instability';
-- Aucun autre objet n'est touche : les motifs « calibration » et « event_bonus » du registre sont une liste blanche PHP
-- (App\Game\Ledger::REASONS), sans colonne a modifier. Les ecritures du registre deja faites avec ces motifs restent valides
-- (le registre est en ajout seul) : le retour arriere du CODE ne les efface pas.
