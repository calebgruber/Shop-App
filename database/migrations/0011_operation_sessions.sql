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
