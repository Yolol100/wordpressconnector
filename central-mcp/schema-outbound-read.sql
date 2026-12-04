-- Opt-in migration. Do not apply to a deployed registry yet.
CREATE TABLE IF NOT EXISTS outbound_read_bindings (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 tenant_id TEXT NOT NULL, site_id TEXT NOT NULL, subject TEXT NOT NULL,
 origin TEXT NOT NULL, public_key TEXT NOT NULL CHECK(length(public_key)=43),
 active INTEGER NOT NULL CHECK(active IN(0,1)),
 FOREIGN KEY(site_id,tenant_id) REFERENCES central_sites(id,tenant_id) ON DELETE CASCADE,
 FOREIGN KEY(site_id,subject) REFERENCES central_site_grants(site_id,subject) ON DELETE CASCADE,
 FOREIGN KEY(tenant_id,subject) REFERENCES central_identity_links(tenant_id,subject) ON DELETE CASCADE
);
-- @statement
CREATE UNIQUE INDEX IF NOT EXISTS outbound_one_active_binding
 ON outbound_read_bindings(tenant_id,site_id,subject) WHERE active=1;
-- @statement
CREATE TABLE IF NOT EXISTS outbound_read_jobs (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 binding_id TEXT NOT NULL REFERENCES outbound_read_bindings(id) ON DELETE CASCADE,
 expires_at INTEGER NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('queued','leased','ready')),
 lease TEXT, lease_until INTEGER, ciphertext TEXT,
 CHECK((state='queued' AND lease IS NULL AND lease_until IS NULL AND ciphertext IS NULL) OR
       (state='leased' AND lease IS NOT NULL AND lease_until IS NOT NULL AND ciphertext IS NULL) OR
       (state='ready' AND lease IS NULL AND lease_until IS NULL AND ciphertext IS NOT NULL))
);
-- @statement
CREATE UNIQUE INDEX IF NOT EXISTS outbound_one_pending_job ON outbound_read_jobs(binding_id);
-- @statement
CREATE TABLE IF NOT EXISTS outbound_read_receipts (
 binding_id TEXT NOT NULL REFERENCES outbound_read_bindings(id) ON DELETE CASCADE,
 nonce TEXT NOT NULL CHECK(length(nonce)=32),
 attempt TEXT NOT NULL CHECK(length(attempt)=32),
 expires_at INTEGER NOT NULL,
 PRIMARY KEY(binding_id,nonce)
);
-- @statement
CREATE INDEX IF NOT EXISTS outbound_job_expiry ON outbound_read_jobs(expires_at);
-- @statement
CREATE INDEX IF NOT EXISTS outbound_receipt_expiry ON outbound_read_receipts(expires_at);
-- @statement
CREATE VIEW IF NOT EXISTS outbound_current_bindings AS
 SELECT b.* FROM outbound_read_bindings b
 JOIN central_sites s ON s.id=b.site_id AND s.tenant_id=b.tenant_id AND s.canonical_origin=b.origin
 JOIN central_site_grants g ON g.site_id=b.site_id AND g.tenant_id=b.tenant_id AND g.subject=b.subject
 JOIN central_identity_links l ON l.tenant_id=b.tenant_id AND l.subject=b.subject
 WHERE b.active=1 AND s.revoked_at IS NULL AND s.status='active' AND s.origin_verified=1
   AND g.read_granted=1 AND g.revoked_at IS NULL
   AND l.provider='github' AND l.provider_subject=b.subject AND l.status='active'
   AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_binding_retire_only
 BEFORE UPDATE ON outbound_read_bindings
 WHEN NEW.id IS NOT OLD.id OR NEW.tenant_id IS NOT OLD.tenant_id OR NEW.site_id IS NOT OLD.site_id
 OR NEW.subject IS NOT OLD.subject OR NEW.origin IS NOT OLD.origin OR NEW.public_key IS NOT OLD.public_key
 OR NEW.active > OLD.active
 BEGIN SELECT RAISE(ABORT,'replace enrollment; never reactivate a read binding'); END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_binding_retire_cleanup
 AFTER UPDATE OF active ON outbound_read_bindings WHEN OLD.active=1 AND NEW.active=0
 BEGIN
   DELETE FROM outbound_read_jobs WHERE binding_id=OLD.id;
   DELETE FROM outbound_read_receipts WHERE binding_id=OLD.id;
 END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_site_retire
 AFTER UPDATE ON central_sites
 BEGIN
   UPDATE outbound_read_bindings SET active=0 WHERE active=1 AND site_id=OLD.id AND tenant_id=OLD.tenant_id
   AND id NOT IN (SELECT id FROM outbound_current_bindings);
 END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_site_grant_retire
 AFTER UPDATE ON central_site_grants
 BEGIN
   UPDATE outbound_read_bindings SET active=0 WHERE active=1 AND site_id=OLD.site_id AND tenant_id=OLD.tenant_id AND subject=OLD.subject
   AND (OLD.granted_at IS NOT NEW.granted_at OR id NOT IN (SELECT id FROM outbound_current_bindings));
 END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_identity_retire
 AFTER UPDATE ON central_identity_links
 BEGIN
   UPDATE outbound_read_bindings SET active=0 WHERE active=1 AND tenant_id=OLD.tenant_id AND subject=OLD.subject
   AND (OLD.approved_at IS NOT NEW.approved_at OR id NOT IN (SELECT id FROM outbound_current_bindings));
 END;
-- @statement
CREATE TABLE IF NOT EXISTS outbound_read_enrollment (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 tenant_id TEXT NOT NULL, site_id TEXT NOT NULL, subject TEXT NOT NULL,
 origin TEXT NOT NULL, site_key TEXT NOT NULL CHECK(length(site_key)=43),
 challenge_hash TEXT NOT NULL CHECK(length(challenge_hash)=64), expires_at INTEGER NOT NULL,
 UNIQUE(tenant_id,site_id,subject),
 FOREIGN KEY(site_id,tenant_id) REFERENCES central_sites(id,tenant_id) ON DELETE CASCADE,
 FOREIGN KEY(site_id,subject) REFERENCES central_site_grants(site_id,subject) ON DELETE CASCADE,
 FOREIGN KEY(tenant_id,subject) REFERENCES central_identity_links(tenant_id,subject) ON DELETE CASCADE
);
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_site_cancel_enrollment
 AFTER UPDATE ON central_sites
 WHEN NEW.status<>'active' OR NEW.origin_verified<>1 OR NEW.revoked_at IS NOT NULL OR NEW.canonical_origin IS NOT OLD.canonical_origin
 BEGIN DELETE FROM outbound_read_enrollment WHERE tenant_id=OLD.tenant_id AND site_id=OLD.id; END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_grant_cancel_enrollment
 AFTER UPDATE ON central_site_grants
 WHEN NEW.read_granted<>1 OR NEW.revoked_at IS NOT NULL OR NEW.granted_at IS NOT OLD.granted_at
 BEGIN DELETE FROM outbound_read_enrollment WHERE tenant_id=OLD.tenant_id AND site_id=OLD.site_id AND subject=OLD.subject; END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_identity_cancel_enrollment
 AFTER UPDATE ON central_identity_links
 WHEN NEW.status<>'active' OR NEW.revoked_at IS NOT NULL OR NEW.approved_at IS NOT OLD.approved_at OR NEW.provider_subject IS NOT OLD.provider_subject
 BEGIN DELETE FROM outbound_read_enrollment WHERE tenant_id=OLD.tenant_id AND subject=OLD.subject; END;
-- @statement
CREATE TABLE IF NOT EXISTS outbound_first_claims (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 tenant_id TEXT NOT NULL, subject TEXT NOT NULL, origin TEXT NOT NULL,
 site_key TEXT NOT NULL CHECK(length(site_key)=43), server_key TEXT NOT NULL CHECK(length(server_key)=43),
 challenge_hash TEXT NOT NULL CHECK(length(challenge_hash)=64), expires_at INTEGER NOT NULL,
 UNIQUE(tenant_id,subject,origin)
);
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_first_cancel_owner_update
 AFTER UPDATE ON central_identity_links
 WHEN NEW.revoked_at IS NOT NULL OR NEW.status<>'active' OR NEW.provider_subject IS NOT OLD.provider_subject
 BEGIN DELETE FROM outbound_first_claims WHERE tenant_id=OLD.tenant_id AND subject=OLD.subject; END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_first_cancel_owner_delete
 AFTER DELETE ON central_identity_links
 BEGIN DELETE FROM outbound_first_claims WHERE tenant_id=OLD.tenant_id AND subject=OLD.subject; END;
