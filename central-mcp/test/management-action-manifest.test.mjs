import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {
  MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES,MANAGEMENT_EXECUTION_CONTROL_ACTIONS,
  MANAGEMENT_EXECUTION_DEDICATED_ACTIONS,MANAGEMENT_EXECUTION_DOMAINS,
  MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,managementDomainForAction,
  managementScopesForOperations,validateDirectControlOperations,validDirectControlPreview,validDirectControlResult,directControlGrants,isSensitiveManagementAction,isSystemManagementAction,validateManagementOperations,
} from '../src/management-execution-policy.mjs';

const rows=readFileSync(new URL('../../docs/ACTION-CATALOG.md',import.meta.url),'utf8').split('\n').flatMap(line=>{
  const columns=line.split('|');const m=columns[1]?.trim().match(/^\`([a-z0-9._-]+)\`$/);
  return m?[{action:m[1],flags:columns[2].trim()}]:[];
});
const hex='a'.repeat(64);
test('exact native catalog accounting has no prefix-only grants',()=>{
  const actions=rows.map(x=>x.action);
  assert.equal(actions.length,251);assert.equal(new Set(actions).size,251);
  assert.equal(MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES.length,241);
  assert.equal(new Set(MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES.map(x=>x[0])).size,241);
  assert.equal(Object.keys(MANAGEMENT_EXECUTION_DEDICATED_ACTIONS).length,4);
  assert.equal(MANAGEMENT_EXECUTION_CONTROL_ACTIONS.length,6);
  assert.equal(241+4+6,251);
  const accounted=new Set([...MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES.map(x=>x[0]),...Object.keys(MANAGEMENT_EXECUTION_DEDICATED_ACTIONS),...MANAGEMENT_EXECUTION_CONTROL_ACTIONS]);
  assert.deepEqual([...accounted].sort(),actions.slice().sort());
  for(const [action,domain] of MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES){
    assert.ok(MANAGEMENT_EXECUTION_DOMAINS.some(x=>x.key===domain),action);
    assert.equal(managementDomainForAction(action)?.key,domain,action);
  }
  for(const action of Object.keys(MANAGEMENT_EXECUTION_DEDICATED_ACTIONS))assert.equal(managementDomainForAction(action),null,action);
  for(const action of ['recovery.issue','recovery.verify','recovery.restore'])assert.equal(isSystemManagementAction(action),true,action);
  for(const action of MANAGEMENT_EXECUTION_CONTROL_ACTIONS)assert.equal(managementDomainForAction(action),null,action);
  assert.equal(managementDomainForAction('theme.arbitrary_execute'),null);
  assert.equal(managementDomainForAction('shop.arbitrary_execute'),null);
  assert.equal(managementDomainForAction('widget.arbitrary_execute'),null);
  assert.equal(managementDomainForAction('settings.arbitrary_execute'),null);
});
test('native sensitive labels require the separate sensitive OAuth scope',()=>{
  const sensitive=rows.filter(x=>x.flags.split(',').map(y=>y.trim()).includes('sensitive')).map(x=>x.action);
  for(const action of sensitive){
    const domain=managementDomainForAction(action);
    if(domain)assert.equal(isSensitiveManagementAction(action),true,action);
    if(domain)assert.ok(managementScopesForOperations(domain.key,[{action,payload:{}}],'preview').includes(MANAGEMENT_EXECUTION_SENSITIVE_SCOPE),action);
  }
  for(const action of ['comment.inspect','comment.moderate','user.inspect','shop.inspect','shop.order_update','shop.coupon'])assert.ok(sensitive.includes(action),action);
});
test('unknown, control and rollback-only leaves stay denied in both modes',()=>{
  for(const action of [...Object.keys(MANAGEMENT_EXECUTION_DEDICATED_ACTIONS),...MANAGEMENT_EXECUTION_CONTROL_ACTIONS,'shop.exec','widget.exec','settings.restore_payload']){
    for(const domain of MANAGEMENT_EXECUTION_DOMAINS){
      for(const mode of ['preview','apply']){
        assert.throws(()=>validateManagementOperations(domain.key,[{action,payload:{},expected_fingerprint:hex}],mode),/Unsupported or malformed/);
      }
    }
  }
});

test('dedicated controls pin exact targets, opaque recovery references and system scope',()=>{
  const core=[{action:'core.update',payload:{}}];
  assert.deepEqual(validateDirectControlOperations('core_control',core,'preview'),core);
  assert.throws(()=>validateManagementOperations('settings',core,'preview'));
  assert.throws(()=>validateDirectControlOperations('core_control',[{action:'core.update',payload:{backup:'x'}}],'preview'));
  assert.throws(()=>validateDirectControlOperations('core_control',core,'apply'));
  assert.throws(()=>validateDirectControlOperations('core_control',[...core,...core],'preview'));
  const id='b'.repeat(32);
  for(const type of ['plugin','theme'])for(const kind of ['issue','verify','update','restore']){
    const domain=`${type}_${kind}_control`,action=kind==='update'?`${type}.update`:`recovery.${kind}`;
    const payload={action:`${type}.update`,type,target:type==='plugin'?'fixture/fixture.php':'fixture',...(kind==='issue'?{}:{recovery_id:id}),...(kind==='update'?{expected_target_version:'2.0'}:{})};
    const op={action,payload};
    assert.deepEqual(validateDirectControlOperations(domain,[op],'preview'),[op]);
    assert.ok(directControlGrants(domain).includes(`${type}.update`));
    assert.throws(()=>validateDirectControlOperations(domain,[{action,payload:{...payload,signature:hex}}],'preview'));
    assert.throws(()=>validateDirectControlOperations(domain,[{action,payload:{...payload,target:'../evil'}}],'preview'));
    assert.throws(()=>validateDirectControlOperations(domain,[op],'apply'));
    if(kind==='verify')assert.throws(()=>validateDirectControlOperations(domain,[{...op,expected_fingerprint:hex}],'apply'));
    else assert.deepEqual(validateDirectControlOperations(domain,[{...op,expected_fingerprint:hex}],'apply'),[{...op,expected_fingerprint:hex}]);
  }
  assert.throws(()=>validateManagementOperations('woocommerce',[{action:'shop.coupon',payload:{operation:'create'}}],'preview'));
  assert.throws(()=>validateManagementOperations('woocommerce',[{action:'shop.coupon',payload:{operation:'delete'}}],'preview'));
  for(const action of ['woocommerce.coupon.create','woocommerce.coupon.update'])assert.throws(()=>validateManagementOperations('woocommerce',[{action,payload:{}}],'preview'));
});

test('contradictory dedicated result hashes fail closed',()=>{
 const target={action:'plugin.update',type:'plugin',target:'fixture/fixture.php'},recovery_id='b'.repeat(32),backup='a'.repeat(64),after='c'.repeat(64);
 const issue={action:'recovery.issue',payload:target,expected_fingerprint:backup};
 const result={...target,recovery_id,verified:true,readback_verified:true,backup_fingerprint:backup};
 assert.ok(validDirectControlResult('plugin_issue_control',issue,result));
 assert.equal(validDirectControlResult('plugin_issue_control',issue,{...result,backup_fingerprint:after}),false);
 const restore={action:'recovery.restore',payload:{...target,recovery_id},expected_fingerprint:after};
 const restored={...result,restored:true,health_verified:true,restored_fingerprint:backup};
 assert.ok(validDirectControlResult('plugin_restore_control',restore,restored,{backup_fingerprint:backup}));
 assert.equal(validDirectControlResult('plugin_restore_control',restore,{...restored,restored_fingerprint:after},{backup_fingerprint:backup}),false);
 const update={action:'plugin.update',payload:{...target,recovery_id,expected_target_version:'2.0'},expected_fingerprint:after};
 const updated={...result,updated:true,health_verified:true,rollback_supported:true,installed_version:'2.0',target_fingerprint:after};
 assert.ok(validDirectControlResult('plugin_update_control',update,updated,{backup_fingerprint:backup}));
 assert.equal(validDirectControlResult('plugin_update_control',update,{...updated,target_fingerprint:backup},{backup_fingerprint:backup}),false);
});
