-- ---------------------------------------------------------------------------
-- RMS schema (MySQL 5.7+/8.0, MariaDB 10.3+). Run by the web installer, or
-- import manually through phpMyAdmin on cPanel.
-- ---------------------------------------------------------------------------
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ===== Core / Admin ========================================================

CREATE TABLE IF NOT EXISTS roles (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name          VARCHAR(100) NOT NULL,
  description   VARCHAR(255) NULL,
  color         VARCHAR(7)   NOT NULL DEFAULT '#066fd1',
  permissions   TEXT         NULL COMMENT 'JSON array of permission keys, "*" = everything',
  is_system     TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order    INT          NOT NULL DEFAULT 0,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  first_name           VARCHAR(100) NOT NULL,
  last_name            VARCHAR(100) NOT NULL DEFAULT '',
  email                VARCHAR(190) NOT NULL,
  username             VARCHAR(50)  NULL,
  password_hash        VARCHAR(255) NOT NULL,
  passkey_handle       CHAR(32)     NULL,
  role_id              INT UNSIGNED NULL,
  phone                VARCHAR(50)  NULL,
  job_title            VARCHAR(120) NULL,
  color                VARCHAR(7)   NULL,
  bio                  TEXT         NULL,
  emergency_contact    VARCHAR(255) NULL,
  theme                VARCHAR(10)  NOT NULL DEFAULT 'auto',
  is_active            TINYINT(1)   NOT NULL DEFAULT 1,
  must_change_password TINYINT(1)   NOT NULL DEFAULT 0,
  last_login_at        DATETIME     NULL,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at           DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_username (username),
  KEY idx_users_role (role_id),
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_passkeys (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id        INT UNSIGNED NOT NULL,
  name           VARCHAR(100) NOT NULL,
  credential_id  VARCHAR(400) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'base64url',
  public_key     TEXT         NOT NULL COMMENT 'PEM (SPKI)',
  sign_count     INT UNSIGNED NOT NULL DEFAULT 0,
  transports     VARCHAR(100) NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at   DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_passkey_credential (credential_id),
  KEY idx_passkey_user (user_id),
  CONSTRAINT fk_passkey_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip          VARCHAR(45)  NOT NULL,
  email       VARCHAR(190) NULL,
  success     TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_login_ip (ip, created_at),
  KEY idx_login_email (email, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  `key`       VARCHAR(100) NOT NULL,
  `value`     MEDIUMTEXT   NULL,
  updated_at  DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id      INT UNSIGNED NULL,
  action       VARCHAR(60)  NOT NULL,
  entity_type  VARCHAR(60)  NULL,
  entity_id    INT UNSIGNED NULL,
  details      TEXT         NULL,
  ip           VARCHAR(45)  NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_entity (entity_type, entity_id),
  KEY idx_audit_user (user_id),
  KEY idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS files (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  entity_type    VARCHAR(60)  NOT NULL,
  entity_id      INT UNSIGNED NOT NULL,
  original_name  VARCHAR(255) NOT NULL,
  stored_name    VARCHAR(100) NOT NULL,
  mime           VARCHAR(120) NOT NULL,
  size           INT UNSIGNED NOT NULL,
  uploaded_by    INT UNSIGNED NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_files_stored (stored_name),
  KEY idx_files_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Projects module =====================================================

CREATE TABLE IF NOT EXISTS clients (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(190) NOT NULL,
  contact     VARCHAR(190) NULL,
  email       VARCHAR(190) NULL,
  phone       VARCHAR(50)  NULL,
  website     VARCHAR(255) NULL,
  address     TEXT         NULL,
  notes       TEXT         NULL,
  archived    TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_clients_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS locations (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(190) NOT NULL,
  parent_id   INT UNSIGNED NULL,
  client_id   INT UNSIGNED NULL,
  address     TEXT         NULL,
  phone       VARCHAR(50)  NULL,
  notes       TEXT         NULL,
  archived    TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_locations_parent (parent_id),
  CONSTRAINT fk_locations_parent FOREIGN KEY (parent_id) REFERENCES locations (id) ON DELETE SET NULL,
  CONSTRAINT fk_locations_client FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_types (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name          VARCHAR(120) NOT NULL,
  color         VARCHAR(7)   NOT NULL DEFAULT '#066fd1',
  uses_assets   TINYINT(1)   NOT NULL DEFAULT 1,
  uses_finance  TINYINT(1)   NOT NULL DEFAULT 1,
  uses_files    TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order    INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_statuses (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name             VARCHAR(120) NOT NULL,
  description      VARCHAR(255) NULL,
  color            VARCHAR(7)   NOT NULL DEFAULT '#066fd1',
  assets_released  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Assets on projects in this status are free for other projects',
  is_cancelled     TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order       INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS projects (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name            VARCHAR(190) NOT NULL,
  parent_id       INT UNSIGNED NULL,
  client_id       INT UNSIGNED NULL,
  contact_name    VARCHAR(190) NULL,
  location_id     INT UNSIGNED NULL,
  manager_id      INT UNSIGNED NULL,
  type_id         INT UNSIGNED NULL,
  status_id       INT UNSIGNED NULL,
  description     TEXT         NULL,
  start_at        DATETIME     NULL,
  end_at          DATETIME     NULL,
  deliver_at      DATETIME     NULL,
  return_at       DATETIME     NULL,
  invoice_notes   TEXT         NULL,
  delivery_notes  TEXT         NULL,
  archived        TINYINT(1)   NOT NULL DEFAULT 0,
  created_by      INT UNSIGNED NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at      DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_projects_dates (start_at, end_at),
  KEY idx_projects_status (status_id),
  CONSTRAINT fk_projects_parent   FOREIGN KEY (parent_id)   REFERENCES projects (id)         ON DELETE SET NULL,
  CONSTRAINT fk_projects_client   FOREIGN KEY (client_id)   REFERENCES clients (id)          ON DELETE SET NULL,
  CONSTRAINT fk_projects_location FOREIGN KEY (location_id) REFERENCES locations (id)        ON DELETE SET NULL,
  CONSTRAINT fk_projects_manager  FOREIGN KEY (manager_id)  REFERENCES users (id)            ON DELETE SET NULL,
  CONSTRAINT fk_projects_type     FOREIGN KEY (type_id)     REFERENCES project_types (id)    ON DELETE SET NULL,
  CONSTRAINT fk_projects_status   FOREIGN KEY (status_id)   REFERENCES project_statuses (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_dates (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  project_id  INT UNSIGNED NOT NULL,
  label       VARCHAR(100) NOT NULL,
  start_at    DATETIME     NOT NULL,
  end_at      DATETIME     NOT NULL,
  notes       VARCHAR(500) NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_project_dates_range (start_at, end_at),
  KEY idx_project_dates_project (project_id, start_at),
  CONSTRAINT fk_project_dates_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_notes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  project_id  INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NULL,
  title       VARCHAR(190) NOT NULL,
  body        TEXT         NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_pnotes_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_payments (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  project_id   INT UNSIGNED NOT NULL,
  type         ENUM('received','sale','subhire','staff') NOT NULL,
  description  VARCHAR(255) NOT NULL,
  supplier     VARCHAR(190) NULL,
  quantity     INT          NOT NULL DEFAULT 1,
  amount       DECIMAL(12,2) NOT NULL DEFAULT 0,
  paid_on      DATE         NULL,
  comment      VARCHAR(255) NULL,
  created_by   INT UNSIGNED NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_ppay_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Assets module =======================================================

CREATE TABLE IF NOT EXISTS asset_categories (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(120) NOT NULL,
  parent_id   INT UNSIGNED NULL,
  short_name  VARCHAR(30) NULL,
  tag         VARCHAR(30) NULL,
  icon        VARCHAR(60)  NOT NULL DEFAULT 'box',
  color       VARCHAR(7)   NOT NULL DEFAULT '#2fb344',
  sort_order  INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_ac_parent (parent_id),
  CONSTRAINT fk_ac_parent FOREIGN KEY (parent_id) REFERENCES asset_categories(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS manufacturers (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name      VARCHAR(190) NOT NULL,
  website   VARCHAR(255) NULL,
  notes     TEXT         NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_types (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name             VARCHAR(190) NOT NULL,
  tag              VARCHAR(30) NULL,
  category_id      INT UNSIGNED NULL,
  manufacturer_id  INT UNSIGNED NULL,
  description      TEXT         NULL,
  tracking_mode    ENUM('serial','bulk','untracked') NOT NULL DEFAULT 'serial',
  product_link     VARCHAR(255) NULL,
  day_rate         DECIMAL(12,2) NOT NULL DEFAULT 0,
  week_rate        DECIMAL(12,2) NOT NULL DEFAULT 0,
  value            DECIMAL(12,2) NOT NULL DEFAULT 0,
  mass_kg          DECIMAL(10,3) NOT NULL DEFAULT 0,
  custom_fields    TEXT         NULL COMMENT 'JSON array of field labels each asset can fill in',
  barcode_type     VARCHAR(30)  NULL COMMENT 'Generated stock barcode symbology; NULL = organisation default',
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_atypes_cat FOREIGN KEY (category_id)     REFERENCES asset_categories (id) ON DELETE SET NULL,
  CONSTRAINT fk_atypes_man FOREIGN KEY (manufacturer_id) REFERENCES manufacturers (id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assets (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_type_id        INT UNSIGNED NOT NULL,
  tag                  VARCHAR(60)  NOT NULL,
  quantity             INT UNSIGNED NOT NULL DEFAULT 1,
  serial               VARCHAR(120) NULL,
  notes                TEXT         NULL,
  storage_location_id  INT UNSIGNED NULL,
  day_rate             DECIMAL(12,2) NULL COMMENT 'NULL = use asset type value',
  week_rate            DECIMAL(12,2) NULL,
  value                DECIMAL(12,2) NULL,
  mass_kg              DECIMAL(10,3) NULL,
  custom_values        TEXT         NULL COMMENT 'JSON object label => value',
  linked_asset_id      INT UNSIGNED NULL,
  archived             TINYINT(1)   NOT NULL DEFAULT 0,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at           DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_assets_tag (tag),
  KEY idx_assets_type (asset_type_id),
  CONSTRAINT fk_assets_type     FOREIGN KEY (asset_type_id)       REFERENCES asset_types (id) ON DELETE RESTRICT,
  CONSTRAINT fk_assets_location FOREIGN KEY (storage_location_id) REFERENCES locations (id)   ON DELETE SET NULL,
  CONSTRAINT fk_assets_linked   FOREIGN KEY (linked_asset_id)     REFERENCES assets (id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_groups (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name         VARCHAR(120) NOT NULL,
  description  VARCHAR(255) NULL,
  color        VARCHAR(7)   NOT NULL DEFAULT '#2fb344',
  created_by   INT UNSIGNED NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_group_items (
  group_id  INT UNSIGNED NOT NULL,
  asset_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (group_id, asset_id),
  CONSTRAINT fk_agi_group FOREIGN KEY (group_id) REFERENCES asset_groups (id) ON DELETE CASCADE,
  CONSTRAINT fk_agi_asset FOREIGN KEY (asset_id) REFERENCES assets (id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_barcodes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  value       VARCHAR(190) NOT NULL,
  type        VARCHAR(30)  NOT NULL DEFAULT 'CODE_128',
  asset_id    INT UNSIGNED NULL,
  location_id INT UNSIGNED NULL,
  notes       VARCHAR(255) NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_barcode_value (value),
  UNIQUE KEY uq_barcode_asset_value_type (asset_id, value, type),
  CONSTRAINT fk_bc_asset    FOREIGN KEY (asset_id)    REFERENCES assets (id)    ON DELETE CASCADE,
  CONSTRAINT fk_bc_location FOREIGN KEY (location_id) REFERENCES locations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assignment_statuses (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(120) NOT NULL,
  color       VARCHAR(7)   NOT NULL DEFAULT '#2fb344',
  sort_order  INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_assets (
  id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  project_id            INT UNSIGNED NOT NULL,
  asset_id              INT UNSIGNED NOT NULL,
  quantity              INT UNSIGNED NOT NULL DEFAULT 1,
  prepared_quantity     INT UNSIGNED NOT NULL DEFAULT 0,
  picked_quantity       INT UNSIGNED NOT NULL DEFAULT 0,
  returned_quantity     INT UNSIGNED NOT NULL DEFAULT 0,
  dispatched_quantity   INT UNSIGNED NOT NULL DEFAULT 0,
  qc_quantity           INT UNSIGNED NOT NULL DEFAULT 0,
  assignment_status_id  INT UNSIGNED NULL,
  custom_price          DECIMAL(12,2) NULL,
  discount_pct          DECIMAL(5,2) NOT NULL DEFAULT 0,
  comment               VARCHAR(255) NULL,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pa (project_id, asset_id),
  KEY idx_pa_asset (asset_id),
  CONSTRAINT fk_pa_project FOREIGN KEY (project_id)           REFERENCES projects (id)            ON DELETE CASCADE,
  CONSTRAINT fk_pa_asset   FOREIGN KEY (asset_id)             REFERENCES assets (id)              ON DELETE CASCADE,
  CONSTRAINT fk_pa_status  FOREIGN KEY (assignment_status_id) REFERENCES assignment_statuses (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_type_components (
  type_id INT UNSIGNED NOT NULL,
  component_type_id INT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (type_id, component_type_id),
  CONSTRAINT fk_atc_type FOREIGN KEY (type_id) REFERENCES asset_types(id) ON DELETE CASCADE,
  CONSTRAINT fk_atc_component FOREIGN KEY (component_type_id) REFERENCES asset_types(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asset_group_products (
  group_id INT UNSIGNED NOT NULL,
  asset_type_id INT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (group_id, asset_type_id),
  CONSTRAINT fk_agp_group FOREIGN KEY (group_id) REFERENCES asset_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_agp_type FOREIGN KEY (asset_type_id) REFERENCES asset_types(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_orders (
  project_id INT UNSIGNED NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 0,
  latest_revision_id INT UNSIGNED NULL,
  initial_revision_id INT UNSIGNED NULL,
  created_at DATETIME NULL,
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
  operation ENUM('prep','pick','dispatch','return','qc') NOT NULL,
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

CREATE TABLE IF NOT EXISTS custom_reports (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(190) NOT NULL,
  definition_json MEDIUMTEXT NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_custom_reports_owner (created_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_templates (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(190) NOT NULL,
  kind VARCHAR(40) NOT NULL,
  definition_json MEDIUMTEXT NOT NULL,
  version INT UNSIGNED NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_document_templates_kind (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_template_defaults (
  kind VARCHAR(40) NOT NULL,
  template_key VARCHAR(40) NOT NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Maintenance module ==================================================

CREATE TABLE IF NOT EXISTS maintenance_statuses (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(120) NOT NULL,
  color       VARCHAR(7)   NOT NULL DEFAULT '#f76707',
  is_closed   TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order  INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS maintenance_jobs (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  title         VARCHAR(190) NOT NULL,
  description   TEXT         NULL,
  status_id     INT UNSIGNED NULL,
  priority      TINYINT      NOT NULL DEFAULT 5,
  assigned_to   INT UNSIGNED NULL,
  created_by    INT UNSIGNED NULL,
  due_at        DATETIME     NULL,
  block_assets  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Prevent assets being added to projects',
  flag_assets   TINYINT(1)   NOT NULL DEFAULT 1 COMMENT 'Show a warning on assets',
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at    DATETIME     NULL,
  PRIMARY KEY (id),
  CONSTRAINT fk_mj_status   FOREIGN KEY (status_id)   REFERENCES maintenance_statuses (id) ON DELETE SET NULL,
  CONSTRAINT fk_mj_assigned FOREIGN KEY (assigned_to) REFERENCES users (id)                ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS maintenance_job_assets (
  job_id    INT UNSIGNED NOT NULL,
  asset_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (job_id, asset_id),
  CONSTRAINT fk_mja_job   FOREIGN KEY (job_id)   REFERENCES maintenance_jobs (id) ON DELETE CASCADE,
  CONSTRAINT fk_mja_asset FOREIGN KEY (asset_id) REFERENCES assets (id)           ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS maintenance_messages (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id      INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NULL,
  body        TEXT         NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_mm_job FOREIGN KEY (job_id) REFERENCES maintenance_jobs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== People module =======================================================

CREATE TABLE IF NOT EXISTS cms_pages (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  title              VARCHAR(190) NOT NULL,
  icon               VARCHAR(60)  NOT NULL DEFAULT 'file-text',
  body               MEDIUMTEXT   NULL,
  is_visible         TINYINT(1)   NOT NULL DEFAULT 1,
  show_on_dashboard  TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order         INT          NOT NULL DEFAULT 0,
  views              INT UNSIGNED NOT NULL DEFAULT 0,
  created_by         INT UNSIGNED NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_operation_workflows (
    project_id INT UNSIGNED NOT NULL PRIMARY KEY,
    steps_json JSON NOT NULL,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_operation_sessions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id INT UNSIGNED NOT NULL,
    operation ENUM('prep','pick','dispatch','return','qc') NOT NULL,
    request_key VARCHAR(64) NOT NULL,
    receipt_json JSON NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY session_request (project_id,request_key),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_operation_session_scans (
    operation_id INT UNSIGNED NOT NULL PRIMARY KEY,
    session_id INT UNSIGNED NOT NULL,
    FOREIGN KEY (operation_id) REFERENCES project_asset_operations(id) ON DELETE RESTRICT,
    FOREIGN KEY (session_id) REFERENCES project_operation_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_operation_status_rules (
    operation ENUM('prep','pick','dispatch','return','qc') NOT NULL,
    trigger_event ENUM('start','finish') NOT NULL,
    status_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (operation, trigger_event),
    CONSTRAINT fk_operation_status_rule_status FOREIGN KEY (status_id) REFERENCES project_statuses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO project_operation_status_rules (operation, trigger_event, status_id)
SELECT 'prep', 'start', id FROM project_statuses
 WHERE name IN ('Prepping', 'Prepped', 'In prep') AND is_cancelled = 0 ORDER BY sort_order, id LIMIT 1;
INSERT IGNORE INTO project_operation_status_rules (operation, trigger_event, status_id)
SELECT 'dispatch', 'start', id FROM project_statuses
 WHERE name IN ('Dispatched', 'Out') AND is_cancelled = 0 ORDER BY sort_order, id LIMIT 1;
INSERT IGNORE INTO project_operation_status_rules (operation, trigger_event, status_id)
SELECT 'return', 'finish', id FROM project_statuses
 WHERE name IN ('Returned', 'Back') AND is_cancelled = 0 ORDER BY sort_order, id LIMIT 1;

SET FOREIGN_KEY_CHECKS = 1;
