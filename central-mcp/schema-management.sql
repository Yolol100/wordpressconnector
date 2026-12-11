-- Explicit additive migration only. No raw content, credentials, or live
-- site data. A separately authenticated owner controller manages grants.
CREATE TABLE IF NOT EXISTS central_management_grants (
  tenant_id TEXT NOT NULL,
  subject TEXT NOT NULL,
  site_id TEXT NOT NULL,
  capability TEXT NOT NULL CHECK(capability IN ('file_text','elementor_heading','woocommerce_draft_name')),
  target_key TEXT NOT NULL,
  grant_epoch TEXT NOT NULL CHECK(length(grant_epoch)=64),
  approved_at INTEGER NOT NULL,
  revoked_at INTEGER,
  PRIMARY KEY(tenant_id,subject,site_id,capability,target_key),
  FOREIGN KEY(site_id,tenant_id) REFERENCES central_sites(id,tenant_id),
  FOREIGN KEY(site_id,subject) REFERENCES central_site_grants(site_id,subject)
);
CREATE TABLE IF NOT EXISTS central_management_intents (
  tenant_id TEXT NOT NULL,
  subject TEXT NOT NULL,
  site_id TEXT NOT NULL,
  origin TEXT NOT NULL,
  request_id TEXT NOT NULL,
  capability TEXT NOT NULL CHECK(capability IN ('file_text','elementor_heading','woocommerce_draft_name')),
  target_key TEXT NOT NULL,
  grant_epoch TEXT NOT NULL CHECK(length(grant_epoch)=64),
  value_mac TEXT NOT NULL CHECK(length(value_mac)=64),
  before_mac TEXT NOT NULL CHECK(length(before_mac)=64),
  snapshot TEXT NOT NULL CHECK(length(snapshot)=64),
  expires_at INTEGER NOT NULL,
  approved_at INTEGER,
  consumed_at INTEGER,
  verified_at INTEGER,
  PRIMARY KEY(tenant_id,subject,site_id,request_id),
  FOREIGN KEY(tenant_id,subject,site_id,capability,target_key)
    REFERENCES central_management_grants(tenant_id,subject,site_id,capability,target_key),
  CHECK(verified_at IS NULL OR (consumed_at IS NOT NULL AND verified_at>=consumed_at))
);
-- Unknown outcomes remain blocked, even across different request IDs and
-- users. Only independent operator reconciliation may clear them.
CREATE UNIQUE INDEX IF NOT EXISTS idx_management_unresolved
 ON central_management_intents(origin,capability,target_key)
 WHERE consumed_at IS NOT NULL AND verified_at IS NULL;
