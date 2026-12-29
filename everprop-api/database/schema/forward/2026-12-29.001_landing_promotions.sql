-- EVP-360: up to three vertical videos (reels) for the promotion pop-up of the landing. Each one points at an approved
-- project video (project_landing_assets), which already carries the project and the public R2 URL. Safe to replay.
SET SESSION lock_wait_timeout = 10;
CREATE TABLE IF NOT EXISTS landing_promotions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 asset_id BIGINT UNSIGNED NOT NULL,
 position TINYINT UNSIGNED NOT NULL,
 is_active BOOLEAN NOT NULL DEFAULT TRUE,
 updated_at DATETIME(3) NOT NULL,
 UNIQUE KEY uq_landing_promotions_position (tenant_id, position),
 UNIQUE KEY uq_landing_promotions_asset (tenant_id, asset_id),
 CONSTRAINT ck_landing_promotions_position CHECK (position BETWEEN 1 AND 3),
 CONSTRAINT fk_landing_promotions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
 CONSTRAINT fk_landing_promotions_asset FOREIGN KEY (tenant_id, asset_id) REFERENCES project_landing_assets(tenant_id, id)
) ENGINE=InnoDB;
INSERT IGNORE INTO schema_versions (version, description)
VALUES ('2026-12-29.001', 'Landing promotions (reels)');
