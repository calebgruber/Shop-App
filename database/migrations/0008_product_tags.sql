-- Product/category tags are separate from immutable stock identifiers and short names.
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE asset_categories ADD COLUMN tag VARCHAR(30) NULL AFTER short_name', 'DO 0') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='asset_categories' AND column_name='tag');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE asset_types ADD COLUMN tag VARCHAR(30) NULL AFTER name', 'DO 0') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='asset_types' AND column_name='tag');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
-- ID-based defaults are ASCII-safe for every legacy name, including Unicode.
UPDATE asset_categories SET tag=CONCAT('CAT',id) WHERE tag IS NULL;
UPDATE asset_types SET tag=CONCAT('PRODUCT',id) WHERE tag IS NULL;
