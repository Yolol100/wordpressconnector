-- Separate opt-in migration: grants require independently verified owner consent.
-- Existing manual grants never imply direct authorization.
CREATE TABLE IF NOT EXISTS central_management_direct_grants (
  direct_grant_id TEXT PRIMARY KEY NOT NULL CHECK(length(direct_grant_id)=64),
  tenant_id TEXT NOT NULL,
  subject TEXT NOT NULL,
  site_id TEXT NOT NULL,
  origin TEXT NOT NULL,
  capability TEXT NOT NULL,
  target_key TEXT NOT NULL,
  grant_epoch TEXT NOT NULL CHECK(length(grant_epoch)=64),
  approved_at INTEGER NOT NULL CHECK(approved_at>0),
  expires_at INTEGER NOT NULL CHECK(expires_at>approved_at AND expires_at<=approved_at+2592000),
  revoked_at INTEGER,
  FOREIGN KEY(tenant_id,subject,site_id,capability,target_key)
    REFERENCES central_management_grants(tenant_id,subject,site_id,capability,target_key)
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_management_direct_grant
 ON central_management_direct_grants(tenant_id,subject,site_id,capability,target_key)
 WHERE revoked_at IS NULL;
-- Share the manual intent ledger and its cross-user unresolved-target index.
-- Record only a native recovery reference, never plaintext data or credentials.
CREATE TABLE IF NOT EXISTS central_management_direct_recovery (
  tenant_id TEXT NOT NULL,
  subject TEXT NOT NULL,
  site_id TEXT NOT NULL,
  request_id TEXT NOT NULL,
  direct_grant_id TEXT NOT NULL,
  recovery_id TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  PRIMARY KEY(tenant_id,subject,site_id,request_id),
  FOREIGN KEY(tenant_id,subject,site_id,request_id)
    REFERENCES central_management_intents(tenant_id,subject,site_id,request_id),
  FOREIGN KEY(direct_grant_id) REFERENCES central_management_direct_grants(direct_grant_id)
);
