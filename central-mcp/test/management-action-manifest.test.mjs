import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {
  MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES,MANAGEMENT_EXECUTION_CONTROL_ACTIONS,
  MANAGEMENT_EXECUTION_DEDICATED_ACTIONS,MANAGEMENT_EXECUTION_DOMAINS,
  MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,managementDomainForAction,
  managementScopesForOperations,isSensitiveManagementAction,isSystemManagementAction,validateManagementOperations,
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
