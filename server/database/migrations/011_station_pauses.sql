-- 011 : periodes de veille de l'extracteur (DEC-087). Un extracteur lance dont le stock est plein ne consomme rien.
-- Les periodes sont ENREGISTREES : l'historique reste une donnee, donc le modele d'energie reste une fonction pure.
-- Ecrite par le jeu seul. Supprimee avec le joueur (ON DELETE CASCADE) : aucune trace a nettoyer a la main.

CREATE TABLE station_pauses (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      BIGINT UNSIGNED NOT NULL,
  paused_from  DATETIME NOT NULL,
  paused_until DATETIME NULL,
  INDEX idx_pauses_user (user_id, paused_until),
  CONSTRAINT fk_pauses_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DOWN : DROP TABLE station_pauses;
