import { AccessDenied } from './site-policy.mjs';
import {MANAGED_READ,matchesReadEnvironment,readProfile} from './native-read-profile.mjs';
import { loadAuthorizedSite, loadAuthorizedSiteRead } from './registry.mjs';
import { boundedJson, READ_INGRESS, IDENTITY_FIELDS, BUILDER_FIELDS } from './site-read-broker.mjs';
import { exact } from './wordpress-oauth-contract.mjs';

const MAX_BYTES = 65536;
const ID = /^[a-zA-Z0-9][a-zA-Z0-9_-]{2,79}$/;

// A private broker is necessary but does not relax the central disclosure contract.
function validDelegatedResult(action, result, profile) {
  if (action === 'site.identity.inspect') {
    return exact(result, ['fields', 'fingerprint']) && exact(result.fields, IDENTITY_FIELDS) &&
      IDENTITY_FIELDS.every(k => typeof result.fields[k] === 'string' && result.fields[k].length <= 1024) &&
      typeof result.fingerprint === 'string' && /^[a-f0-9]{64}$/.test(result.fingerprint);
  }
  if (action === 'connector.discover') {
    // The broker narrows the result against the profile's own environment
    // (site-read-broker narrowResult). The gateway must expect that same
    // environment: hardcoding 'staging' for every non-managed profile made
    // discover structurally impossible for production-read sites, whose
    // WordPress environment is 'production'. Managed read accepts the actual
    // Core environment of the verified site.
    const expected = profile === MANAGED_READ ? MANAGED_READ : readProfile(profile).environment;
    return exact(result, ['environment', 'builders']) && matchesReadEnvironment(expected, result.environment) &&
      exact(result.builders, BUILDER_FIELDS) && BUILDER_FIELDS.every(k => typeof result.builders[k] === 'boolean');
  }
  return false;
}

// The broker must be a separately configured private Worker service binding.
// It must independently verify current membership, site grant, origin and
// per-site WordPress credentials before contacting the exact WordPress MCP
// endpoint. The central OAuth token is never forwarded. No public URL fallback.
export async function executeDelegatedRead(db, broker, actor, siteId, action, profile) {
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
    const {plan, origin} = await loadAuthorizedSiteRead(db, actor, siteId, action);
    const envelope = {
      tenant_id: actor.tenantId, subject: actor.subject, origin, ...plan,
    };
    controller.signal.throwIfAborted();
    const response = await broker.fetch(new Request(READ_INGRESS, {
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
    const data = await boundedJson(response, MAX_BYTES, controller.signal);
    const expected = ['action', 'ok', 'origin', 'result', 'site_id', 'subject', 'tenant_id'];
    if (!exact(data, expected) ||
        data.ok !== true || data.site_id !== siteId || data.action !== action ||
        data.tenant_id !== actor.tenantId || data.subject !== actor.subject ||
        data.origin !== envelope.origin || !validDelegatedResult(action, data.result, profile)) {
      throw new AccessDenied('Site response identity mismatch');
    }
    // A revocation during the broker call must prevent disclosure to the caller.
    controller.signal.throwIfAborted();
    const current = await loadAuthorizedSite(db, actor, siteId);
    controller.signal.throwIfAborted();
    if (current.site_url !== envelope.origin) {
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
