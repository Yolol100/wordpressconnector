/* Limit the actual incoming consent body, not just a client-provided header.
 * The OAuth provider still validates the opaque handle, cookie and consent.
 */
const MAX_BYTES = 4096;

async function cancelBody(body) {
  try { await body?.cancel(); } catch { /* Best-effort cleanup. */ }
}

export async function readConsentForm(request, {allowSameOriginNavigation = false} = {}) {
  const mediaType = (request.headers.get('content-type') ?? '').split(';', 1)[0].trim().toLowerCase();
  const fetchSite = request.headers.get('sec-fetch-site');
  const fetchMode = request.headers.get('sec-fetch-mode');
  const verifiedSameOriginNavigation = allowSameOriginNavigation && fetchSite === 'same-origin' && fetchMode === 'navigate';
  const declared = request.headers.get('content-length');
  let invalidStatus = 0;
  if (request.method !== 'POST') invalidStatus = 405;
  else if (mediaType !== 'application/x-www-form-urlencoded') invalidStatus = 415;
  else if (declared !== null && (!/^\d+$/.test(declared) || !Number.isSafeInteger(Number(declared)))) invalidStatus = 400;
  else if (declared !== null && Number(declared) > MAX_BYTES) invalidStatus = 413;
  else if (request.headers.has('sec-fetch-site') && !verifiedSameOriginNavigation) invalidStatus = 403;
  else if (fetchMode !== null && fetchMode !== 'navigate' && verifiedSameOriginNavigation) invalidStatus = 403;
  else if (!request.body || typeof request.body.getReader !== 'function') invalidStatus = 400;
  if (invalidStatus) {
    await cancelBody(request.body);
    return {status: invalidStatus};
  }

  const reader = request.body.getReader();
  let bytes = 0;
  let text = '';
  try {
    const decoder = new TextDecoder('utf-8', {fatal: true});
    for (;;) {
      const {done, value} = await reader.read();
      if (done) break;
      bytes += value.byteLength;
      if (bytes > MAX_BYTES) {
        await cancelBody(reader);
        return {status: 413};
      }
      text += decoder.decode(value, {stream: true});
    }
    text += decoder.decode();
    if (declared !== null && Number(declared) !== bytes) return {status: 400};
  } catch {
    await cancelBody(reader);
    return {status: 400};
  } finally {
    reader.releaseLock();
  }

  // Do not silently select the first of conflicting consent fields.
  const fields = new URLSearchParams(text);
  const handles = fields.getAll('handle');
  const decisions = fields.getAll('decision');
  if ([...fields.keys()].length !== 2 || handles.length !== 1 || decisions.length !== 1 ||
      !handles[0] || !['approve', 'deny'].includes(decisions[0])) return {status: 400};
  return {status: 200, handle: handles[0], decision: decisions[0]};
}
