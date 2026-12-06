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
