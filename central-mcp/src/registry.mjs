import { AccessDenied, SiteNotFound, READ_ACTIONS, assertReadPrincipal, isIdentifier, canonicalSiteOrigin, listVisibleSites, authorizeSiteRead } from './site-policy.mjs';

const SELECT_SITES = `
SELECT s.id, s.tenant_id, s.canonical_origin, s.label,
       s.status, s.origin_verified, s.revoked_at,
       g.subject, g.read_granted, g.revoked_at AS grant_revoked_at
FROM central_sites AS s
JOIN central_site_grants AS g
  ON s.id = g.site_id AND s.tenant_id = g.tenant_id
WHERE s.tenant_id = ? AND g.subject = ?
  AND s.revoked_at IS NULL AND g.revoked_at IS NULL
  AND s.status = 'active' AND s.origin_verified = 1 AND g.read_granted = 1
  AND EXISTS (
    SELECT 1 FROM central_identity_links AS l
    WHERE l.provider = 'github' AND l.provider_subject = g.subject
      AND l.tenant_id = s.tenant_id AND l.subject = g.subject
      AND l.status = 'active' AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL
  )`;

// A listing is bounded independently of a particular site's authorization.
// Exact reads use the same predicates and bind the requested site ID.
const LIST_SITES = SELECT_SITES + '\nORDER BY s.id\nLIMIT 100';
const SELECT_SITE = SELECT_SITES + '\nAND s.id = ?\nLIMIT 2';
const SELECT_ORIGIN = SELECT_SITES + '\nAND s.canonical_origin = ?\nLIMIT 2';
const PAGE_SITES = SELECT_SITES + '\nAND s.id COLLATE BINARY > ?\nORDER BY s.id COLLATE BINARY\nLIMIT 101';

async function queryAuthorizedSites(db, actor, siteId, after, origin) {
  assertReadPrincipal(actor);
  if (!db || typeof db.prepare !== 'function') {
    throw new AccessDenied('Site registry is unavailable');
  }
  const byOrigin = origin !== undefined;
  const targeted = siteId !== undefined || byOrigin;
  const paged = after !== undefined;
  const params = [actor.tenantId, actor.subject];
  if (targeted) params.push(byOrigin ? origin : siteId);
  else if (paged) params.push(after);
  const result = await db.prepare(byOrigin ? SELECT_ORIGIN : targeted ? SELECT_SITE : paged ? PAGE_SITES : LIST_SITES).bind(...params).all();
  if (!result || result.success === false || !Array.isArray(result.results) || result.results.length > (targeted ? 1 : paged ? 101 : 100)) {
    throw new AccessDenied('Site registry returned an invalid response');
  }
  // SQL primary keys and LIMIT already guarantee this on a healthy D1
  // database. Do not select the first row or coerce a subject into a grant
  // key when a malformed adapter response violates those guarantees.
  const seen = new Set();
  let previous = after;
  for (const row of result.results) {
    if (!row || typeof row !== 'object' || Array.isArray(row) ||
        typeof row.id !== 'string' || typeof row.tenant_id !== 'string' ||
        typeof row.subject !== 'string' || seen.has(row.id) || (byOrigin ? row.canonical_origin !== origin : targeted && row.id !== siteId)) {
      throw new AccessDenied('Site registry returned an invalid response');
    }
    if (paged && (!isIdentifier(row.id) || row.id <= previous)) {
      throw new AccessDenied('Site registry returned an invalid page');
    }
    previous = row.id;
    seen.add(row.id);
  }
  const visible = listVisibleSites(actor, result.results.map(row => ({
    id: row.id,
    tenantId: row.tenant_id,
    origin: row.canonical_origin,
    label: row.label,
    status: row.status,
    originVerified: row.origin_verified === 1,
    revokedAt: row.revoked_at,
    grants: {
      [row.subject]: {
        read: row.read_granted === 1,
        revokedAt: row.grant_revoked_at,
      },
    },
  })));
  // Never emit a cursor derived from an ineligible or malformed row.
  if ((paged || byOrigin) && visible.length !== result.results.length) {
    throw new AccessDenied('Site registry returned an invalid page');
  }
  return visible;
}

export async function loadAuthorizedSitesPage(db, actor, cursor) {
  if (cursor !== undefined && !isIdentifier(cursor)) throw new AccessDenied('Invalid site cursor');
  const sites = await queryAuthorizedSites(db, actor, undefined, cursor ?? '');
  // One lookahead row detects the next page without returning it.
  const page = {sites: sites.slice(0, 100)};
  if (sites.length > 100) page.next_cursor = page.sites[99].site_id;
  return page;
}

// Resolve an exact HTTPS origin using the existing tenant/origin unique index.
// No network request, wildcard search or new grant is made. Unknown and
// unauthorized origins deliberately have the same empty response.
export async function loadAuthorizedSitesByOrigin(db, actor, siteUrl) {
  const origin = canonicalSiteOrigin(siteUrl);
  const sites = await queryAuthorizedSites(db, actor, undefined, undefined, origin);
  return {sites};
}

export async function loadAuthorizedSites(db, actor) {
  return queryAuthorizedSites(db, actor);
}

export async function loadAuthorizedSite(db, actor, siteId) {
  if (!isIdentifier(siteId)) throw new AccessDenied('Invalid site identifier');
  const [site] = await queryAuthorizedSites(db, actor, siteId);
  if (!site) throw new SiteNotFound();
  return site;
}

// Both planning and execution use the same current registry selection.
// Dispatch and disclosure retain their separate revocation checks.
export async function loadAuthorizedSiteRead(db, actor, siteId, action) {
  if (!READ_ACTIONS.includes(action)) throw new AccessDenied('Unsupported read action');
  const site = await loadAuthorizedSite(db, actor, siteId);
  const plan = authorizeSiteRead(actor, [{
    id: site.site_id, tenantId: actor.tenantId, origin: site.site_url,
    status: 'active', originVerified: true,
    grants: {[actor.subject]: {read: true}},
  }], siteId, action);
  return {plan, origin: site.site_url};
}
