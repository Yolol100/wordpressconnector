-- Optional staging-only migration; no grants or jobs are created by migration.
-- Retain the first operation per origin, even after re-enrollment, including uncertain outcomes.
CREATE TABLE IF NOT EXISTS outbound_file_canary_jobs (
 id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=32),
 binding_id TEXT NOT NULL UNIQUE CHECK(length(binding_id)=32),
 origin TEXT NOT NULL UNIQUE,
 created_at INTEGER NOT NULL,
 expires_at INTEGER NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('queued','dispatched','complete','unknown')),
 consent_id TEXT UNIQUE,
 path TEXT,
 dispatched_at INTEGER,
 deadline INTEGER,
 result TEXT,
 CHECK(expires_at>created_at),
 CHECK((state='queued' AND consent_id IS NULL AND path IS NULL AND dispatched_at IS NULL AND deadline IS NULL AND result IS NULL)
 OR (state='dispatched' AND consent_id IS NOT NULL AND path IS NOT NULL AND dispatched_at IS NOT NULL AND deadline IS NOT NULL AND result IS NULL)
 OR (state IN ('complete','unknown') AND consent_id IS NOT NULL AND path IS NOT NULL AND dispatched_at IS NOT NULL AND deadline IS NOT NULL AND result IS NOT NULL))
);
