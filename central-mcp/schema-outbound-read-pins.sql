-- Additive upgrade of the disabled outbound read schema. Apply all statements
-- atomically only to the independently verified outbound registry, after backup
-- and reconciliation. Pins are operator-managed; no public pin-write route.
CREATE TABLE IF NOT EXISTS outbound_site_pins (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 tenant_id TEXT NOT NULL,
 origin TEXT NOT NULL,
 public_key TEXT NOT NULL UNIQUE CHECK(length(public_key)=43),
 active INTEGER NOT NULL CHECK(active IN(0,1)),
 approved_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
-- @statement
CREATE UNIQUE INDEX IF NOT EXISTS outbound_one_active_pin
 ON outbound_site_pins(origin) WHERE active=1;
-- @statement
CREATE INDEX IF NOT EXISTS outbound_pin_lookup
 ON outbound_site_pins(tenant_id,origin,active);
-- @statement
DROP VIEW IF EXISTS outbound_current_bindings;
-- @statement
CREATE VIEW outbound_current_bindings AS
 SELECT b.* FROM outbound_read_bindings b
 JOIN outbound_site_pins p ON p.tenant_id=b.tenant_id AND p.origin=b.origin AND p.public_key=b.public_key AND p.active=1
 JOIN central_sites s ON s.id=b.site_id AND s.tenant_id=b.tenant_id AND s.canonical_origin=b.origin
 JOIN central_site_grants g ON g.site_id=b.site_id AND g.tenant_id=b.tenant_id AND g.subject=b.subject
 JOIN central_identity_links l ON l.tenant_id=b.tenant_id AND l.subject=b.subject
 WHERE b.active=1 AND s.revoked_at IS NULL AND s.status='active' AND s.origin_verified=1
   AND g.read_granted=1 AND g.revoked_at IS NULL
   AND l.provider='github' AND l.provider_subject=b.subject AND l.status='active'
   AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL;
-- @statement
UPDATE outbound_read_bindings SET active=0 WHERE active=1 AND NOT EXISTS(
 SELECT 1 FROM outbound_site_pins p WHERE p.tenant_id=outbound_read_bindings.tenant_id
 AND p.origin=outbound_read_bindings.origin AND p.public_key=outbound_read_bindings.public_key AND p.active=1
);
-- @statement
DELETE FROM outbound_read_enrollment WHERE NOT EXISTS(
 SELECT 1 FROM outbound_site_pins p WHERE p.tenant_id=outbound_read_enrollment.tenant_id
 AND p.origin=outbound_read_enrollment.origin AND p.public_key=outbound_read_enrollment.site_key AND p.active=1
);
-- @statement
DELETE FROM outbound_first_claims WHERE NOT EXISTS(
 SELECT 1 FROM outbound_site_pins p WHERE p.tenant_id=outbound_first_claims.tenant_id
 AND p.origin=outbound_first_claims.origin AND p.public_key=outbound_first_claims.site_key AND p.active=1
);
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_pin_retire_only
 BEFORE UPDATE ON outbound_site_pins
 WHEN NEW.id IS NOT OLD.id OR NEW.tenant_id IS NOT OLD.tenant_id OR NEW.origin IS NOT OLD.origin
 OR NEW.public_key IS NOT OLD.public_key OR NEW.approved_at IS NOT OLD.approved_at OR NEW.active > OLD.active
 BEGIN SELECT RAISE(ABORT,'replace retired site pin; never reactivate it'); END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_pin_no_delete
 BEFORE DELETE ON outbound_site_pins
 BEGIN SELECT RAISE(ABORT,'retire pin and retain key history'); END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_pin_retire_cleanup
 AFTER UPDATE OF active ON outbound_site_pins WHEN OLD.active=1 AND NEW.active=0
 BEGIN
   UPDATE outbound_read_bindings SET active=0 WHERE active=1 AND tenant_id=OLD.tenant_id AND origin=OLD.origin AND public_key=OLD.public_key;
   DELETE FROM outbound_read_enrollment WHERE tenant_id=OLD.tenant_id AND origin=OLD.origin AND site_key=OLD.public_key;
   DELETE FROM outbound_first_claims WHERE tenant_id=OLD.tenant_id AND origin=OLD.origin AND site_key=OLD.public_key;
 END;
-- @statement
CREATE TABLE IF NOT EXISTS outbound_poll_clock (
 binding_id TEXT PRIMARY KEY NOT NULL REFERENCES outbound_read_bindings(id) ON DELETE CASCADE,
 last_ts INTEGER NOT NULL CHECK(last_ts>0),
 attempt TEXT NOT NULL CHECK(length(attempt)=32)
) WITHOUT ROWID;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_poll_clock_retire
 AFTER UPDATE OF active ON outbound_read_bindings WHEN OLD.active=1 AND NEW.active=0
 BEGIN DELETE FROM outbound_poll_clock WHERE binding_id=OLD.id; END;
