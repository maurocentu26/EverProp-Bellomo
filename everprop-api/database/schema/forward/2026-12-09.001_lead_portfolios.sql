-- EVP-157. Expand-only; prior app versions continue to work. Public identity is the lead UUID.
-- Histories and immutable holder snapshots are stored in the existing audit_logs.
CREATE TABLE IF NOT EXISTS lead_portfolios (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id BIGINT UNSIGNED NOT NULL,
 lead_id BIGINT UNSIGNED NOT NULL,
 owner_user_id BIGINT UNSIGNED NULL,
 cycle INT UNSIGNED NOT NULL DEFAULT 1,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 added_at DATETIME(3) NOT NULL,
 expires_at DATETIME(3) NOT NULL,
 last_follow_up_at DATETIME(3) NOT NULL,
 removed_at DATETIME(3) NULL,
 expired_logged_at DATETIME(3) NULL,
 created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
 updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
 PRIMARY KEY (id),
 UNIQUE KEY uq_lead_portfolios_tenant_id (tenant_id, id),
 UNIQUE KEY uq_lead_portfolios_lead (tenant_id, lead_id),
 KEY ix_lead_portfolios_owner_expiry (tenant_id, owner_user_id, removed_at, expires_at),
 KEY ix_lead_portfolios_expiry (tenant_id, removed_at, expires_at),
 CONSTRAINT fk_lead_portfolios_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
 CONSTRAINT fk_lead_portfolios_lead FOREIGN KEY (tenant_id, lead_id) REFERENCES leads(tenant_id, id),
 CONSTRAINT fk_lead_portfolios_owner FOREIGN KEY (tenant_id, owner_user_id) REFERENCES users(tenant_id, id),
 CONSTRAINT ck_lead_portfolios_cycle CHECK (cycle > 0 AND version > 0)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_versions (version, description)
VALUES ('2026-12-09.001', 'Lead portfolios with holder, business-day expiry and audited cycles');
