-- Dedicated staging browser-enrollment session storage.
-- Apply only to the approved staging database. The original registry contains
-- no raw challenge secrets or tokens. This table stores AEAD ciphertext only.
CREATE TABLE IF NOT EXISTS central_enrollment_sessions (
  state_hash TEXT PRIMARY KEY NOT NULL CHECK(length(state_hash)=64),
  browser_hash TEXT NOT NULL CHECK(length(browser_hash)=64),
  phase TEXT NOT NULL CHECK(phase IN ('central','wordpress')),
  expires_at INTEGER NOT NULL,
  iv TEXT NOT NULL CHECK(length(iv)=24),
  encrypted TEXT NOT NULL CHECK(length(encrypted)<=32768)
);
CREATE INDEX IF NOT EXISTS idx_enrollment_session_expiry ON central_enrollment_sessions(expires_at);
