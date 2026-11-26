-- Catalogue (gestion) : liste manuelle « mobis à réparer ».
-- Permet de marquer un meuble (par definition_id) qui s'affiche en cube EN JEU
-- alors que son .cct est présent (cause : classe manquante, mauvaise révision…),
-- cas indétectable automatiquement. Additif, aucun impact sur les tables catalogue_*.
CREATE TABLE IF NOT EXISTS cat_repair_flags (
  definition_id INT NOT NULL PRIMARY KEY,
  note          VARCHAR(255) NOT NULL DEFAULT '',
  created_by    INT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
