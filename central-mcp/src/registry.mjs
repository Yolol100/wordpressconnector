import { AccessDenied, assertReadPrincipal, listVisibleSites, authorizeSiteRead } from './site-policy.mjs';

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
  )
ORDER BY s.id
LIMIT 100`;

export async function loadAuthorizedSites(db, actor) {
  assertReadPrincipal(actor);
  if (!db || typeof db.prepare !== 'function') {
    throw new AccessDenied('Site registry is unavailable');
  }
  const result = await db.prepare(SELECT_SITES).bind(actor.tenantId, actor.subject).all();
  if (!result || result.success === false || !Array.isArray(result.results) || result.results.length > 100) {
    throw new AccessDenied('Site registry returned an invalid response');
  }
  // SQL primary keys and LIMIT already guarantee this on a healthy D1
  // database. Do not select the first row or coerce a subject into a grant
  // key when a malformed adapter response violates those guarantees.
  const seen = new Set();
  for (const row of result.results) {
    if (!row || typeof row !== 'object' || Array.isArray(row) ||
        typeof row.id !== 'string' || typeof row.tenant_id !== 'string' ||
        typeof row.subject !== 'string' || seen.has(row.id)) {
      throw new AccessDenied('Site registry returned an invalid response');
    }
    seen.add(row.id);
  }
  return listVisibleSites(actor, result.results.map(row => ({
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
}

// Both planning and execution use the same current registry selection.
// Dispatch and disclosure retain their separate revocation checks.
export async function loadAuthorizedSiteRead(db, actor, siteId, action) {
  const sites = await loadAuthorizedSites(db, actor);
  const selected = sites.filter(site => site.site_id === siteId).map(site => ({
    id: site.site_id, tenantId: actor.tenantId, origin: site.site_url,
    status: 'active', originVerified: true,
    grants: {[actor.subject]: {read: true}},
  }));
  const plan = authorizeSiteRead(actor, selected, siteId, action);
  return {plan, origin: selected[0].origin};
}
