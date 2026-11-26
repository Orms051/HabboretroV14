-- Migration : colonne `source` pour distinguer les badges attribués automatiquement
-- par le statut VIP ('vip') des badges attribués manuellement ('manual').
--
-- Contexte : le gestionnaire HC/HC Gold/VIP rend les CODES de badge configurables.
--   * HC classique / HC Gold : runtime côté Kepler (jamais stockés) -> AUCUN impact ici.
--   * VIP : badge persistant dans users_badges -> besoin de connaître son origine pour
--     qu'une révocation VIP ne supprime JAMAIS un badge obtenu manuellement.
--
-- Effet sur l'existant :
--   * Toutes les lignes actuelles deviennent 'manual' (origine inconnue = protégée).
--     -> l'éventuel badge 'VIP' orphelin reste manuel et intact.
--   * Les futurs inserts manuels (badge_add, badge_all, :givebadge) restent 'manual' (défaut).
--   * Seul le statut VIP pose des lignes 'vip'.
--
-- Compatible MySQL 8.x (local) et MariaDB 11.x (prod). À jouer UNE SEULE FOIS.
-- NE PAS exécuter automatiquement : à lancer via phpMyAdmin après validation.

ALTER TABLE users_badges
  ADD COLUMN source VARCHAR(16) NOT NULL DEFAULT 'manual';

-- Clé unique (user_id, badge) : empêche tout doublon et rend les grants VIP atomiques
-- via ON DUPLICATE KEY UPDATE. Vérifié : 0 doublon actuel -> ajout sûr.
ALTER TABLE users_badges
  ADD UNIQUE KEY uq_user_badge (user_id, badge);

-- =====================================================================
-- VÉRIFICATION (optionnelle, lecture seule) :
--   SELECT source, COUNT(*) FROM users_badges GROUP BY source;
--   SHOW KEYS FROM users_badges;
--
-- ROLLBACK (coordonné — ne JAMAIS convertir 'vip' -> 'manual' en aveugle) :
--   -- 1) Sauvegarde de l'origine avant tout abandon total :
--   --    CREATE TABLE users_badges_vip_backup AS
--   --      SELECT user_id, badge FROM users_badges WHERE source = 'vip';
--   -- 2) Puis seulement :
--   --    ALTER TABLE users_badges DROP INDEX uq_user_badge;
--   --    ALTER TABLE users_badges DROP COLUMN source;
--   (Laisser la colonne en place suffit à revenir au comportement antérieur :
--    l'ancien code l'ignore et l'origine reste préservée.)
-- =====================================================================
