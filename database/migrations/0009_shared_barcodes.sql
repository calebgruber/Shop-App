-- Shared product identifiers can label multiple bulk stock rows. A single
-- asset can also carry the same value in different barcode symbologies.
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE assets ADD INDEX idx_assets_tag (tag)', 'DO 0') FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='assets' AND index_name='idx_assets_tag');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
SET @s = (SELECT IF(COUNT(*)>0, 'ALTER TABLE assets DROP INDEX uq_assets_tag', 'DO 0') FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='assets' AND index_name='uq_assets_tag');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE asset_barcodes ADD INDEX idx_barcode_value (value)', 'DO 0') FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='asset_barcodes' AND index_name='idx_barcode_value');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE asset_barcodes ADD UNIQUE INDEX uq_barcode_asset_value_type (asset_id, value, type)', 'DO 0') FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='asset_barcodes' AND index_name='uq_barcode_asset_value_type');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
SET @s = (SELECT IF(COUNT(*)>0, 'ALTER TABLE asset_barcodes DROP INDEX uq_barcode_value', 'DO 0') FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='asset_barcodes' AND index_name='uq_barcode_value');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
