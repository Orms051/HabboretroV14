-- =====================================================================
-- 2026-11-16_catalogue_drafts.sql  —  Étape 0A (refonte gestion catalogue)
-- ---------------------------------------------------------------------
-- Tables ADDITIVES uniquement. N'ALTÈRENT JAMAIS :
--   catalogue_pages / catalogue_items / catalogue_packages.
-- Aucune clé étrangère vers le LIVE : ces tables peuvent être supprimées
-- sans effet de bord (rollback = DROP, voir ROLLBACK.md).
-- Idempotent : CREATE TABLE IF NOT EXISTS + INSERT IGNORE.
-- Cible : MariaDB 11.8.6 (toutes InnoDB).
-- =====================================================================

-- 1) Brouillons : un seul brouillon « open » par admin, historique illimité
--    de publiés/archivés. Verrou SQL réel via colonne générée + index UNIQUE
--    (les NULL multiples sont autorisés dans un index UNIQUE MariaDB).
CREATE TABLE IF NOT EXISTS cat_drafts (
  id         BIGINT       NOT NULL AUTO_INCREMENT,
  label      VARCHAR(120) NOT NULL,
  author_id  INT          NOT NULL,
  status     ENUM('open','published','archived') NOT NULL DEFAULT 'open',
  created_at DATETIME      NOT NULL DEFAULT current_timestamp(),
  updated_at DATETIME      NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  -- vaut author_id seulement si le brouillon est 'open', sinon NULL :
  open_guard INT AS (IF(status = 'open', author_id, NULL)) PERSISTENT,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_open_per_author (open_guard)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2) Opérations « pages/catégories » d'un brouillon (non appliquées au LIVE).
--    temp_key = catégorie à créer (résolue en vrai id à la publication).
CREATE TABLE IF NOT EXISTS cat_draft_pages (
  id             BIGINT       NOT NULL AUTO_INCREMENT,
  draft_id       BIGINT       NOT NULL,
  ref_id         INT          NULL,          -- id LIVE existant (update/hide/delete)
  temp_key       VARCHAR(40)  NULL,          -- clé temporaire (create)
  op             ENUM('create','update','hide','delete') NOT NULL,
  name           VARCHAR(255) NULL,
  order_id       INT          NULL,
  min_role       INT          NULL,
  is_club_only   TINYINT(1)   NULL,
  index_visible  TINYINT(1)   NULL,
  image_headline VARCHAR(255) NULL,
  body           TEXT         NULL,
  old_json       LONGTEXT     NULL,          -- état LIVE avant (pour diff/retour)
  created_at     DATETIME     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id),
  KEY k_draft (draft_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3) Opérations « articles » d'un brouillon. new_page_id = CSV recalculé
--    (jamais écrasé en aveugle : on gère ajouter/déplacer/retirer).
CREATE TABLE IF NOT EXISTS cat_draft_items (
  id              BIGINT       NOT NULL AUTO_INCREMENT,
  draft_id        BIGINT       NOT NULL,
  item_id         INT          NOT NULL,
  new_page_id     VARCHAR(255) NULL,
  new_order_id    INT          NULL,
  new_price       INT          NULL,
  new_is_hidden   TINYINT(1)   NULL,
  new_name        VARCHAR(255) NULL,
  new_description VARCHAR(255) NULL,
  old_json        LONGTEXT     NULL,
  created_at      DATETIME     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id),
  UNIQUE KEY uniq_item_per_draft (draft_id, item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4) Snapshots (sauvegardes). env distingue STRICTEMENT les sauvegardes
--    réelles LIVE des essais SANDBOX de l'étape 0B (jamais mélangés).
--    payload_json contient pages + items + packages.
CREATE TABLE IF NOT EXISTS cat_snapshots (
  id           BIGINT   NOT NULL AUTO_INCREMENT,
  env          ENUM('live','sandbox') NOT NULL DEFAULT 'live',
  label        VARCHAR(160) NULL,
  author_id    INT      NULL,
  reason       ENUM('auto_before_publish','auto_before_restore','manual') NOT NULL,
  payload_json LONGTEXT NOT NULL,
  created_at   DATETIME NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id),
  KEY k_env (env)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5) Verrou de publication (verrou de ligne InnoDB, libéré à la fin de
--    transaction / déconnexion). Une seule ligne, semée une fois.
CREATE TABLE IF NOT EXISTS cat_locks (
  name      VARCHAR(40) NOT NULL,
  holder_id INT         NULL,
  since     DATETIME    NULL,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO cat_locks (name) VALUES ('catalogue_publish');
