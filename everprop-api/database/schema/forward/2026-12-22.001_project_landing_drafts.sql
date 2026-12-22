-- EVP-338: the web module saves a draft without touching what the landing shows, and every publication leaves a
-- version that can be copied back into the draft. Existing rows keep their published content; no draft is created
-- and nothing is published by this script. Safe to replay.
SET SESSION lock_wait_timeout = 10;
SET @sql = IF(NOT EXISTS (
 SELECT 1 FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='project_landing' AND COLUMN_NAME='draft_content'
),
 'ALTER TABLE project_landing ADD COLUMN draft_content JSON NULL, ADD COLUMN draft_updated_at DATETIME(3) NULL, ADD COLUMN draft_updated_by BIGINT UNSIGNED NULL, ADD COLUMN published_version INT UNSIGNED NOT NULL DEFAULT 0, ALGORITHM=INSTANT',
 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
CREATE TABLE IF NOT EXISTS project_landing_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 project_id BIGINT UNSIGNED NOT NULL,
 version_no INT UNSIGNED NOT NULL,
 slug VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NULL,
 is_visible BOOLEAN NOT NULL,
 sort_order INT UNSIGNED NOT NULL,
 content JSON NOT NULL,
 published_by BIGINT UNSIGNED NULL,
 published_at DATETIME(3) NOT NULL,
 UNIQUE KEY uq_plv (tenant_id, project_id, version_no),
 CONSTRAINT fk_plv_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
 CONSTRAINT fk_plv_project FOREIGN KEY (tenant_id, project_id) REFERENCES projects(tenant_id, id)
) ENGINE=InnoDB;
INSERT IGNORE INTO schema_versions (version, description)
VALUES ('2026-12-22.001', 'Project landing drafts and published versions');
