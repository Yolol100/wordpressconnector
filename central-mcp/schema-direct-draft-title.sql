-- Explicit opt-in migration. No grants are created by migration or MCP.
-- Grant IDs represent distinct administrator-approved authorizations; revoke
-- and create a new ID rather than reusing an old grant or extending its expiry.
CREATE TABLE IF NOT EXISTS central_direct_draft_title_grants (
  grant_id TEXT PRIMARY KEY NOT NULL,
  tenant_id TEXT NOT NULL,
  subject TEXT NOT NULL,
  site_id TEXT NOT NULL,
  origin TEXT NOT NULL,
  post_id INTEGER NOT NULL CHECK(post_id > 0),
  approved_at INTEGER NOT NULL CHECK(approved_at > 0),
  expires_at INTEGER NOT NULL CHECK(expires_at > approved_at AND expires_at <= approved_at + 2592000),
  revoked_at INTEGER,
  FOREIGN KEY(site_id, tenant_id) REFERENCES central_sites(id, tenant_id)
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_direct_draft_title_active_grant
  ON central_direct_draft_title_grants(tenant_id, subject, site_id, post_id) WHERE revoked_at IS NULL;

-- Durable request claim and object-level exclusion, including uncertain writes.
-- Never store the draft title, content, credentials or the backup itself here.
CREATE TABLE IF NOT EXISTS central_direct_draft_title_requests (
  tenant_id TEXT NOT NULL,
  subject TEXT NOT NULL,
  site_id TEXT NOT NULL,
  origin TEXT NOT NULL,
  post_id INTEGER NOT NULL CHECK(post_id > 0),
  request_id TEXT NOT NULL,
  grant_id TEXT NOT NULL,
  title_mac TEXT NOT NULL CHECK(length(title_mac) = 64),
  state TEXT NOT NULL CHECK(state IN ('claimed','denied','verified','unverified')),
  started_at INTEGER NOT NULL,
  finished_at INTEGER,
  snapshot TEXT CHECK(snapshot IS NULL OR length(snapshot) = 64),
  recovery_id TEXT,
  PRIMARY KEY(tenant_id, subject, site_id, request_id),
  FOREIGN KEY(site_id, tenant_id) REFERENCES central_sites(id, tenant_id),
  FOREIGN KEY(grant_id) REFERENCES central_direct_draft_title_grants(grant_id),
  CHECK((snapshot IS NULL AND recovery_id IS NULL) OR (snapshot IS NOT NULL AND recovery_id IS NOT NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_direct_draft_title_inflight
  ON central_direct_draft_title_requests(site_id,post_id) WHERE state IN ('claimed','unverified');

-- Shared object exclusion across manual/direct routes and duplicate site records.
-- A lost reply after dispatch retains this claim for independent reconciliation.
CREATE TABLE IF NOT EXISTS central_draft_title_locks (
  origin TEXT NOT NULL,
  post_id INTEGER NOT NULL CHECK(post_id > 0),
  tenant_id TEXT NOT NULL,
  subject TEXT NOT NULL,
  site_id TEXT NOT NULL,
  request_id TEXT NOT NULL,
  lane TEXT NOT NULL CHECK(lane IN ('manual','direct')),
  claimed_at INTEGER NOT NULL CHECK(claimed_at > 0),
  PRIMARY KEY(origin, post_id),
  FOREIGN KEY(site_id, tenant_id) REFERENCES central_sites(id, tenant_id)
);
