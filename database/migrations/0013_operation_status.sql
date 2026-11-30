-- Optional automatic show status changes driven by operations (prep/pick/dispatch/return/qc).
-- A missing rule means "no change". Safe to re-run.
CREATE TABLE IF NOT EXISTS project_operation_status_rules (
    operation ENUM('prep','pick','dispatch','return','qc') NOT NULL,
    trigger_event ENUM('start','finish') NOT NULL,
    status_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (operation, trigger_event),
    CONSTRAINT fk_operation_status_rule_status FOREIGN KEY (status_id) REFERENCES project_statuses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed defaults only when matching, non-cancelled statuses exist; existing rules are never replaced.
INSERT IGNORE INTO project_operation_status_rules (operation, trigger_event, status_id)
SELECT 'prep', 'start', id FROM project_statuses
 WHERE name IN ('Prepping', 'Prepped', 'In prep') AND is_cancelled = 0 ORDER BY sort_order, id LIMIT 1;
INSERT IGNORE INTO project_operation_status_rules (operation, trigger_event, status_id)
SELECT 'dispatch', 'start', id FROM project_statuses
 WHERE name IN ('Dispatched', 'Out') AND is_cancelled = 0 ORDER BY sort_order, id LIMIT 1;
INSERT IGNORE INTO project_operation_status_rules (operation, trigger_event, status_id)
SELECT 'return', 'finish', id FROM project_statuses
 WHERE name IN ('Returned', 'Back') AND is_cancelled = 0 ORDER BY sort_order, id LIMIT 1;
