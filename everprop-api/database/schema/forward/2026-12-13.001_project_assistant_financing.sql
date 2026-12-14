-- EVP-261: a project may let the AI assistant inform its financing terms from approved knowledge, and a document
-- without a project may be marked as general financing terms (for every allowed project). Both off by default
-- (EVP-200): the assistant never states a unit's price or availability either way. Safe to replay.
SET SESSION lock_wait_timeout = 10;
SET @sql = IF(NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='projects' AND COLUMN_NAME='assistant_financing_allowed'
),
 'ALTER TABLE projects ADD COLUMN assistant_financing_allowed TINYINT(1) NOT NULL DEFAULT 0, ALGORITHM=INSTANT',
 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql = IF(NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='knowledge_documents' AND COLUMN_NAME='financing_general'
),
 'ALTER TABLE knowledge_documents ADD COLUMN financing_general TINYINT(1) NOT NULL DEFAULT 0, ALGORITHM=INSTANT',
 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
INSERT IGNORE INTO schema_versions (version, description)
VALUES ('2026-12-13.001', 'Per-project assistant financing permission');