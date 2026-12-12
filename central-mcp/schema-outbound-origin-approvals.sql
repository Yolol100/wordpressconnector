-- Exact operator-approved origins for first-time automatic key registration.
-- This is not a grant. Only the private owner + signed browser proof may pin a key.
CREATE TABLE IF NOT EXISTS outbound_origin_approvals (
 origin TEXT PRIMARY KEY NOT NULL,
 tenant_id TEXT NOT NULL,
 active INTEGER NOT NULL CHECK(active IN(0,1)),
 approved_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_origin_approval_retire_only
 BEFORE UPDATE ON outbound_origin_approvals
 WHEN NEW.origin IS NOT OLD.origin OR NEW.tenant_id IS NOT OLD.tenant_id
 OR NEW.approved_at IS NOT OLD.approved_at OR NEW.active>OLD.active
 BEGIN SELECT RAISE(ABORT,'retain retired origin approval'); END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_origin_approval_no_delete
 BEFORE DELETE ON outbound_origin_approvals
 BEGIN SELECT RAISE(ABORT,'retire origin approval instead'); END;
-- @statement
CREATE TRIGGER IF NOT EXISTS outbound_origin_approval_retire
 AFTER UPDATE OF active ON outbound_origin_approvals WHEN OLD.active=1 AND NEW.active=0
 BEGIN
   UPDATE outbound_site_pins SET active=0 WHERE tenant_id=OLD.tenant_id AND origin=OLD.origin AND active=1;
   DELETE FROM outbound_first_claims WHERE tenant_id=OLD.tenant_id AND origin=OLD.origin;
 END;
