// Private browser-only central site-write approval. A read token authenticates
// the pinned owner; it never grants writes. The trusted auth Worker must consume
// an explicit same-origin, one-use consent form before calling confirm.
import {STAGING,managementExecutionConfiguredTargetAllowed,managementExplicitApprovalRequired} from '../staging-config.mjs';
import {managementOriginProofSql,managementWriteGrantedSql} from './management-site-consent.mjs';
import {AccessDenied,assertReadPrincipal} from './site-policy.mjs';
import {managementExecutionReady} from './outbound-management-execution.mjs';
import {loadAuthorizedSitesByOrigin} from './registry.mjs';

const deny=()=>new AccessDenied('Central owner approval unavailable');
const now=()=>Math.floor(Date.now()/1000);
const hex=(s,n)=>typeof s==='string'&&s.length===n&&/^[a-f0-9]+$/.test(s);
const validActions=a=>Array.isArray(a)&&a.length<=600&&new Set(a).size===a.length&&
  a.every(x=>typeof x==='string'&&/^[a-z0-9][a-z0-9._-]{1,159}$/.test(x))&&JSON.stringify(a).length<=10000;
const eligible=s=>s.local!==null&&s.local.actions.includes('connector.batch')&&s.local.actions.includes('site.identity.update');

export function managementOwnerGrantReady(env,origin){
  return managementExecutionReady(env)&&managementExecutionConfiguredTargetAllowed(env,origin);
}
export function validManagementOwnerSnapshot(s,origin){
  return s&&typeof s==='object'&&!Array.isArray(s)&&Object.keys(s).length===5&&
    s.origin===origin&&typeof s.site_id==='string'&&/^site-[a-f0-9]{32}$/.test(s.site_id)&&
    hex(s.binding_id,32)&&typeof s.write_granted==='boolean'&&
    (s.local===null||(s.local&&typeof s.local==='object'&&!Array.isArray(s.local)&&Object.keys(s.local).length===3&&
      hex(s.local.epoch,64)&&Number.isSafeInteger(s.local.expires_at)&&s.local.expires_at>0&&validActions(s.local.actions)));
}
async function current(env,actor,origin){
  assertReadPrincipal(actor);
  if(!managementOwnerGrantReady(env,origin)||actor.tenantId!==STAGING.tenant||
     actor.tenantId!==env.OUTBOUND_FIRST_TENANT||actor.subject!==env.OUTBOUND_FIRST_OWNER)throw deny();
  const {sites}=await loadAuthorizedSitesByOrigin(env.REGISTRY,actor,origin);
  if(sites.length!==1||sites[0].site_url!==origin)throw deny();
  const t=now();
  const row=await env.REGISTRY.prepare(`SELECT b.id AS binding_id,b.site_id,CASE WHEN ${managementWriteGrantedSql(env,origin)} THEN 1 ELSE 0 END AS write_granted,g.epoch,g.expires_at,g.actions
    FROM outbound_current_bindings b
    JOIN central_site_grants s ON s.site_id=b.site_id AND s.tenant_id=b.tenant_id AND s.subject=b.subject
    LEFT JOIN outbound_management_read_grants g ON g.binding_id=b.id AND g.active=1 AND g.expires_at>? AND g.last_ts>=?
    WHERE b.tenant_id=? AND b.subject=? AND b.site_id=? AND b.origin=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,origin)}`)
    .bind(t,t-1800,actor.tenantId,actor.subject,sites[0].site_id,origin).first();
  if(!row||![0,1].includes(row.write_granted))throw deny();
  const snapshot={origin,site_id:row.site_id,binding_id:row.binding_id,write_granted:row.write_granted===1,
    local:row.epoch===null?null:{epoch:row.epoch,expires_at:row.expires_at,actions:JSON.parse(row.actions)}};
  if(!validManagementOwnerSnapshot(snapshot,origin))throw deny();
  return snapshot;
}
export async function previewManagementOwnerGrant(env,actor,origin){
  return current(env,actor,origin);
}
export async function confirmManagementOwnerGrant(env,actor,origin,snapshot){
  // The snapshot is supplied only by the authenticated browser's encrypted
  // one-use session. Recheck exact binding, active owner and signed action set.
  if(!validManagementOwnerSnapshot(snapshot,origin))throw deny();
  const present=await current(env,actor,origin),target=snapshot.write_granted?0:1;
  if(present.site_id!==snapshot.site_id||present.binding_id!==snapshot.binding_id||
     present.write_granted!==snapshot.write_granted)throw deny();
  const t=now();
  if(target===1&&(!eligible(snapshot)||!eligible(present)||snapshot.local.expires_at<=t||
    JSON.stringify(snapshot.local)!==JSON.stringify(present.local)))throw deny();
  const local=target===1?snapshot.local:null;
  const manual=managementExplicitApprovalRequired(env,origin);
  const grantState=manual?`CASE WHEN write_granted=1 AND EXISTS(SELECT 1 FROM outbound_management_read_grants g
    WHERE g.binding_id=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=?
    AND manual_write_binding_epoch=g.binding_id||':'||g.epoch) THEN 1 ELSE 0 END`:'write_granted';
  const row=await env.REGISTRY.prepare(`UPDATE central_site_grants SET write_granted=?${manual?',manual_write_binding_epoch=?':''}
    WHERE site_id=? AND tenant_id=? AND subject=? AND read_granted=1 AND revoked_at IS NULL AND ${grantState}=?
    AND EXISTS(SELECT 1 FROM outbound_current_bindings b WHERE b.id=? AND b.site_id=central_site_grants.site_id
      AND b.tenant_id=central_site_grants.tenant_id AND b.subject=central_site_grants.subject AND b.origin=? AND ${managementOriginProofSql(env,origin)})
    ${target===1?`AND EXISTS(SELECT 1 FROM outbound_management_read_grants g WHERE g.binding_id=? AND g.epoch=?
      AND g.active=1 AND g.expires_at=? AND g.expires_at>? AND g.last_ts>=? AND g.actions=?)`:''}
    RETURNING write_granted`)
    .bind(target,...(manual?[local?snapshot.binding_id+':'+local.epoch:null]:[]),snapshot.site_id,actor.tenantId,actor.subject,
      ...(manual?[snapshot.binding_id,t,t-1800]:[]),1-target,snapshot.binding_id,origin,
      ...(target===1?[snapshot.binding_id,local.epoch,local.expires_at,t,t-1800,JSON.stringify(local.actions)]:[])).first();
  if(row?.write_granted!==target)throw deny();
  const after=await current(env,actor,origin);
  if(after.site_id!==snapshot.site_id||after.binding_id!==snapshot.binding_id||after.write_granted!==(target===1))throw deny();
  return {origin,site_id:after.site_id,write_granted:after.write_granted};
}
