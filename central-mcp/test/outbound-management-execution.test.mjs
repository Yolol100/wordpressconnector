import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {STAGING,STAGING_MANAGEMENT_EXECUTION_ORIGINS,STAGING_MANAGEMENT_EXECUTION_DEFAULTS} from '../staging-config.mjs';
import {
  MANAGEMENT_EXECUTION_CONTROL_ACTIONS,MANAGEMENT_EXECUTION_DOMAINS,
  MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,
  MANAGEMENT_EXECUTION_SYSTEM_SCOPE,managementDomainForAction,
  managementScopesForOperations,isSensitiveManagementAction,isSystemManagementAction,managementPreviewApplicable,validateManagementOperations,
  validateManagementPreviewResult,
} from '../src/management-execution-policy.mjs';
import {directTitleOAuthPolicy} from '../auth/src/direct-title-oauth-policy.mjs';
import {dispatchManagementExecution,managementExecutionTool,submitManagementExecution} from '../src/outbound-management-execution.mjs';

const actionCatalog=readFileSync(new URL('../../docs/ACTION-CATALOG.md',import.meta.url),'utf8');
// The table includes two summary rows with multiple already-listed names.
// Only one-action rows are canonical registrations.
const catalogRows=actionCatalog.split('\n').flatMap(line=>{
  const columns=line.split('|');
  const match=columns[1]?.trim().match(/^`([a-z0-9._-]+)`$/);
  return match?[{action:match[1],flags:columns[2].trim()}]:[];
});
const actions=catalogRows.map(row=>row.action);
const HEX='a'.repeat(64);
const op=(action,payload={})=>({action,payload});

test('new canonical site needs its own current site and action grants',async()=>{
  const db=new DatabaseSync(':memory:');
  try{
    for(const file of ['schema.sql','schema-outbound-read.sql','schema-outbound-read-pins.sql',
      'schema-outbound-management-read.sql','schema-outbound-management-write.sql','schema-outbound-management-execution.sql'])
      db.exec(readFileSync(new URL('../'+file,import.meta.url),'utf8'));
    const tenant=STAGING.tenant,subject='123456789',origin='https://new.example.org',site='new-site';
    const binding='a'.repeat(32),epoch='b'.repeat(64),publicKey='A'.repeat(43),now=Math.floor(Date.now()/1000);
    db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github',?,?,?,'active','fixture')").run(subject,tenant,subject);
    db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)").run(site,tenant,origin);
    db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES(?,?,?,1,1)').run(site,tenant,subject);
    // Test defense in depth against the older registry view before its pin join.
    const originalView=readFileSync(new URL('../schema-outbound-read.sql',import.meta.url),'utf8').match(/CREATE VIEW IF NOT EXISTS outbound_current_bindings[^;]+;/)[0];
    db.exec('DROP VIEW outbound_current_bindings;'+originalView);
    db.prepare('INSERT INTO outbound_read_bindings(id,tenant_id,site_id,subject,origin,public_key,active) VALUES(?,?,?,?,?,?,1)').run(binding,tenant,site,subject,origin,publicKey);
    db.prepare('INSERT INTO outbound_management_read_grants(binding_id,epoch,expires_at,active,actions,last_ts,attempt) VALUES(?,?,?,1,?,?,?)')
      .run(binding,epoch,now+3600,JSON.stringify(['connector.batch','site.identity.update']),now,'d'.repeat(32));
    const registry={batch:async()=>{throw Error('No job should be created');},prepare(sql){return {bind(...args){return {
      all:async()=>({results:db.prepare(sql).all(...args)}),first:async()=>db.prepare(sql).get(...args),run:async()=>db.prepare(sql).run(...args),
    };}};}};
    const env={DEPLOYMENT_MODE:'staging',MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,
      OUTBOUND_READ_ENABLED:'1',OUTBOUND_FIRST_SERVER_PUBLIC_KEY:'E'.repeat(43),REGISTRY:registry,
      OUTBOUND_READ_LIMIT:{limit:async()=>({success:true})},OUTBOUND_READ_JOB_SIGNER:{get:async()=>''},OUTBOUND_READ_RESULT_KEY:{get:async()=>''},
      OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://test.vroomrijscholen.nl'};
    const actor={verified:true,tenantId:tenant,subject,scopes:['sites:read']};
    const input={site_url:origin,request_id:'request-fixture-01',operations:[op('site.identity.update')]};
    assert.equal(db.prepare('SELECT count(*) n FROM outbound_current_bindings WHERE id=?').get(binding).n,1);
    await assert.rejects(managementExecutionTool(env,actor,'settings',input,'preview'));
    // Even a pre-existing queue entry under an old view may not dispatch or
    // settle without independent pin proof. Synthetic, deliberately opaque data.
    const job='e'.repeat(32),lease='f'.repeat(32);
    db.prepare("INSERT INTO outbound_management_execution_jobs(id,binding_id,epoch,origin,tenant_id,subject,site_id,domain,mode,request_id,expires_at,state,payload_ciphertext,created_at) VALUES(?,?,?,?,?,?,?,'settings','preview',?,?,'queued','opaque',?)").run(job,binding,epoch,origin,tenant,subject,site,input.request_id,now+600,now);
    const packet={site:origin,grant:binding,epoch,actions:['connector.batch','site.identity.update']};
    assert.equal(await dispatchManagementExecution(env,packet,'d'.repeat(32),lease,null),null);
    db.prepare("UPDATE outbound_management_execution_jobs SET state='dispatched',lease=?,deadline=? WHERE id=?").run(lease,now+60,job);
    assert.equal(await submitManagementExecution(env,{...packet,job,lease,action:'connector.batch',data:{}}),false);
    db.prepare('DELETE FROM outbound_management_execution_jobs WHERE id=?').run(job);
    db.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)').run('c'.repeat(32),tenant,origin,publicKey);
    const challenge=await managementExecutionTool(env,actor,'settings',input,'preview');
    assert.equal(challenge.isError,true);
    assert.match(challenge._meta['mcp/www_authenticate'][0],/insufficient_scope/);
    await assert.rejects(managementExecutionTool(env,{...actor,subject:'987654321'},'settings',input,'preview'));
    await assert.rejects(managementExecutionTool(env,actor,'settings',{...input,site_url:'https://other.example.org'},'preview'));
    db.prepare('UPDATE outbound_management_read_grants SET active=0 WHERE binding_id=? AND epoch=?').run(binding,epoch);
    await assert.rejects(managementExecutionTool(env,actor,'settings',input,'preview'));
  }finally{db.close();}
});

// The native action catalog includes actions not exposed by the central management
// dispatcher. Keep this explicit: a new/unmapped action must not acquire authority
// by silently changing a count or broadening a domain prefix.
const dedicatedActions=['recovery.issue','recovery.restore','recovery.verify','settings.restore'];

test('all 247 catalog actions are exact mapped leaves, dedicated leaves or controls',()=>{
  assert.equal(actions.length,247);
  assert.equal(new Set(actions).size,247);
  assert.equal(MANAGEMENT_EXECUTION_DOMAINS.length,11);
  const controls=new Set(MANAGEMENT_EXECUTION_CONTROL_ACTIONS);
  assert.deepEqual([...controls].sort(),[
    'connector.batch','connector.cleanup','connector.read_batch','connector.rollback',
    'wordpress.ability.execute','wordpress.ability.execute_approved',
  ]);
  assert.deepEqual(actions.filter(action=>controls.has(action)).sort(),[...controls].sort());
  assert.equal(managementDomainForAction('woocommerce.settings.value.inspect').key,'woocommerce');
  for(const action of actions){
    const matches=MANAGEMENT_EXECUTION_DOMAINS.filter(domain=>domain.prefixes.some(prefix=>action.startsWith(prefix)));
    if(controls.has(action)||dedicatedActions.includes(action)){
      assert.equal(managementDomainForAction(action),null,action);
    }else{
      assert.equal(matches.length,1,'Ambiguous domain metadata: '+action);
      assert.equal(managementDomainForAction(action),matches[0],action);
    }
  }
  assert.equal(managementDomainForAction('connector.mutation_status').key,'settings');
  assert.equal(managementDomainForAction('connector.rollback'),null);
  const leaves=catalogRows.filter(row=>!controls.has(row.action));
  assert.equal(leaves.length,241);
  assert.deepEqual(leaves.filter(row=>!managementDomainForAction(row.action)).map(row=>row.action).sort(),dedicatedActions.slice().sort());
  const mapped=leaves.filter(row=>managementDomainForAction(row.action));
  assert.equal(mapped.length,237);
  assert.deepEqual(mapped.filter(row=>row.flags.includes('system_update')).map(row=>row.action).sort(),
    mapped.filter(row=>isSystemManagementAction(row.action)).map(row=>row.action).sort());
  const catalogSensitive=mapped.filter(row=>row.flags.includes('sensitive')).map(row=>row.action).sort();
  const centralSensitive=mapped.filter(row=>isSensitiveManagementAction(row.action)).map(row=>row.action).sort();
  const centralOwnerRoleBlueprints=['role.create','role.delete','role.update'];
  assert.deepEqual([...new Set([...catalogSensitive,...centralOwnerRoleBlueprints])].sort(),centralSensitive);
  for(const action of centralOwnerRoleBlueprints) assert.equal(isSensitiveManagementAction(action),true,action);

  assert.equal(managementDomainForAction('connector.update.check').key,'plugins');
  assert.equal(managementDomainForAction('meta.update').key,'content');
  assert.equal(managementDomainForAction('portfolio.case_text_update').key,'content');
  assert.equal(managementDomainForAction('wordpress.abilities').key,'settings');
  assert.equal(managementDomainForAction('wordpress.ability.read').key,'settings');
  assert.equal(managementDomainForAction('connector.update.check').key,'plugins');
  assert.equal(managementDomainForAction('connector.update.apply').key,'plugins');
});

test('four dedicated catalog leaves fail closed in every generic domain and mode',()=>{
  assert.equal(dedicatedActions.length,4);
  for(const action of dedicatedActions){
    assert.equal(managementDomainForAction(action),null,action);
    for(const domain of MANAGEMENT_EXECUTION_DOMAINS){
      for(const mode of ['preview','apply']){
        const operation={...op(action),expected_fingerprint:HEX};
        assert.throws(()=>validateManagementOperations(domain.key,[operation],mode),/index 0/,
          `${action}: ${domain.key}/${mode}`);
      }
    }
  }
});

test('domain validation rejects cross-domain, nested control and malformed operations before queueing',()=>{
  assert.deepEqual(validateManagementOperations('content',[op('post.update',{id:10})],'preview'),
    [{action:'post.update',payload:{id:10}}]);
  assert.throws(()=>validateManagementOperations('media',[op('post.update',{id:10})],'preview'),/index 0/);
  assert.throws(()=>validateManagementOperations('settings',[op('connector.batch',{operations:[]})],'preview'),/index 0/);
  assert.throws(()=>validateManagementOperations('settings',[op('connector.rollback',{request_id:'rollback-12345678'})],'preview'),/index 0/);
  assert.throws(()=>validateManagementOperations('content',[op('wordpress.ability.execute',{})],'preview'),/index 0/);
  assert.throws(()=>validateManagementOperations('content',[{action:'post.update',payload:[]}],'preview'),/index 0/);
  assert.throws(()=>validateManagementOperations('content',[{action:'post.update',payload:{},expected_fingerprint:'bad'}],'apply'),/fingerprint/);
  assert.throws(()=>validateManagementOperations('content',Array.from({length:26},()=>op('post.get')),'preview'),/1-25/);
  assert.throws(()=>validateManagementOperations('content',[op('post.update'),op('media.get')],'preview'),/index 1/);
  assert.deepEqual(validateManagementOperations('content',[{...op('post.update'),expected_fingerprint:HEX}],'apply'),
    [{action:'post.update',payload:{},expected_fingerprint:HEX}]);
});

test('nested Elementor data stays within the signed PHP decoder contract',()=>{
  const nested=depth=>{let payload={value:'text'};for(let i=1;i<depth;i++)payload={child:payload};return payload;};
  for(const depth of [13,20,59]){
    const operations=[op('elementor.replace_document',nested(depth))];
    assert.deepEqual(validateManagementOperations('elementor',operations,'preview'),operations);
  }
  assert.throws(()=>validateManagementOperations('elementor',[op('elementor.replace_document',nested(60))],'preview'),/nesting depth/);
});
test('OAuth scopes are domain-specific and add separate sensitive/system permissions',()=>{
  const content=managementScopesForOperations('content',[op('post.update')],'preview');
  assert.ok(content.includes(MANAGEMENT_EXECUTION_SCOPE));
  assert.ok(content.includes('sites:management-read'));
  assert.ok(content.includes('sites:management:content:read'));
  assert.ok(!content.includes('sites:management:content:write'));
  const sensitive=managementScopesForOperations('woocommerce',[op('woocommerce.order.get')],'preview');
  assert.ok(sensitive.includes(MANAGEMENT_EXECUTION_SENSITIVE_SCOPE));
  assert.ok(isSensitiveManagementAction('wordpress.ability.read'));
  assert.ok(!isSensitiveManagementAction('role.list'));
  assert.ok(!isSensitiveManagementAction('woocommerce.fulfillment.create'));
  for(const leaf of ['create','delete','list','update']){
    const action='multisite.site.'+leaf;
    assert.equal(managementDomainForAction(action),null);
    assert.throws(()=>validateManagementOperations('users',[op(action)],'preview'),/Unsupported/);
    assert.throws(()=>validateManagementOperations('users',[op(action)],'apply'),/Unsupported/);
  }
  assert.ok(isSystemManagementAction('connector.update.apply'));
  const system=managementScopesForOperations('plugins',[op('plugin.install')],'apply');
  assert.ok(system.includes('sites:management-write'));
  assert.ok(system.includes('sites:management:plugins:write'));
  assert.ok(system.includes(MANAGEMENT_EXECUTION_SYSTEM_SCOPE));
});

test('preview receipt must bind action order, fingerprints and recovery capability',()=>{
  const operations=[op('post.update',{id:1}),op('post.get',{id:1})];
  const valid={operations:[
    {action:'post.update',mutation:true,expected_fingerprint:HEX,recovery_supported:true,readback_verified:false,result:{}},
    {action:'post.get',mutation:false,expected_fingerprint:null,recovery_supported:false,readback_verified:false,result:{}},
  ]};
  assert.equal(validateManagementPreviewResult('content',operations,valid),true);
  assert.equal(validateManagementPreviewResult('content',operations,{operations:[...valid.operations].reverse()}),false);
  const noRecovery={operations:[{...valid.operations[0],recovery_supported:false},valid.operations[1]]};
  assert.equal(validateManagementPreviewResult('content',operations,noRecovery),true);
  assert.equal(managementPreviewApplicable('content',operations,noRecovery),false);
  const missingFingerprint={operations:[{...valid.operations[0],expected_fingerprint:null},valid.operations[1]]};
  assert.equal(validateManagementPreviewResult('content',operations,missingFingerprint),true);
  assert.equal(managementPreviewApplicable('content',operations,missingFingerprint),false);
  const verifiedPreview={operations:[{...valid.operations[0],recovery_supported:true}]};
  assert.equal(managementPreviewApplicable('content',[operations[0]],{operations:[verifiedPreview.operations[0]]}),true);
});

test('execution schema applies after the existing signed outbound management migrations with no implicit grants',()=>{
  const db=new DatabaseSync(':memory:');
  try{
    db.exec('PRAGMA foreign_keys=ON');
    for(const file of [
      'schema.sql','schema-outbound-read.sql','schema-outbound-read-pins.sql',
      'schema-outbound-management-read.sql','schema-outbound-management-write.sql',
      'schema-outbound-management-execution.sql',
    ])db.exec(readFileSync(new URL('../'+file,import.meta.url),'utf8'));
    const tables=db.prepare("SELECT name FROM sqlite_master WHERE type='table'").all().map(row=>row.name);
    assert.ok(tables.includes('outbound_management_execution_jobs'));
    assert.deepEqual(db.prepare('PRAGMA foreign_key_check').all(),[]);
    const columns=db.prepare('PRAGMA table_info(outbound_management_execution_jobs)').all().map(row=>row.name);
    for(const name of ['binding_id','epoch','origin','tenant_id','subject','site_id','domain','mode','preview_id','lease','deadline','payload_ciphertext','result_ciphertext','receipt'])
      assert.ok(columns.includes(name),name);
    const triggers=db.prepare("SELECT name FROM sqlite_master WHERE type='trigger'").all().map(row=>row.name);
    for(const name of ['outbound_management_execution_retire','outbound_management_execution_write_retire','outbound_management_execution_read_retire'])
      assert.ok(triggers.includes(name),name);
    const openIndex=db.prepare("SELECT sql FROM sqlite_master WHERE type='index' AND name='outbound_management_execution_open'").get().sql;
    const writeGuard=db.prepare("SELECT sql FROM sqlite_master WHERE type='index' AND name='outbound_management_execution_write_guard'").get().sql;
    assert.ok(openIndex.includes("state IN ('queued','dispatched')"));
    assert.ok(!openIndex.includes("'complete'"));
    assert.ok(writeGuard.includes("mode='apply' AND state IN ('queued','dispatched','unknown')"));
    assert.equal(db.prepare('SELECT count(*) AS n FROM outbound_management_execution_jobs').get().n,0);
    assert.deepEqual(STAGING_MANAGEMENT_EXECUTION_ORIGINS,['https://test.vroomrijscholen.nl']);
    assert.deepEqual(STAGING_MANAGEMENT_EXECUTION_DEFAULTS,{enabled:'0',writeEnabled:'0',origin:''});
    assert.equal(STAGING.tenant,'team-webactueel-staging');
  }finally{db.close();}
});

test('expired management data uses the partial expiry index',()=>{
  const db=new DatabaseSync(':memory:');
  try{
    const schema=readFileSync(new URL('../schema-outbound-management-execution.sql',import.meta.url),'utf8');
    const table=schema.match(/CREATE TABLE IF NOT EXISTS outbound_management_execution_jobs [\s\S]+?\n\);/)[0];
    const index=schema.match(/CREATE INDEX IF NOT EXISTS outbound_management_execution_expiry[\s\S]+?;/)[0];
    db.exec('CREATE TABLE outbound_management_read_grants (binding_id TEXT, epoch TEXT, PRIMARY KEY(binding_id,epoch));');
    db.exec(table+index);
    db.prepare("INSERT INTO outbound_management_read_grants VALUES ('binding',?)").run(HEX);
    const source=readFileSync(new URL('../src/outbound-management-execution.mjs',import.meta.url),'utf8');
    const query=source.split('\n').find(line=>line.includes("SET state=CASE WHEN state='ready' THEN 'cancelled'"));
    assert.ok(query);
    const sql=query.split('"')[1];
    const insert=db.prepare("INSERT INTO outbound_management_execution_jobs (id,binding_id,epoch,origin,tenant_id,subject,site_id,domain,mode,request_id,expires_at,state,payload_ciphertext,result_ciphertext,receipt,created_at) VALUES (?, 'binding', ?, ?, 'tenant', 'subject', 'site', 'settings', ?, ?, ?, ?, ?, ?, ?, 0)");
    const row=(n,origin,mode,expiry,state,payload,result,receipt=null)=>insert.run(String(n).padStart(32,'0'),HEX,origin,mode,'request-'+n,expiry,state,payload,result,receipt);
    row(1,'first','preview',10,'ready','payload','result');
    row(2,'first','apply',10,'complete',null,'result','verified');
    row(3,'first','apply',10,'unknown',null,null,'unknown');
    row(4,'first','preview',11,'ready','payload','result');
    row(5,'second','preview',10,'ready','payload','result');
    const plan=db.prepare('EXPLAIN QUERY PLAN '+sql).all('first',10);
    assert.ok(plan.some(({detail})=>detail.includes('outbound_management_execution_expiry')&&detail.includes('expires_at<?')));
    assert.equal(db.prepare(sql).run('first',10).changes,2);
    const rows=db.prepare('SELECT state,payload_ciphertext,result_ciphertext,receipt FROM outbound_management_execution_jobs ORDER BY id').all();
    assert.deepEqual(rows.map(Object.values),[
      ['cancelled',null,null,null],['complete',null,null,'verified'],['unknown',null,null,'unknown'],
      ['ready','payload','result',null],['ready','payload','result',null],
    ]);
  }finally{db.close();}
});

test('OAuth policy pins the exact existing ChatGPT client and keeps execution default-off',()=>{
  const base={accept:()=>true,options:{scopesSupported:['sites:read']}};
  const off=directTitleOAuthPolicy({
    DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,TENANT_ID:STAGING.tenant,
  },base);
  assert.equal(off.accept({resource:STAGING.resource,scope:['sites:read',MANAGEMENT_EXECUTION_SCOPE],clientId:'https://chatgpt.com/oauth/client.json'}),false);
  assert.deepEqual(off.options.scopesSupported,['sites:read']);
  const client='https://chatgpt.com/oauth/client.json';
  const env={DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,TENANT_ID:STAGING.tenant,
    OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_READ_CLIENT_ID:client,
    OUTBOUND_MANAGEMENT_WRITE_CLIENT_ID:client,OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'1',
    OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://test.vroomrijscholen.nl',
    OUTBOUND_MANAGEMENT_EXECUTION_CLIENT_ID:client};
  const enabled=directTitleOAuthPolicy(env,base);
  const readScopes=['sites:read',MANAGEMENT_EXECUTION_SCOPE,'sites:management-read','sites:management:content:read'];
  assert.equal(enabled.accept({resource:STAGING.resource,scope:readScopes,clientId:client}),true);
  assert.equal(enabled.accept({resource:STAGING.resource,scope:[...readScopes,'sites:management:content:write'],clientId:client}),false);
  assert.throws(()=>directTitleOAuthPolicy({...env,OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://andrewbaeten.nl'},base),/pinned/);
  const liveOrigin='https://owner-production.example.org';
  const live={...env,OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:liveOrigin,OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:liveOrigin};
  assert.equal(directTitleOAuthPolicy(live,base).accept({resource:STAGING.resource,scope:readScopes,clientId:client}),true);
  assert.throws(()=>directTitleOAuthPolicy({...live,OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:'https://other.example.org'},base),/pinned/);
  assert.throws(()=>directTitleOAuthPolicy({...live,OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'0'},base));
  const liveWrite=directTitleOAuthPolicy({...live,OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'1'},base);
  assert.equal(liveWrite.accept({resource:STAGING.resource,scope:[...readScopes,'sites:management-write','sites:management:content:write'],clientId:client}),true);
  assert.equal(liveWrite.accept({resource:STAGING.resource,scope:readScopes,clientId:'unapproved-client'},),false);
  const write=directTitleOAuthPolicy({...env,OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',
    OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'1'},base);
  assert.equal(write.accept({resource:STAGING.resource,scope:[
    'sites:read',MANAGEMENT_EXECUTION_SCOPE,'sites:management-read','sites:management-write',
    'sites:management:content:write',
  ],clientId:client}),true);
});
