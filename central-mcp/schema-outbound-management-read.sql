-- Optional migration for the separately authorized management inventory.
-- Apply atomically only to an approved registry. No initial permissions.
CREATE TABLE IF NOT EXISTS outbound_management_read_grants (
 binding_id TEXT NOT NULL REFERENCES outbound_read_bindings(id) ON DELETE CASCADE,
 epoch TEXT NOT NULL CHECK(length(epoch)=64),
 expires_at INTEGER NOT NULL,
 active INTEGER NOT NULL CHECK(active IN(0,1)),
 actions TEXT NOT NULL CHECK(json_valid(actions) AND json_type(actions)='array'),
 last_ts INTEGER NOT NULL,
 attempt TEXT NOT NULL CHECK(length(attempt)=32),
 PRIMARY KEY(binding_id,epoch)
);
-- @statement
CREATE UNIQUE INDEX IF NOT EXISTS outbound_management_read_active
 ON outbound_management_read_grants(binding_id) WHERE active=1;
-- @statement
CREATE TABLE IF NOT EXISTS outbound_management_read_jobs (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 binding_id TEXT NOT NULL UNIQUE,
 epoch TEXT NOT NULL,
 action TEXT NOT NULL CHECK(action IN ('connector.actions','plugin.list','theme.list','connector.discover','filesystem.inspect','post.list','acf.field_groups','woocommerce.product.list')),
 expires_at INTEGER NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('queued','leased','ready')),
 lease TEXT,
 lease_until INTEGER,
 ciphertext TEXT,
 FOREIGN KEY(binding_id,epoch) REFERENCES outbound_management_read_grants(binding_id,epoch) ON DELETE CASCADE,
 CHECK((state='queued' AND lease IS NULL AND lease_until IS NULL AND ciphertext IS NULL)
 OR (state='leased' AND lease IS NOT NULL AND lease_until IS NOT NULL AND ciphertext IS NULL)
 OR (state='ready' AND lease IS NULL AND lease_until IS NULL AND ciphertext IS NOT NULL))
);
-- @statement
CREATE INDEX IF NOT EXISTS outbound_management_read_expiry ON outbound_management_read_jobs(expires_at);
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_read_grant_retire_only
 BEFORE UPDATE ON outbound_management_read_grants
 WHEN NEW.binding_id IS NOT OLD.binding_id OR NEW.epoch IS NOT OLD.epoch OR NEW.expires_at IS NOT OLD.expires_at OR NEW.active>OLD.active OR NEW.last_ts<OLD.last_ts
 BEGIN SELECT RAISE(ABORT,'Management read grant cannot be revived'); END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_read_grant_cleanup
 AFTER UPDATE OF active ON outbound_management_read_grants WHEN OLD.active=1 AND NEW.active=0
 BEGIN DELETE FROM outbound_management_read_jobs WHERE binding_id=OLD.binding_id AND epoch=OLD.epoch; END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_management_read_binding_cleanup
 AFTER UPDATE OF active ON outbound_read_bindings WHEN OLD.active=1 AND NEW.active=0
 BEGIN UPDATE outbound_management_read_grants SET active=0 WHERE binding_id=OLD.id AND active=1; END;
