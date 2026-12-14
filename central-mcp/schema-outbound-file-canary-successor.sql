-- Staging-only additive migration. Existing jobs and grants remain unchanged.
CREATE TABLE IF NOT EXISTS outbound_file_canary_successors (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 binding_id TEXT NOT NULL UNIQUE CHECK(length(binding_id)=32),
 origin TEXT NOT NULL UNIQUE,
 predecessor_id TEXT NOT NULL UNIQUE REFERENCES outbound_file_canary_jobs(id),
 approved_at INTEGER,
 created_at INTEGER NOT NULL,
 expires_at INTEGER NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('queued','dispatched','complete','unknown')),
 consent_id TEXT UNIQUE,
 path TEXT,
 dispatched_at INTEGER,
 deadline INTEGER,
 result TEXT,
 CHECK(expires_at>created_at),
 CHECK((state='queued' AND approved_at IS NULL) OR (state<>'queued' AND approved_at IS NOT NULL AND approved_at>=created_at AND approved_at<=dispatched_at)),
 CHECK((state='queued' AND consent_id IS NULL AND path IS NULL AND dispatched_at IS NULL AND deadline IS NULL AND result IS NULL)
 OR (state='dispatched' AND consent_id IS NOT NULL AND path IS NOT NULL AND dispatched_at IS NOT NULL AND deadline IS NOT NULL AND result IS NULL)
 OR (state IN ('complete','unknown') AND consent_id IS NOT NULL AND path IS NOT NULL AND dispatched_at IS NOT NULL AND deadline IS NOT NULL AND result IS NOT NULL))
);

CREATE TRIGGER IF NOT EXISTS file_canary_successor_requires_expired_root
BEFORE INSERT ON outbound_file_canary_successors
BEGIN
 SELECT CASE WHEN NEW.state<>'queued' OR NOT EXISTS (
   SELECT 1 FROM outbound_file_canary_jobs p
   WHERE p.id=NEW.predecessor_id AND p.binding_id=NEW.binding_id AND p.origin=NEW.origin
     AND p.state='queued' AND p.expires_at<=NEW.created_at
     AND p.consent_id IS NULL AND p.path IS NULL AND p.dispatched_at IS NULL
     AND p.deadline IS NULL AND p.result IS NULL
 ) THEN RAISE(ABORT,'invalid expired predecessor') END;
END;
CREATE TRIGGER IF NOT EXISTS file_canary_predecessor_immutable
BEFORE UPDATE ON outbound_file_canary_jobs
WHEN EXISTS(SELECT 1 FROM outbound_file_canary_successors s WHERE s.predecessor_id=OLD.id)
BEGIN SELECT RAISE(ABORT,'immutable canary predecessor'); END;

CREATE TRIGGER IF NOT EXISTS file_canary_predecessor_no_delete
BEFORE DELETE ON outbound_file_canary_jobs
WHEN EXISTS(SELECT 1 FROM outbound_file_canary_successors s WHERE s.predecessor_id=OLD.id)
BEGIN SELECT RAISE(ABORT,'immutable canary predecessor'); END;
CREATE TRIGGER IF NOT EXISTS file_canary_successor_no_delete
BEFORE DELETE ON outbound_file_canary_successors
BEGIN SELECT RAISE(ABORT,'immutable canary successor'); END;
