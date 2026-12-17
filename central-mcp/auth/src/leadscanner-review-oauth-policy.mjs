// Dedicated, default-off staging-only capability for Leadscanner human review.
// It deliberately uses a separate OAuth client and a narrow scope; it never
// reuses WordPress management scopes or changes the default resource policy.
import {STAGING} from '../../staging-config.mjs';

export const LEADSCANNER_REVIEW_SCOPE = 'leads:commercial-review';
const CLIENT_ID = /^https:\/\/[A-Za-z0-9.-]+\/[A-Za-z0-9._~!$&'()*+,;=:@%/-]+$/;

function exactReviewScope(scope) {
  return Array.isArray(scope) && scope.length === 2 &&
    scope.includes('sites:read') && scope.includes(LEADSCANNER_REVIEW_SCOPE);
}

export function leadscannerReviewOAuthPolicy(env, base) {
  const flag = env.LEADSCANNER_REVIEW_ENABLED;
  if (flag !== undefined && flag !== '0' && flag !== '1') {
    throw new Error('Invalid Leadscanner review flag');
  }
  const enabled = flag === '1';
  const client = env.LEADSCANNER_REVIEW_CLIENT_ID;
  if (enabled) {
    if (env.DEPLOYMENT_MODE !== 'staging' ||
        env.ISSUER !== STAGING.issuer ||
        env.MCP_SERVER_URL !== STAGING.resource ||
        env.TENANT_ID !== STAGING.tenant ||
        typeof client !== 'string' || client.length > 2048 ||
        !CLIENT_ID.test(client) ||
        client === env.SITE_ENROLLMENT_CLIENT_ID ||
        client === env.OUTBOUND_FIRST_BROWSER_CLIENT_ID ||
        client === env.SITE_DIRECT_DRAFT_TITLE_CLIENT_ID ||
        client === env.SITE_DIRECT_MANAGEMENT_CLIENT_ID ||
        client === env.OUTBOUND_FILE_CANARY_CLIENT_ID ||
        client === env.OUTBOUND_MANAGEMENT_READ_CLIENT_ID ||
        client === env.OUTBOUND_MANAGEMENT_WRITE_CLIENT_ID ||
        client === env.OUTBOUND_MANAGEMENT_EXECUTION_CLIENT_ID) {
      throw new Error('Unapproved Leadscanner review client');
    }
  } else if (client !== undefined && client !== '') {
    throw new Error('Leadscanner review client configured while capability is disabled');
  }

  function accept(request) {
    const scopes = request?.scope;
    if (!Array.isArray(scopes) || !scopes.includes(LEADSCANNER_REVIEW_SCOPE)) {
      return base.accept(request);
    }
    return enabled &&
      request.resource === STAGING.resource &&
      request.clientId === client &&
      exactReviewScope(scopes);
  }

  function exchange({clientId, subjectClientId, grantType, scope, requestedScope, resource}) {
    const mentionsReview = [scope, requestedScope].some(
      value => Array.isArray(value) && value.includes(LEADSCANNER_REVIEW_SCOPE)
    );
    if (!mentionsReview) return base.exchange({clientId, subjectClientId, grantType, scope, requestedScope, resource});
    return enabled &&
      clientId === client && subjectClientId === client &&
      grantType === 'authorization_code' &&
      resource === STAGING.resource &&
      exactReviewScope(scope) && exactReviewScope(requestedScope);
  }

  return {
    ...base,
    enabled,
    options: enabled ? {
      ...base.options,
      scopesSupported: [...base.options.scopesSupported, LEADSCANNER_REVIEW_SCOPE],
    } : base.options,
    accept,
    exchange,
  };
}
