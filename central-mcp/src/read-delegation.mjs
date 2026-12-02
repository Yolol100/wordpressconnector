import { AccessDenied, authorizeSiteRead } from './site-policy.mjs';
import { loadAuthorizedSites } from './registry.mjs';

const ENDPOINT = 'https://site-read-broker.internal/v1/read';
const MAX_BYTES = 65536;
const ID = /^[a-zA-Z0-9][a-zA-Z0-9_-]{2,79}$/;

const IDENTITY_FIELDS = ['WPLANG', 'blogdescription', 'blogname', 'timezone_string'];
const BUILDER_FIELDS = ['gutenberg', 'elementor', 'elementor_pro', 'woocommerce', 'acf', 'yoast', 'wordpress_abilities'];
const exact = (value, keys) => value !== null && typeof value === 'object' &&
  !Array.isArray(value) && Object.keys(value).length === keys.length && keys.every(k => Object.hasOwn(value, k));

// A private broker is necessary but does not relax the central disclosure contract.
function validDelegatedResult(action, result) {
  if (action === 'site.identity.inspect') {
    return exact(result, ['fields', 'fingerprint']) && exact(result.fields, IDENTITY_FIELDS) &&
      IDENTITY_FIELDS.every(k => typeof result.fields[k] === 'string' && result.fields[k].length <= 1024) &&
      typeof result.fingerprint === 'string' && /^[a-f0-9]{64}$/.test(result.fingerprint);
  }
  if (action === 'connector.discover') {
    return exact(result, ['environment', 'builders']) && result.environment === 'staging' &&
      exact(result.builders, BUILDER_FIELDS) && BUILDER_FIELDS.every(k => typeof result.builders[k] === 'boolean');
  }
  return false;
}

// The broker must be a separately configured private Worker service binding.
// It must independently verify current membership, site grant, origin and
// per-site WordPress credentials before contacting the exact WordPress MCP
// endpoint. The central OAuth token is never forwarded. No public URL fallback.
export async function executeDelegatedRead(db, broker, actor, siteId, action) {
  if (!broker || typeof broker.fetch !== 'function' ||
      typeof actor?.tenantId !== 'string' || !ID.test(actor.tenantId) ||
      typeof actor?.subject !== 'string' || !ID.test(actor.subject) ||
      typeof siteId !== 'string' || !ID.test(siteId)) {
    throw new AccessDenied('Site read delegation unavailable');
  }
  const controller = new AbortController();
  let timer;
  const deadline = new Promise((_, reject) => {
    timer = setTimeout(() => {
      controller.abort();
      reject(new AccessDenied('Site read delegation timed out'));
    }, 5000);
  });
  const run = async () => {
    const sites = await loadAuthorizedSites(db, actor);
    const selected = sites.filter(site => site.site_id === siteId).map(site => ({
      id: site.site_id, tenantId: actor.tenantId, origin: site.site_url,
      status: 'active', originVerified: true,
      grants: {[actor.subject]: {read: true}},
    }));
    const plan = authorizeSiteRead(actor, selected, siteId, action);
    const envelope = {
      tenant_id: actor.tenantId, subject: actor.subject,
      origin: selected[0].origin, ...plan,
    };
    controller.signal.throwIfAborted();
    const response = await broker.fetch(new Request(ENDPOINT, {
      method: 'POST', redirect: 'manual', signal: controller.signal,
      headers: {'content-type': 'application/json', accept: 'application/json'},
      body: JSON.stringify(envelope),
    }));
    if (controller.signal.aborted) {
      if (response instanceof Response && response.body) void response.body.cancel().catch(() => {});
      controller.signal.throwIfAborted();
    }
    if (!(response instanceof Response) || response.status !== 200 ||
        response.redirected || !response.body ||
        !/^application\/json(?:\s*;|$)/i.test(response.headers.get('content-type') ?? '')) {
      if (response instanceof Response && response.body) void response.body.cancel().catch(() => {});
      throw new AccessDenied('Site read delegation failed');
    }
    const reader = response.body.getReader();
    const chunks = [];
    let size = 0;
    const abort = () => { void reader.cancel().catch(() => {}); };
    controller.signal.addEventListener('abort', abort, {once: true});
    try {
      while (true) {
        const {done, value} = await reader.read();
        controller.signal.throwIfAborted();
        if (done) break;
        size += value.byteLength;
        if (size > MAX_BYTES) throw new AccessDenied('Site response too large');
        chunks.push(value);
      }
    } finally {
      controller.signal.removeEventListener('abort', abort);
      void reader.cancel().catch(() => {});
      reader.releaseLock();
    }
    const bytes = new Uint8Array(size);
    let offset = 0;
    for (const chunk of chunks) { bytes.set(chunk, offset); offset += chunk.byteLength; }
    const data = JSON.parse(new TextDecoder('utf-8', {fatal: true}).decode(bytes));
    const expected = ['action', 'ok', 'origin', 'result', 'site_id', 'subject', 'tenant_id'];
    if (!data || typeof data !== 'object' || Array.isArray(data) ||
        Object.keys(data).sort().join(',') !== expected.join(',') ||
        data.ok !== true || data.site_id !== siteId || data.action !== action ||
        data.tenant_id !== actor.tenantId || data.subject !== actor.subject ||
        data.origin !== envelope.origin || !validDelegatedResult(action, data.result)) {
      throw new AccessDenied('Site response identity mismatch');
    }
    // A revocation during the broker call must prevent disclosure to the caller.
    controller.signal.throwIfAborted();
    const current = (await loadAuthorizedSites(db, actor)).filter(site => site.site_id === siteId);
    controller.signal.throwIfAborted();
    if (current.length !== 1 || current[0].site_url !== envelope.origin) {
      throw new AccessDenied('Site grant no longer valid');
    }
    return {site_id: siteId, action, executed: true, result: data.result};
  };
  try {
    return await Promise.race([run(), deadline]);
  } catch {
    throw new AccessDenied('Site read delegation failed');
  } finally {
    clearTimeout(timer);
  }
}
