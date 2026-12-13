-- Durable write intent ledger sharing the signed management transport.
-- No initial grants. Unknown dispatches survive retirement and re-enrollment.
CREATE TABLE IF NOT EXISTS outbound_management_write_jobs (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 binding_id TEXT NOT NULL,
 epoch TEXT NOT NULL CHECK(length(epoch)=64),
 origin TEXT NOT NULL,
 tenant_id TEXT NOT NULL,
 subject TEXT NOT NULL,
 site_id TEXT NOT NULL,
 request_id TEXT NOT NULL,
 expires_at INTEGER NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('queued','dispatched','verified','denied','unknown','cancelled')),
 lease TEXT,
 deadline INTEGER,
 ciphertext TEXT,
 receipt TEXT,
 UNIQUE(origin,request_id),
 CHECK((state='queued' AND lease IS NULL AND deadline IS NULL AND ciphertext IS NOT NULL AND receipt IS NULL)
 OR (state='dispatched' AND lease IS NOT NULL AND deadline IS NOT NULL AND ciphertext IS NOT NULL AND receipt IS NULL)
 OR (state IN ('verified','denied','unknown','cancelled') AND ciphertext IS NULL))
);
-- @statement
CREATE UNIQUE INDEX IF NOT EXISTS outbound_management_write_open
 ON outbound_management_write_jobs(origin) WHERE state IN ('queued','dispatched','unknown');
-- @statement
CREATE INDEX IF NOT EXISTS outbound_management_write_binding ON outbound_management_write_jobs(binding_id,epoch,state);
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_write_grant_retire
 AFTER UPDATE OF active,actions ON outbound_management_read_grants
 WHEN OLD.active=1 AND (NEW.active=0 OR NOT EXISTS(SELECT 1 FROM json_each(NEW.actions) WHERE value='site.identity.update'))
 BEGIN
 UPDATE outbound_management_write_jobs SET state=CASE WHEN state='queued' THEN 'cancelled' ELSE 'unknown' END,ciphertext=NULL
 WHERE binding_id=OLD.binding_id AND epoch=OLD.epoch AND state IN ('queued','dispatched');
 END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_write_central_retire
 AFTER UPDATE OF write_granted ON central_site_grants WHEN OLD.write_granted=1 AND NEW.write_granted=0
 BEGIN
 UPDATE outbound_management_write_jobs SET state=CASE WHEN state='queued' THEN 'cancelled' ELSE 'unknown' END,ciphertext=NULL
 WHERE tenant_id=OLD.tenant_id AND subject=OLD.subject AND site_id=OLD.site_id AND state IN ('queued','dispatched');
 END;
