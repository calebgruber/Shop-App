-- Retain legacy client records and associations; copy their names once only.
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE projects ADD COLUMN contact_name VARCHAR(190) NULL AFTER client_id', 'DO 0') FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='projects' AND column_name='contact_name');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;
UPDATE projects p JOIN clients c ON c.id=p.client_id SET p.contact_name=c.name WHERE p.contact_name IS NULL;
