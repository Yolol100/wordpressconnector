import { AccessDenied, isIdentifier, canonicalSiteOrigin } from './site-policy.mjs';
import { loadAuthorizedSite } from './registry.mjs';

export const DRAFT_TITLE_SCOPE = 'sites:draft-title';
const TITLE = /^[^<>\u0000-\u001f\u007f\u202a-\u202e\u2066-\u2069]+$/u;
const REQUEST_ID = /^[A-Za-z0-9_-]{12,80}$/;

function exactKeys(value, keys) {
  return value !== null && typeof value === 'object' && !Array.isArray(value) &&
    Object.keys(value).length === keys.length && keys.every(k => Object.hasOwn(value, k));
}

export function draftTitleAvailable(env) {
  if (env?.SITE_DRAFT_TITLE_ENABLED !== '1' ||
      typeof env?.SITE_DRAFT_TITLE_BROKER?.draftTitle !== 'function') return false;
  try {
    return canonicalSiteOrigin(env.SITE_DRAFT_TITLE_ORIGIN) === env.SITE_DRAFT_TITLE_ORIGIN;
  } catch {
    return false;
  }
}

export async function delegateDraftTitle(env, actor, input) {
  if (!draftTitleAvailable(env) || actor?.verified !== true ||
      !isIdentifier(actor.tenantId) || !isIdentifier(actor.subject) ||
      !Array.isArray(actor.scopes) || !actor.scopes.includes(DRAFT_TITLE_SCOPE)) {
    throw new AccessDenied('Draft title access is unavailable');
  }
  if (!exactKeys(input, ['site_id', 'post_id', 'request_id', 'title', 'mode']) ||
      !isIdentifier(input.site_id) || !Number.isSafeInteger(input.post_id) || input.post_id < 1 ||
      typeof input.request_id !== 'string' || !REQUEST_ID.test(input.request_id) ||
      typeof input.title !== 'string' || input.title.length > 160 || !TITLE.test(input.title) ||
      input.title.trim() !== input.title || !['preview', 'apply'].includes(input.mode)) {
    throw new AccessDenied('Invalid draft title request');
  }
  const req = Object.freeze({...input});
  const select = async () => {
    const site = await loadAuthorizedSite(env.REGISTRY, actor, req.site_id);
    if (site.site_url !== env.SITE_DRAFT_TITLE_ORIGIN) {
      throw new AccessDenied('Site does not match the pinned origin');
    }
    return site.site_url;
  };
  const origin = await select();
  const wanted = req.mode === 'preview' ? 'preview' : 'verified';
  // The private broker independently checks site consent, verified draft state,
  // separate transaction approval and WP capability before any apply operation.
  // The gateway never forwards the OAuth bearer or accepts a caller-chosen URL.
  let result;
  try {
    result = await env.SITE_DRAFT_TITLE_BROKER.draftTitle({
      tenant_id: actor.tenantId, subject: actor.subject, origin, ...req,
    });
    if (!exactKeys(result, ['tenant_id', 'subject', 'site_id', 'origin', 'post_id', 'request_id', 'state']) ||
        result.tenant_id !== actor.tenantId || result.subject !== actor.subject ||
        result.site_id !== req.site_id || result.origin !== origin || result.post_id !== req.post_id ||
        result.request_id !== req.request_id || result.state !== wanted) {
      throw new Error('Invalid broker result');
    }
    if (await select() !== origin) throw new Error('Grant changed');
  } catch {
    if (req.mode === 'apply') throw new AccessDenied('Write outcome unverified; do not retry automatically');
    throw new AccessDenied('Draft title access is unavailable');
  }
  return {state: wanted, post_id: req.post_id, request_id: req.request_id};
}
