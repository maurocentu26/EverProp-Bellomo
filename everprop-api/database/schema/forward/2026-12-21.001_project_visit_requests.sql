-- EVP-326: requests can target a project or a property. Legacy rows keep their original target.
-- Preserve the project on the scheduled visit so the agenda shows the correct destination.
SET SESSION lock_wait_timeout = 10;
SET @sql = IF(NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='visit_requests' AND COLUMN_NAME='project_id'
),
 'ALTER TABLE visit_requests
    MODIFY COLUMN property_id BIGINT UNSIGNED NULL,
    ADD COLUMN project_id BIGINT UNSIGNED NULL AFTER property_id,
    ADD CONSTRAINT fk_visit_requests_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects (tenant_id, id),
    ADD CONSTRAINT ck_visit_requests_target CHECK ((property_id IS NULL) <> (project_id IS NULL))',
 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='visits' AND COLUMN_NAME='project_id'
),
 'ALTER TABLE visits
    ADD COLUMN project_id BIGINT UNSIGNED NULL AFTER property_id,
    ADD CONSTRAINT fk_visits_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects (tenant_id, id)',
 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO schema_versions (version, description)
VALUES ('2026-12-21.001', 'Project-scoped visit requests and scheduled visits');
