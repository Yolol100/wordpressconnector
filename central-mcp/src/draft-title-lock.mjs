// Both brokers acquire the same canonical-origin/post lock before native dispatch.
// No automatic expiry or stealing: a possibly applied write requires reconciliation.
import {AccessDenied} from './site-policy.mjs';

const identity=i=>[i.origin,i.post_id,i.tenant_id,i.subject,i.site_id,i.request_id];
const deny=()=>{throw new AccessDenied('Draft target unavailable; reconcile an unresolved claim first');};
const check=r=>{if(r?.success!==true||r.meta?.changes!==1)deny();};

export async function acquireDraftTitleLock(registry,i,lane,claimedAt){
  if(!['manual','direct'].includes(lane)||!Number.isSafeInteger(claimedAt)||claimedAt<=0)deny();
  check(await registry.prepare(`INSERT INTO central_draft_title_locks
    (origin,post_id,tenant_id,subject,site_id,request_id,lane,claimed_at)
    VALUES (?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING`)
    .bind(...identity(i),lane,claimedAt).run());
}

export async function releaseDraftTitleLock(registry,i,lane,claimedAt){
  check(await registry.prepare(`DELETE FROM central_draft_title_locks
    WHERE origin=? AND post_id=? AND tenant_id=? AND subject=? AND site_id=?
      AND request_id=? AND lane=? AND claimed_at=?`)
    .bind(...identity(i),lane,claimedAt).run());
}
