-- Inventory foundation. Additive and safe to re-run on MySQL / MariaDB.
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE asset_categories ADD COLUMN parent_id INT UNSIGNED NULL, ADD KEY idx_ac_parent (parent_id), ADD CONSTRAINT fk_ac_parent FOREIGN KEY (parent_id) REFERENCES asset_categories(id) ON DELETE RESTRICT', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'asset_categories' AND column_name = 'parent_id');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE asset_categories ADD COLUMN short_name VARCHAR(30) NULL', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'asset_categories' AND column_name = 'short_name');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE asset_types ADD COLUMN tracking_mode ENUM(''serial'',''bulk'',''untracked'') NOT NULL DEFAULT ''serial''', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'asset_types' AND column_name = 'tracking_mode');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE assets ADD COLUMN quantity INT UNSIGNED NOT NULL DEFAULT 1', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'assets' AND column_name = 'quantity');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

CREATE TABLE IF NOT EXISTS asset_type_components (
  type_id INT UNSIGNED NOT NULL,
  component_type_id INT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (type_id, component_type_id),
  CONSTRAINT fk_atc_type FOREIGN KEY (type_id) REFERENCES asset_types(id) ON DELETE CASCADE,
  CONSTRAINT fk_atc_component FOREIGN KEY (component_type_id) REFERENCES asset_types(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Product-based package contents supplement (not replace) existing tagged assets.
CREATE TABLE IF NOT EXISTS asset_group_products (
  group_id INT UNSIGNED NOT NULL,
  asset_type_id INT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (group_id, asset_type_id),
  CONSTRAINT fk_agp_group FOREIGN KEY (group_id) REFERENCES asset_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_agp_type FOREIGN KEY (asset_type_id) REFERENCES asset_types(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
