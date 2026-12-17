-- 013 : compte de secours du HQ (DEC-055, B13) et alertes du HQ envoyees par le cron du jeu.
-- Le compte de secours est un deuxieme approbateur pour la classe C quand le fondateur est seul. Il n'est JAMAIS un acces
-- permanent : desactive en permanence, ouvert uniquement par la commande SSH (hq/cli_hq_breakglass.php), 5 a 120 min,
-- referme seul. Chaque ouverture consomme le scelle (sealed -> open -> used) ; une rotation est necessaire avant la suivante.
-- Aucune ligne n'est creee ici : la ligne unique de hq_breakglass et le compte sont crees par la commande `create`.
-- Descriptions et noms en ASCII pur (les accents sont retablis a l'affichage par Hq\Labels).

-- Ligne unique (id = 1). seal_mac : HMAC de l'etat, cle derivee de HQ_AUDIT_KEY (cle separee de celle du journal) ;
-- toute modification hors procedure est detectee et bloque l'ouverture. Les contraintes CHECK sont une defense en
-- profondeur : meme un code HQ compromis ne peut pas ouvrir plus de 120 minutes ni laisser un etat incoherent.
CREATE TABLE hq_breakglass (
  id          TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  staff_id    BIGINT UNSIGNED NOT NULL,
  state       ENUM('sealed','open','used') NOT NULL,
  generation  INT UNSIGNED NOT NULL,
  sealed_at   DATETIME NOT NULL,
  opened_at   DATETIME NULL,
  expires_at  DATETIME NULL,
  closed_at   DATETIME NULL,
  open_reason VARCHAR(255) NULL,
  close_cause ENUM('manual','expired') NULL,
  seal_mac    CHAR(64) NOT NULL,
  CONSTRAINT ck_hq_bg_single CHECK (id = 1),
  CONSTRAINT ck_hq_bg_generation CHECK (generation >= 1),
  CONSTRAINT ck_hq_bg_sealed CHECK (state <> 'sealed' OR (opened_at IS NULL AND expires_at IS NULL AND closed_at IS NULL
                                                         AND open_reason IS NULL AND close_cause IS NULL)),
  CONSTRAINT ck_hq_bg_open CHECK (state <> 'open' OR (opened_at IS NOT NULL AND expires_at IS NOT NULL AND closed_at IS NULL
                                                     AND close_cause IS NULL AND open_reason IS NOT NULL
                                                     AND TIMESTAMPDIFF(MINUTE, opened_at, expires_at) BETWEEN 5 AND 120)),
  CONSTRAINT ck_hq_bg_used CHECK (state <> 'used' OR (opened_at IS NOT NULL AND closed_at IS NOT NULL AND close_cause IS NOT NULL)),
  CONSTRAINT fk_hq_bg_staff FOREIGN KEY (staff_id) REFERENCES hq_staff(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Alertes : le HQ les depose (il ne peut ni les modifier ni les supprimer, ni choisir leur etat d'envoi) ;
-- le cron du jeu les met en file d'envoi par e-mail et ne modifie que mail_state et mailed_at.
-- Pas de cle etrangere vers hq_staff (comme le journal d'audit : une alerte ne disparait jamais avec un compte).
-- Message sur une seule ligne (aucun retour chariot : pas d'injection d'en-tete possible meme par erreur).
CREATE TABLE hq_alerts (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  level      ENUM('critical','warning','info') NOT NULL,
  kind       VARCHAR(40) NOT NULL,
  message    VARCHAR(500) NOT NULL,
  staff_id   BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  mail_state ENUM('pending','queued','skipped') NOT NULL DEFAULT 'pending',
  mailed_at  DATETIME NULL,
  INDEX idx_hq_alerts_mail (mail_state, id),
  INDEX idx_hq_alerts_created (created_at),
  CONSTRAINT ck_hq_alerts_kind CHECK (kind REGEXP '^[a-z][a-z_]{0,39}$'),
  CONSTRAINT ck_hq_alerts_msg CHECK (CHAR_LENGTH(message) BETWEEN 1 AND 500 AND INSTR(message, CHAR(10)) = 0 AND INSTR(message, CHAR(13)) = 0),
  CONSTRAINT ck_hq_alerts_mailed CHECK (mail_state = 'pending' OR mailed_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grade de secours : poids 90 (au-dessus de l'administrateur, au-dessous du fondateur, qui reste intouchable).
-- Il n'est jamais attribuable depuis le HQ (garde dans le code : StaffRepo, Invitations, RoleChanges).
INSERT INTO hq_roles (slug, name, weight) VALUES ('emergency', 'Secours', 90);

-- Lecture et APPROBATIONS seulement : aucune demande, invitation, desactivation ni reinitialisation demandee.
INSERT INTO hq_role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM hq_roles r JOIN hq_permissions p ON p.slug IN (
  'hq.dashboard.view', 'hq.audit.view', 'hq.audit.verify',
  'hq.staff.view', 'hq.staff.role.approve', 'hq.staff.reset.approve',
  'hq.economy.view', 'hq.economy.adjust.approve',
  'hq.station.fault.view', 'hq.station.fault.approve'
) WHERE r.slug = 'emergency';

-- DOWN (uniquement si la commande `create` n'a jamais ete lancee : SELECT COUNT(*) FROM hq_staff s JOIN hq_roles r
--        ON r.id = s.role_id WHERE r.slug = 'emergency' doit donner 0 ; sinon, voir docs/COMPTE-DE-SECOURS.md) :
--   DROP TABLE hq_alerts; DROP TABLE hq_breakglass;
--   DELETE FROM hq_roles WHERE slug = 'emergency';   (ses lignes de hq_role_permissions partent en cascade)
--   DELETE FROM schema_migrations WHERE version = '013_hq_breakglass';
