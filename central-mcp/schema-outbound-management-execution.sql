-- Default-off general management queue. The existing signed outbound poll,
-- local action grant epoch and native Runner remain the only execution path.
-- No grants or feature flags are created by this migration.
CREATE TABLE IF NOT EXISTS outbound_management_execution_jobs (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 binding_id TEXT NOT NULL,
 epoch TEXT NOT NULL CHECK(length(epoch)=64),
 origin TEXT NOT NULL,
 tenant_id TEXT NOT NULL,
 subject TEXT NOT NULL,
 site_id TEXT NOT NULL,
 domain TEXT NOT NULL,
 mode TEXT NOT NULL CHECK(mode IN ('preview','apply')),
 request_id TEXT NOT NULL,
 preview_id TEXT,
 expires_at INTEGER NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('queued','dispatched','ready','complete','unknown','denied','cancelled')),
 lease TEXT,
 deadline INTEGER,
 payload_ciphertext TEXT,
 result_ciphertext TEXT,
 receipt TEXT,
 created_at INTEGER NOT NULL,
 UNIQUE(origin,request_id,mode),
 FOREIGN KEY(binding_id,epoch) REFERENCES outbound_management_read_grants(binding_id,epoch) ON DELETE CASCADE,
 CHECK(
  (state='queued' AND lease IS NULL AND deadline IS NULL AND payload_ciphertext IS NOT NULL AND result_ciphertext IS NULL AND receipt IS NULL)
  OR (state='dispatched' AND lease IS NOT NULL AND deadline IS NOT NULL AND payload_ciphertext IS NOT NULL AND result_ciphertext IS NULL AND receipt IS NULL)
  OR (state='ready' AND mode='preview' AND lease IS NULL AND deadline IS NULL AND payload_ciphertext IS NOT NULL AND result_ciphertext IS NOT NULL AND receipt IS NULL)
  OR (state='complete' AND mode='apply' AND lease IS NULL AND deadline IS NULL AND payload_ciphertext IS NULL AND receipt IS NOT NULL)
  OR (state IN ('unknown','denied','cancelled') AND payload_ciphertext IS NULL)
 )
);
-- @statement
DROP INDEX IF EXISTS outbound_management_execution_open;
-- @statement
DROP INDEX IF EXISTS outbound_management_execution_unknown_write;
-- @statement
CREATE UNIQUE INDEX IF NOT EXISTS outbound_management_execution_open
 ON outbound_management_execution_jobs(origin,mode) WHERE state IN ('queued','dispatched');
-- An unresolved apply outcome blocks every later write on the same site.
-- A completed result does not block the next independently previewed request.
-- @statement
CREATE UNIQUE INDEX IF NOT EXISTS outbound_management_execution_write_guard
 ON outbound_management_execution_jobs(origin) WHERE mode='apply' AND state IN ('queued','dispatched','unknown');
-- @statement
CREATE INDEX IF NOT EXISTS outbound_management_execution_binding
 ON outbound_management_execution_jobs(binding_id,epoch,state,expires_at);
-- @statement
CREATE INDEX IF NOT EXISTS outbound_management_execution_preview
 ON outbound_management_execution_jobs(preview_id,origin,request_id,domain,state);
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_execution_retire
 AFTER UPDATE OF active,actions ON outbound_management_read_grants
 WHEN OLD.active=1 AND (NEW.active=0 OR EXISTS(
  SELECT 1 FROM json_each(OLD.actions) old_action
  WHERE NOT EXISTS(SELECT 1 FROM json_each(NEW.actions) new_action WHERE new_action.value=old_action.value)
 ))
 BEGIN
  UPDATE outbound_management_execution_jobs
   SET state=CASE WHEN state='queued' THEN 'cancelled' ELSE 'unknown' END,
       lease=NULL,deadline=NULL,payload_ciphertext=NULL,result_ciphertext=NULL,receipt=NULL
   WHERE binding_id=OLD.binding_id AND epoch=OLD.epoch AND state IN ('queued','dispatched','ready','unknown');
 END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_execution_write_retire
 AFTER UPDATE OF write_granted ON central_site_grants
 WHEN OLD.write_granted=1 AND NEW.write_granted=0
 BEGIN
  UPDATE outbound_management_execution_jobs
   SET state=CASE WHEN state='queued' THEN 'cancelled' ELSE 'unknown' END,
       lease=NULL,deadline=NULL,payload_ciphertext=NULL,result_ciphertext=NULL,receipt=NULL
   WHERE tenant_id=OLD.tenant_id AND subject=OLD.subject AND site_id=OLD.site_id
     AND mode='apply' AND state IN ('queued','dispatched','unknown');
 END;

-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_execution_read_retire
 AFTER UPDATE OF read_granted,revoked_at ON central_site_grants
 WHEN (OLD.read_granted=1 AND NEW.read_granted=0) OR (OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
 BEGIN
  UPDATE outbound_management_execution_jobs
   SET state=CASE WHEN state='queued' THEN 'cancelled' ELSE 'unknown' END,
       lease=NULL,deadline=NULL,payload_ciphertext=NULL,result_ciphertext=NULL,receipt=NULL
   WHERE tenant_id=OLD.tenant_id AND subject=OLD.subject AND site_id=OLD.site_id
     AND state IN ('queued','dispatched','ready','unknown');
 END;

-- @statement
CREATE INDEX IF NOT EXISTS outbound_management_execution_expiry
 ON outbound_management_execution_jobs(origin,expires_at) WHERE result_ciphertext IS NOT NULL;
-- @statement
-- SQLite serializes the two inserts. Enforce one unresolved write per origin
-- across both native queues, even for an older deployed legacy worker.
CREATE TRIGGER IF NOT EXISTS outbound_management_execution_cross_write_guard
 BEFORE INSERT ON outbound_management_execution_jobs
 WHEN NEW.mode='apply' AND NEW.state IN ('queued','dispatched','unknown')
 BEGIN
  UPDATE outbound_management_write_jobs SET state='cancelled',ciphertext=NULL
   WHERE origin=NEW.origin AND state='queued' AND expires_at<=unixepoch();
  UPDATE outbound_management_write_jobs SET state='unknown',ciphertext=NULL
   WHERE origin=NEW.origin AND state='dispatched' AND deadline<=unixepoch();
  SELECT RAISE(IGNORE) WHERE EXISTS(
   SELECT 1 FROM outbound_management_write_jobs
   WHERE origin=NEW.origin AND state IN ('queued','dispatched','unknown'));
 END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_write_cross_execution_guard
 BEFORE INSERT ON outbound_management_write_jobs
 WHEN NEW.state IN ('queued','dispatched','unknown')
 BEGIN
  UPDATE outbound_management_execution_jobs SET state='cancelled',payload_ciphertext=NULL
   WHERE origin=NEW.origin AND mode='apply' AND state='queued' AND expires_at<=unixepoch();
  UPDATE outbound_management_execution_jobs
   SET state='unknown',lease=NULL,deadline=NULL,payload_ciphertext=NULL,
       receipt=COALESCE(receipt,'{"status":"unknown","executed":null,"reason":"Dispatch deadline expired; reconcile before retry"}')
   WHERE origin=NEW.origin AND mode='apply' AND state='dispatched' AND deadline<=unixepoch();
  SELECT RAISE(IGNORE) WHERE EXISTS(
   SELECT 1 FROM outbound_management_execution_jobs
   WHERE origin=NEW.origin AND mode='apply' AND state IN ('queued','dispatched','unknown'));
 END;
