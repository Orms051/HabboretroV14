-- Migration : table `online_players` — présence réelle des joueurs connectés.
--
-- Contexte : étape 2 du chantier « joueurs en ligne ». Kepler écrit en temps réel
--   la liste des connectés ; PHP la lit (bouton admin « En ligne », page Communauté,
--   compteur de l'accueil). Source UNIQUE et fiable, à la place de l'heuristique non
--   fiable sur users.last_online (écrit seulement au login et à la déconnexion).
--
-- Colonnes :
--   * instance_id : identifiant STABLE de l'instance Kepler (config `instance.id`,
--     1-32 car.). Isole les présences lorsque plusieurs instances partagent la base.
--   * user_id     : = users.id (int(11)).
--   * since       : unix — heure de connexion (préservée par le heartbeat).
--   * updated_at  : unix — dernier heartbeat (filtre anti-fantôme now-180 à la lecture).
--
-- Cycle d'écriture (Kepler) : INSERT au login, DELETE à la déconnexion, UPSERT de
--   réconciliation toutes les 60 s, purge ciblée (WHERE instance_id=?) au démarrage.
--
-- Additive : ne touche à AUCUNE table existante. Idempotente (CREATE TABLE IF NOT
--   EXISTS) -> réexécutable sans effet. Compatible MariaDB 11.x (prod) et MySQL 8.x.
-- NE PAS exécuter automatiquement : à lancer UNE SEULE FOIS via phpMyAdmin après validation.

CREATE TABLE IF NOT EXISTS online_players (
  instance_id VARCHAR(32) NOT NULL,          -- identifiant d'instance (config instance.id)
  user_id     INT         NOT NULL,          -- = users.id
  since       BIGINT      NOT NULL,          -- unix : connexion
  updated_at  BIGINT      NOT NULL,          -- unix : dernier heartbeat
  PRIMARY KEY (instance_id, user_id),        -- isolation multi-instance + unicité joueur par instance
  KEY k_updated (updated_at)                 -- sert le filtre de lecture (updated_at >= now-180)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- =====================================================================
-- VÉRIFICATION (optionnelle, lecture seule) :
--   SHOW CREATE TABLE online_players;
--   SHOW KEYS FROM online_players;
--
-- ROLLBACK (table isolée, aucune donnée de jeu à l'intérieur) :
--   DROP TABLE IF EXISTS online_players;
-- =====================================================================
