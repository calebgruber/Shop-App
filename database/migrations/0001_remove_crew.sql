-- Remove crew management (crew, vacancies, applications, positions and training).
-- Safe to re-run on MySQL 8 and MariaDB.

-- Child tables first so foreign keys never block a drop
DROP TABLE IF EXISTS crew_applications;
DROP TABLE IF EXISTS crew_vacancies;
DROP TABLE IF EXISTS project_crew;
DROP TABLE IF EXISTS training_progress;
DROP TABLE IF EXISTS training_certifications;
DROP TABLE IF EXISTS training_steps;
DROP TABLE IF EXISTS training_modules;
DROP TABLE IF EXISTS user_positions;
DROP TABLE IF EXISTS positions;

-- project_types.uses_crew (MySQL has no DROP COLUMN IF EXISTS)
SET @s = (SELECT IF(COUNT(*) > 0, 'ALTER TABLE project_types DROP COLUMN uses_crew', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'project_types' AND column_name = 'uses_crew');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

-- Strip the removed permission keys from role JSON arrays
UPDATE roles SET permissions = REPLACE(REPLACE(REPLACE(permissions, '"projects.crew",', ''), ',"projects.crew"', ''), '"projects.crew"', '') WHERE permissions LIKE '%"projects.crew"%';
UPDATE roles SET permissions = REPLACE(REPLACE(REPLACE(permissions, '"training.manage",', ''), ',"training.manage"', ''), '"training.manage"', '') WHERE permissions LIKE '%"training.manage"%';

-- Attachments on training modules can no longer be reached
DELETE FROM files WHERE entity_type = 'training';
