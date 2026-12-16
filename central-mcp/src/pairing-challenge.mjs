import {approvedOrigins,approvedOrigin} from './staging-origins.mjs';
import {readProfile,PRODUCTION_READ,MANAGED_READ,matchesReadEnvironment} from './native-read-profile.mjs';
// Private enrollment coordinator. Not an MCP tool or public HTTP endpoint.
// verifyOwner MUST be supplied by a separately authenticated site-consent and
// pinned-origin verifier. Never take this dependency or its result from a
// browser/model request. No credential or raw challenge is stored in D1.
import { AccessDenied, assertReadPrincipal, canonicalSiteOrigin } from './site-policy.mjs';
import { boundedJson, OWNER_PROOF_INGRESS } from './site-read-broker.mjs';
import { exact, record, digestHex } from './wordpress-oauth-contract.mjs';
import {controlPlaneProfile} from '../control-plane-profile.mjs';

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
const hex = bytes => Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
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
export function createSitePairing({db, verifyOwner, now = () => Math.floor(Date.now()/1000), cryptoProvider = globalThis.crypto, profile} = {}) {
  const expectedEnvironment=readProfile(profile).environment;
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
      const hash = await digestHex(secret,cryptoProvider);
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
      const hash = await digestHex(input.secret,cryptoProvider);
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
      // user. Restrict enrollment to fresh read proof for the selected control-plane profile.
      if (!exact(proof,[...Object.keys(binding),'administrator_approved','origin_verified',
          'read_verified','environment','scope','verified_at']) ||
          !Object.keys(binding).every(k=>proof[k]===binding[k]) ||
          proof.administrator_approved!==true || proof.origin_verified!==true ||
          proof.read_verified!==true || !matchesReadEnvironment(expectedEnvironment,proof.environment) ||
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

/**
 * Adapter for the resource Worker's PRIVATE named entrypoint only.
 * The existing authenticated read resource and broker are reused. A public
 * sites:read token alone cannot invoke this entrypoint. An active membership,
 * explicit private binding/flag and independently verified owner approval
 * remain mandatory; no site grant may be inferred from installation.
 */
export function createPrivateEnrollment(env) {
  const control=controlPlaneProfile(env);
  if(!env || env.SITE_ENROLLMENT_ENABLED!=='1' || !control ||
      typeof env.AUTH_SERVER?.validateToken!=='function' ||
      typeof env.SITE_READ_BROKER?.fetch!=='function' ||
      typeof env.REGISTRY?.prepare!=='function' || typeof env.REGISTRY?.batch!=='function') fail();
  const selected=readProfile(env.SITE_ENROLLMENT_PROFILE);
  const production=selected.id===PRODUCTION_READ;
  const strict=production||selected.id===MANAGED_READ;
  if(strict&&(typeof env.SITE_ENROLLMENT_CLIENT_ID!=='string'||!env.SITE_ENROLLMENT_CLIENT_ID))fail();
  const origins=!strict&&env.SITE_ENROLLMENT_ORIGINS===undefined?null:approvedOrigins(env.SITE_ENROLLMENT_ORIGIN,env.SITE_ENROLLMENT_ORIGINS,production);
  function profileInput(input,fields){
    if(!strict){
      if(origins)approvedOrigin(input?.origin,origins);
      return input;
    }
    if(!exact(input,[...fields,'profile'])||input.profile!==selected.id)fail();
    approvedOrigin(input.origin,origins);
    return Object.fromEntries(fields.map(key=>[key,input[key]]));
  }
  async function authenticate(token) {
    if(typeof token!=='string'||token.length<20||token.length>4096||/[\s\x00-\x1f\x7f]/.test(token))fail();
    let validated;
    try { validated=await env.AUTH_SERVER.validateToken(control.resource,token); } catch { fail(); }
    if(!record(validated)||validated.audience!==control.resource||
        !record(validated.props)||validated.props.tenantId!==control.tenant||
        typeof validated.props.userId!=='string'||!/^[1-9][0-9]{2,19}$/.test(validated.props.userId)||
        validated.userId!==validated.props.userId||!Array.isArray(validated.scope)||
        !validated.scope.includes('sites:read')||typeof validated.clientId!=='string'||
        !validated.clientId||validated.clientId.length>2048||
        (strict&&validated.clientId!==env.SITE_ENROLLMENT_CLIENT_ID))fail();
    return Object.freeze({actor:Object.freeze({verified:true,tenantId:control.tenant,
      subject:validated.userId,scopes:Object.freeze(['sites:read'])}),clientId:validated.clientId});
  }
  function coordinator(token,initial) {
    return createSitePairing({db:env.REGISTRY,profile:selected.id,verifyOwner:async(binding,signal)=>{
      signal.throwIfAborted();
      // No central bearer or raw challenge is passed to the private site broker.
      const response=await env.SITE_READ_BROKER.fetch(new Request(OWNER_PROOF_INGRESS,{
        method:'POST',redirect:'manual',signal,headers:{'content-type':'application/json',
          accept:'application/json','cache-control':'no-store'},body:JSON.stringify(binding)}));
      if(signal.aborted||!(response instanceof Response)||response.status!==200||response.redirected){
        if(response instanceof Response&&response.body)void response.body.cancel().catch(()=>{});
        fail();
      }
      const proof=await boundedJson(response,4096,signal);
      signal.throwIfAborted();
      // Revalidate the same central grant after the slow owner proof. The
      // coordinator's transactional membership predicate is checked again.
      const current=await authenticate(token);
      signal.throwIfAborted();
      if(current.actor.subject!==initial.actor.subject||current.clientId!==initial.clientId)fail();
      return proof;
    }});
  }
  return Object.freeze({
    async reserve(token,input){
      const identity=await authenticate(token);
      return coordinator(token,identity).reserve(identity.actor,profileInput(input,['origin']));
    },
    async complete(token,input){
      const identity=await authenticate(token);
      return coordinator(token,identity).complete(identity.actor,profileInput(input,['site_id','origin','secret']));
    },
  });
}
