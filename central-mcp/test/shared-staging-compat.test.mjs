import {test} from 'node:test';
import assert from 'node:assert/strict';
import {managementExecutionTargets,managementExecutionConfiguredTargetAllowed,managementExecutionTargetAllowed,managementExplicitApprovalRequired} from '../staging-config.mjs';
import {managementWriteGrantedSql} from '../src/management-site-consent.mjs';
import {wakeEnabled,wakeQueued,WAKE_ORIGIN} from '../src/outbound-wake.mjs';
import {STAGING} from '../staging-config.mjs';
const extra='https://andrewbaeten.nl';
const baseline={DEPLOYMENT_MODE:'staging',OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:WAKE_ORIGIN,MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer};
test('canonical targets can be considered without granting any site access',()=>{
 assert.deepEqual(managementExecutionTargets(baseline),{primary:WAKE_ORIGIN,additional:[]});
 assert.equal(managementExecutionTargetAllowed(baseline,extra),true);
 assert.equal(managementExecutionTargetAllowed(baseline,'https://new.example.org'),true);
 assert.equal(managementExecutionConfiguredTargetAllowed(baseline,'https://new.example.org'),false);
 for(const invalid of ['http://new.example.org','https://new.example.org/path','https://127.0.0.1',STAGING.issuer,new URL(STAGING.resource).origin])
  assert.equal(managementExecutionTargetAllowed(baseline,invalid),false);
 const shared={...baseline,OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:extra};
 assert.equal(managementExecutionTargetAllowed(shared,extra),true);
 assert.equal(managementExecutionTargetAllowed(shared,WAKE_ORIGIN),true);
 assert.equal(managementExplicitApprovalRequired(shared,extra),true);
 assert.equal(managementExplicitApprovalRequired(shared,WAKE_ORIGIN),false);
 assert.equal(managementWriteGrantedSql(shared,extra),"(s.write_granted=1 AND s.manual_write_binding_epoch=b.id||':'||g.epoch)");
 assert.equal(managementWriteGrantedSql(shared,WAKE_ORIGIN),'s.write_granted=1');
 for(const patch of [
  {OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:'https://new.example.org'},
  {OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:extra+',https://new.example.org'},
  {OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:extra+'/'},
  {OUTBOUND_MANAGEMENT_PROFILE:'owner-v1'},{DEPLOYMENT_MODE:'production'},
  {OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:extra},{OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:extra}
 ]){assert.equal(managementExecutionTargets({...shared,...patch}),null);}
});
test('existing additional site does not acquire a new wake path',async()=>{
 const shared={...baseline,OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:extra,OUTBOUND_WAKE_ENABLED:'1',REGISTRY:{prepare(){return {bind(){return {first:async()=>null}}}}}};
 assert.equal(wakeEnabled(shared),true);
 const result={site_id:'secondary',job_id:'1'.repeat(32),status:'queued',executed:false};
 const actor={verified:true,tenantId:STAGING.tenant,subject:'123',scopes:['sites:read']};
 let called=false;
 assert.deepEqual(await wakeQueued(shared,actor,result,'management',async()=>{called=true;throw Error('not allowed');}),result);
 assert.equal(called,false);
});
