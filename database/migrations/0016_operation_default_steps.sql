-- New shows default to Pick → Return → QC. Shows that already have scans keep the
-- original five-step workflow so in-progress operations are not interrupted.
INSERT IGNORE INTO project_operation_workflows (project_id, steps_json)
SELECT DISTINCT o.project_id, '["prep","pick","dispatch","return","qc"]'
FROM project_asset_operations o;
