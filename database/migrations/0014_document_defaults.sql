-- Default document template per document kind/action. Requires migration 0005.
-- template_key is either 'builtin:<kind>' or a document_templates id of the same kind;
-- missing or mismatched rows fall back to the built-in template at runtime.
CREATE TABLE IF NOT EXISTS document_template_defaults (
  kind VARCHAR(40) NOT NULL,
  template_key VARCHAR(40) NOT NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
