// Preserve earlier enrollment-client exclusions when switching transport profiles.
// IDs are public registration references, never credentials.
const idPattern=/^[A-Za-z0-9_-]{12,128}$/;
export function parseRetiredEnrollmentClients(value) {
  if(value===undefined)return [];
  if(typeof value!=='string'||value.length>8192)throw Error('Invalid retired enrollment clients');
  const ids=JSON.parse(value);
  if(!Array.isArray(ids)||ids.length>64||ids.some(id=>typeof id!=='string'||!idPattern.test(id))||
     new Set(ids).size!==ids.length)throw Error('Invalid retired enrollment clients');
  return ids;
}
export function isRetiredEnrollmentClient(env,id) {
  const retired=parseRetiredEnrollmentClients(env?.SITE_RETIRED_ENROLLMENT_CLIENT_IDS);
  return typeof id==='string'&&(retired.includes(id)||id===env?.SITE_RETIRED_ENROLLMENT_CLIENT_ID||
    (env?.SITE_ENROLLMENT_ENABLED!=='1'&&id===env?.SITE_ENROLLMENT_CLIENT_ID));
}
