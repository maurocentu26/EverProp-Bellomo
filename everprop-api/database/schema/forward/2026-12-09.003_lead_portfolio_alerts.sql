-- EVP-233: durable notification receipts, independent of the user's notification inbox retention.
CREATE TABLE IF NOT EXISTS lead_portfolio_alerts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 lead_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 cycle INT UNSIGNED NOT NULL,
 expires_at DATETIME(3) NOT NULL,
 kind VARCHAR(16) NOT NULL,
 created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
 UNIQUE KEY uq_portfolio_alert_tenant_id (tenant_id,id),
 UNIQUE KEY uq_portfolio_alert_receipt (tenant_id,lead_id,user_id,cycle,expires_at,kind),
 CONSTRAINT fk_portfolio_alert_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
 CONSTRAINT fk_portfolio_alert_lead FOREIGN KEY (tenant_id,lead_id) REFERENCES leads(tenant_id,id),
 CONSTRAINT fk_portfolio_alert_user FOREIGN KEY (tenant_id,user_id) REFERENCES users(tenant_id,id),
 CONSTRAINT ck_portfolio_alert_kind CHECK (kind IN ('EXPIRING','EXPIRED')),
 CONSTRAINT ck_portfolio_alert_cycle CHECK (cycle > 0)
) ENGINE=InnoDB;
INSERT IGNORE INTO schema_versions(version,description)
VALUES ('2026-12-09.003','Portfolio expiring and expired notification receipts');
