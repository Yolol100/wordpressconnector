// Private enrollment coordinator. Not an MCP tool or public HTTP endpoint.
// verifyOwner MUST be supplied by a separately authenticated site-consent and
// pinned-origin verifier. Never take this dependency or its result from a
// browser/model request. No credential or raw challenge is stored in D1.
import { AccessDenied, assertReadPrincipal, canonicalSiteOrigin } from './site-policy.mjs';

const ID = /^[a-zA-Z0-9][a-zA-Z0-9_-]{2,79}$/;
const HEX = /^[a-f0-9]{64}$/;
const TTL = 300;
const VERIFY_TIMEOUT_MS = 5000;
const MEMBERSHIP = `EXISTS (
  SELECT 1 FROM central_identity_links AS l
  WHERE l.provider='github' AND l.provider_subject=?
    AND l.tenant_id=? AND l.subject=?
    AND l.status='active' AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL
)`;
const PENDING = `s.status='pending' AND s.origin_verified=0
  AND s.verified_at IS NULL AND s.revoked_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM central_site_grants AS g WHERE g.site_id=s.id)`;
const CHALLENGE = `s.id=? AND s.tenant_id=? AND s.canonical_origin=?
  AND c.tenant_id=s.tenant_id AND c.subject=? AND c.secret_hash=?
  AND c.consumed_at IS NULL AND c.expires_at>? AND ${PENDING} AND ${MEMBERSHIP}`;
const fail = () => { throw new AccessDenied('Site pairing unavailable'); };
const isRecord = x => x !== null && typeof x === 'object' && !Array.isArray(x);
const exact = (x, keys) => isRecord(x) && Object.keys(x).length === keys.length &&
  keys.every(k => Object.hasOwn(x,k));
const hex = bytes => Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
const digest = async (secret, cryptoProvider) => hex(new Uint8Array(await cryptoProvider.subtle.digest(
  'SHA-256', new TextEncoder().encode(secret))));
const random = (size, cryptoProvider) => hex(cryptoProvider.getRandomValues(new Uint8Array(size)));

function rows(result) {
  if (!result || result.success !== true || !Array.isArray(result.results)) fail();
  return result.results;
}

function single(result, siteId) {
  const resultRows = rows(result);
  if (resultRows.length !== 1 || resultRows[0].site_id !== siteId) fail();
  return resultRows[0];
}

function principal(actor) {
  const verified = assertReadPrincipal(actor);
  // Snapshot the trusted caller identity before asynchronous verification.
  return Object.freeze({tenantId:verified.tenantId,subject:verified.subject});
}

function membershipArgs(actor) {
  return [actor.subject, actor.tenantId, actor.subject];
}

function challengeArgs(actor, siteId, origin, hash, time) {
  return [siteId, actor.tenantId, origin, actor.subject, hash, time, ...membershipArgs(actor)];
}

async function ownerProof(verifyOwner, binding) {
  const controller = new AbortController();
  let timer;
  try {
    const timeout = new Promise((_, reject) => {
      timer = setTimeout(() => { controller.abort(); reject(new AccessDenied('Site pairing unavailable')); }, VERIFY_TIMEOUT_MS);
    });
    return await Promise.race([Promise.resolve().then(() => verifyOwner(binding, controller.signal)), timeout]);
  } finally {
    clearTimeout(timer);
    controller.abort();
  }
}

// The three completion statements are one D1 transaction. The first INSERT
// uses a scalar guarded subquery: no eligible row yields NULL and violates
// the existing NOT NULL constraint, rolling back the entire batch. Existing
// grants also fail rather than being overwritten or silently reactivated.
export function createSitePairing({db, verifyOwner, now = () => Math.floor(Date.now()/1000), cryptoProvider = globalThis.crypto} = {}) {
  if (!db || typeof db.prepare !== 'function' || typeof db.batch !== 'function' ||
      typeof verifyOwner !== 'function' || typeof now !== 'function' ||
      !cryptoProvider || typeof cryptoProvider.getRandomValues !== 'function' ||
      typeof cryptoProvider.subtle?.digest !== 'function') fail();
  const clock = () => {
    const time = now();
    if (!Number.isSafeInteger(time) || time <= 0 || time > Number.MAX_SAFE_INTEGER-TTL) fail();
    return time;
  };
  const bind = (sql, args) => db.prepare(sql).bind(...args);
  async function batch(statements) {
    try {
      const result = await db.batch(statements);
      if (!Array.isArray(result) || result.length !== statements.length) fail();
      result.forEach(rows);
      return result;
    } catch { fail(); }
  }

  return Object.freeze({
    // Called only from a private, authenticated enrollment flow. Pending
    // records are invisible to the MCP site list and confer no permission.
    async reserve(actorInput, input) {
      const actor = principal(actorInput);
      if (!exact(input,['origin'])) fail();
      const origin = canonicalSiteOrigin(input.origin);
      const siteId = 'site-' + random(16,cryptoProvider);
      const secret = random(32,cryptoProvider);
      const hash = await digest(secret,cryptoProvider);
      const time = clock();
      const expiry = time + TTL;
      const [created, challenge] = await batch([
        bind(`INSERT INTO central_sites (id,tenant_id,canonical_origin,status,origin_verified)
          SELECT ?,?,?,'pending',0 WHERE ${MEMBERSHIP}
          ON CONFLICT(tenant_id,canonical_origin) DO NOTHING RETURNING id AS site_id`,
          [siteId,actor.tenantId,origin,...membershipArgs(actor)]),
        bind(`INSERT INTO central_pairing_challenges (site_id,tenant_id,subject,secret_hash,expires_at)
          VALUES ((SELECT s.id FROM central_sites AS s
            WHERE s.tenant_id=? AND s.canonical_origin=? AND ${PENDING} AND ${MEMBERSHIP}),?,?,?,?)
          ON CONFLICT(site_id) DO UPDATE SET
            subject=excluded.subject,secret_hash=excluded.secret_hash,expires_at=excluded.expires_at,
            consumed_at=NULL,created_at=CURRENT_TIMESTAMP
          WHERE central_pairing_challenges.tenant_id=excluded.tenant_id
            AND (central_pairing_challenges.consumed_at IS NOT NULL OR central_pairing_challenges.expires_at<=?)
          RETURNING site_id`,
          [actor.tenantId,origin,...membershipArgs(actor),actor.tenantId,actor.subject,hash,expiry,time]),
      ]);
      const createdRows = rows(created), challengeRows = rows(challenge);
      if (createdRows.length > 1 || challengeRows.length !== 1 ||
          typeof challengeRows[0].site_id !== 'string' || !ID.test(challengeRows[0].site_id) ||
          (createdRows.length === 1 && createdRows[0].site_id !== challengeRows[0].site_id)) fail();
      // Secret is returned only to the private browser-pairing controller,
      // never to an MCP tool, URL, repository, log or persistent credential.
      return Object.freeze({site_id:challengeRows[0].site_id,origin,secret,expires_at:expiry});
    },

    async complete(actorInput, input) {
      const actor = principal(actorInput);
      if (!exact(input,['site_id','origin','secret']) ||
          typeof input.site_id !== 'string' || !ID.test(input.site_id) ||
          typeof input.secret !== 'string' || !HEX.test(input.secret)) fail();
      const siteId = input.site_id;
      const origin = canonicalSiteOrigin(input.origin);
      if (origin !== input.origin) fail();
      const hash = await digest(input.secret,cryptoProvider);
      const started = clock();
      const query = `SELECT s.id AS site_id,c.expires_at FROM central_sites AS s
        JOIN central_pairing_challenges AS c ON c.site_id=s.id WHERE ${CHALLENGE}`;
      let pending;
      try {
        pending = await bind(query,challengeArgs(actor,siteId,origin,hash,started)).first();
      } catch { fail(); }
      if (!pending || pending.site_id !== siteId || !Number.isSafeInteger(pending.expires_at) ||
          pending.expires_at <= started || pending.expires_at > started+TTL) fail();
      const binding = Object.freeze({site_id:siteId,tenant_id:actor.tenantId,
        subject:actor.subject,origin,challenge_sha256:hash,expires_at:pending.expires_at});
      let proof;
      try { proof = await ownerProof(verifyOwner,binding); } catch { fail(); }
      const time = clock();
      // The proof is generated by the trusted verifier, NOT the requesting
      // user. Restrict the first implementation to fresh staging read proof.
      if (!exact(proof,[...Object.keys(binding),'administrator_approved','origin_verified',
          'read_verified','environment','scope','verified_at']) ||
          !Object.keys(binding).every(k=>proof[k]===binding[k]) ||
          proof.administrator_approved!==true || proof.origin_verified!==true ||
          proof.read_verified!==true || proof.environment!=='staging' ||
          proof.scope!=='wpconnector:read' || !Number.isSafeInteger(proof.verified_at) ||
          proof.verified_at<started || proof.verified_at>time ||
          time<started || time-started>5 || time>=pending.expires_at) fail();

      const [granted,activated,consumed] = await batch([
        bind(`INSERT INTO central_site_grants (site_id,tenant_id,subject,read_granted,write_granted)
          VALUES ((SELECT s.id FROM central_sites AS s JOIN central_pairing_challenges AS c
            ON c.site_id=s.id WHERE ${CHALLENGE} AND c.expires_at=?),?,?,1,0)
          RETURNING site_id`,
          [...challengeArgs(actor,siteId,origin,hash,time),pending.expires_at,actor.tenantId,actor.subject]),
        bind(`UPDATE central_sites SET status='active',origin_verified=1,verified_at=CURRENT_TIMESTAMP
          WHERE id=? AND tenant_id=? AND status='pending' AND origin_verified=0 AND revoked_at IS NULL
          RETURNING id AS site_id`,[siteId,actor.tenantId]),
        bind(`UPDATE central_pairing_challenges SET consumed_at=?
          WHERE site_id=? AND tenant_id=? AND subject=? AND secret_hash=? AND consumed_at IS NULL
          AND expires_at=? AND expires_at>?
          RETURNING site_id`,[time,siteId,actor.tenantId,actor.subject,hash,pending.expires_at,time]),
      ]);
      single(granted,siteId); single(activated,siteId); single(consumed,siteId);
      return Object.freeze({site_id:siteId,site_url:origin,access:'read'});
    },
  });
}
