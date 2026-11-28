-- Draft concurrency and immutable manual snapshots are separate.
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE project_orders ADD COLUMN created_at DATETIME NULL, ADD COLUMN initial_revision_id INT UNSIGNED NULL', 'DO 0') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='project_orders' AND column_name='created_at');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
UPDATE project_orders o JOIN (SELECT project_id,MIN(id) AS initial_id,MIN(created_at) AS created_at FROM project_order_revisions GROUP BY project_id) r ON r.project_id=o.project_id SET o.initial_revision_id=r.initial_id,o.created_at=r.created_at WHERE o.initial_revision_id IS NULL;

-- Legacy picks also dispatched stock; QC starts unchecked on legacy returns.
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE project_assets ADD COLUMN dispatched_quantity INT UNSIGNED NOT NULL DEFAULT 0', 'DO 0') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='project_assets' AND column_name='dispatched_quantity');
SET @backfill_dispatch = (@s <> 'DO 0');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
UPDATE project_assets SET dispatched_quantity=picked_quantity WHERE @backfill_dispatch;
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE project_assets ADD COLUMN qc_quantity INT UNSIGNED NOT NULL DEFAULT 0', 'DO 0') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='project_assets' AND column_name='qc_quantity');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
ALTER TABLE project_asset_operations MODIFY operation ENUM('prep','pick','dispatch','return','qc') NOT NULL;

-- Keep legacy directory/wiki permissions and user records; grant operators access.
UPDATE roles SET permissions=JSON_ARRAY_APPEND(permissions,'$','operations.manage')
WHERE JSON_VALID(permissions) AND JSON_CONTAINS(permissions,JSON_QUOTE('projects.assets')) AND NOT JSON_CONTAINS(permissions,JSON_QUOTE('operations.manage'));
UPDATE roles SET permissions=JSON_ARRAY_APPEND(permissions,'$','operations.view')
WHERE JSON_VALID(permissions) AND (JSON_CONTAINS(permissions,JSON_QUOTE('projects.view')) OR JSON_CONTAINS(permissions,JSON_QUOTE('projects.assets')) OR JSON_CONTAINS(permissions,JSON_QUOTE('operations.manage'))) AND NOT JSON_CONTAINS(permissions,JSON_QUOTE('operations.view'));
