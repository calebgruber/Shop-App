-- Requires 0003 inventory tracking/stock migration.
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE project_assets ADD COLUMN quantity INT UNSIGNED NOT NULL DEFAULT 1', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'project_assets' AND column_name = 'quantity');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE project_assets ADD COLUMN prepared_quantity INT UNSIGNED NOT NULL DEFAULT 0', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'project_assets' AND column_name = 'prepared_quantity');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE project_assets ADD COLUMN picked_quantity INT UNSIGNED NOT NULL DEFAULT 0', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'project_assets' AND column_name = 'picked_quantity');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE project_assets ADD COLUMN returned_quantity INT UNSIGNED NOT NULL DEFAULT 0', 'DO 0') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'project_assets' AND column_name = 'returned_quantity');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

CREATE TABLE IF NOT EXISTS project_orders (
  project_id INT UNSIGNED NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 0,
  latest_revision_id INT UNSIGNED NULL,
  barcode VARCHAR(190) NOT NULL,
  PRIMARY KEY (project_id),
  UNIQUE KEY uq_order_barcode (barcode),
  CONSTRAINT fk_order_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_order_lines (
  project_id INT UNSIGNED NOT NULL,
  asset_type_id INT UNSIGNED NOT NULL,
  required_quantity INT UNSIGNED NOT NULL DEFAULT 0,
  spare_quantity INT UNSIGNED NOT NULL DEFAULT 0,
  rental_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  notes TEXT NULL,
  PRIMARY KEY (project_id, asset_type_id),
  CONSTRAINT fk_order_line_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
  CONSTRAINT fk_order_line_type FOREIGN KEY (asset_type_id) REFERENCES asset_types(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_order_revisions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  project_id INT UNSIGNED NOT NULL,
  revision_number INT UNSIGNED NOT NULL,
  snapshot_json LONGTEXT NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_order_revision (project_id, revision_number),
  CONSTRAINT fk_order_revision_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
  CONSTRAINT fk_order_revision_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_asset_operations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  project_id INT UNSIGNED NOT NULL,
  asset_id INT UNSIGNED NOT NULL,
  operation ENUM('prep','pick','return') NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  request_key VARCHAR(64) NOT NULL,
  receipt_json LONGTEXT NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_order_operation_request (project_id, request_key),
  KEY idx_order_operation_asset (asset_id, project_id),
  CONSTRAINT fk_order_operation_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
  CONSTRAINT fk_order_operation_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE RESTRICT,
  CONSTRAINT fk_order_operation_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reserve existing show identities without conflicting with existing item identifiers.
INSERT INTO project_orders (project_id,barcode)
SELECT p.id, IF(
  EXISTS(SELECT 1 FROM asset_barcodes b WHERE b.value=CONCAT('SHOW-',p.id))
  OR EXISTS(SELECT 1 FROM assets a WHERE a.tag=CONCAT('SHOW-',p.id) OR a.serial=CONCAT('SHOW-',p.id))
  OR EXISTS(SELECT 1 FROM project_orders old_order WHERE old_order.barcode=CONCAT('SHOW-',p.id)),
  CONCAT('SHOW-',p.id,'-',REPLACE(UUID(),'-','')), CONCAT('SHOW-',p.id))
FROM projects p WHERE NOT EXISTS(SELECT 1 FROM project_orders o WHERE o.project_id=p.id);
