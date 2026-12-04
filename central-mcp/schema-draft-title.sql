-- Opt-in migration only; no deployment runs it by default. No draft text or site secrets.
CREATE TABLE IF NOT EXISTS central_draft_title_intents (
  tenant_id TEXT NOT NULL,
  subject TEXT NOT NULL,
  site_id TEXT NOT NULL,
  origin TEXT NOT NULL,
  request_id TEXT NOT NULL,
  post_id INTEGER NOT NULL CHECK(post_id > 0),
  title_mac TEXT NOT NULL CHECK(length(title_mac) = 64),
  snapshot TEXT NOT NULL CHECK(length(snapshot) = 64),
  expires_at INTEGER NOT NULL,
  approved_at INTEGER,
  consumed_at INTEGER,
  PRIMARY KEY(tenant_id, subject, site_id, request_id),
  FOREIGN KEY(site_id, tenant_id) REFERENCES central_sites(id, tenant_id)
);
