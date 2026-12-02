-- Optional per-product barcode symbology; NULL keeps the organisation default (assets.barcode_format).
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE asset_types ADD COLUMN barcode_type VARCHAR(30) NULL AFTER custom_fields', 'DO 0') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='asset_types' AND column_name='barcode_type');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
