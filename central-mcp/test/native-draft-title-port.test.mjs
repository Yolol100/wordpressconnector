import test from 'node:test';
import assert from 'node:assert/strict';
import {EventEmitter} from 'node:events';
import {createHash} from 'node:crypto';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createPinnedDraftTitleResolver,WP_DRAFT_TITLE_SCOPE} from '../src/native-draft-title-port.mjs';
import {createDirectDraftTitleBroker} from '../src/direct-draft-title-broker.mjs';
import {STAGING} from '../staging-config.mjs';
import {NATIVE_MCP_PATH} from '../src/wordpress-oauth-contract.mjs';

const NOW=1800000000000;
const id={tenant_id:STAGING.tenant,subject:'123456789',site_id:'fixture-site',
  origin:'https://fixture.example.org',post_id:23,request_id:'request-change001'};
const grantId='grant-fixture-site';
const {request_id,...target}=id;
const binding={...target,grant_id:grantId};
const consent={...binding,consent_id:'consent-fixture01',administrator_approved:true,
  scope:WP_DRAFT_TITLE_SCOPE,approved_at:NOW-60000,expires_at:NOW+3600000,revoked_at:null};
const credential={...binding,consent_id:consent.consent_id,audience:id.origin+NATIVE_MCP_PATH,
  scope:WP_DRAFT_TITLE_SCOPE,token:'a'.repeat(43),expires_at:NOW+60000};
const requestId=(phase,operation)=>'wpdt-'+phase+'-'+createHash('sha256').update(id.post_id+':'+operation).digest('hex');

function fixture(opts={}){
  const calls=[],backup=new Map();
  let title='Original title',loads=0;
  const mock=(url,options,callback)=>{
    assert.equal(url.href,id.origin+NATIVE_MCP_PATH);
    assert.equal(options.agent,false);assert.equal(options.servername,'fixture.example.org');
    assert.equal(options.rejectUnauthorized,true);assert.equal(options.headers.authorization,'Bearer '+credential.token);
    assert.equal(options.headers.cookie,undefined);
    assert.equal(options.headers['mcp-protocol-version'],'2026-07-28');
    assert.equal(options.headers['mcp-method'],'tools/call');
    assert.equal(options.headers['mcp-name'],'wordpress_connector_execute');
    options.lookup(url.hostname,{},(e,ip,family)=>{assert.ifError(e);assert.equal(ip,'93.184.216.34');assert.equal(family,4);});
    const req=new EventEmitter();req.destroy=()=>{};
    req.end=body=>{
      const rpc=JSON.parse(body),a=rpc.params.arguments,p=a.payload;
      const phase=a.action.split('.').at(-1);calls.push(phase);
      assert.deepEqual(Object.keys(a).sort(),['action','confirm','dry_run','payload','request_id']);
      assert.equal(rpc.params.name,'wordpress_connector_execute');
      assert.equal(rpc.id,requestId(phase,p.operation_id));assert.equal(a.request_id,rpc.id);
      assert.equal(p.id,id.post_id);assert.equal(a.dry_run,phase==='read');assert.equal(a.confirm,phase!=='read');
      const data={post_id:p.id,type:'post',status:'draft'};
      const snapshot=()=>createHash('sha256').update(title).digest('hex');
      if(phase==='prepare'){
        assert.deepEqual(Object.keys(p).sort(),['id','operation_id']);
        data.snapshot=snapshot();data.recovery_id=requestId('apply',p.operation_id);
        backup.set(data.recovery_id,{title,snapshot:data.snapshot});
      }else if(phase==='apply'){
        assert.deepEqual(Object.keys(p).sort(),['id','operation_id','recovery_id','snapshot','title']);
        assert.equal(p.snapshot,snapshot());assert.equal(backup.get(p.recovery_id).snapshot,p.snapshot);
        title=p.title;
      }else if(phase==='read'){
        assert.deepEqual(Object.keys(p).sort(),['id','operation_id']);
        data.title=title;
      }else assert.fail('arbitrary native action');
      const value={jsonrpc:'2.0',id:rpc.id,result:{isError:false,structuredContent:{result:{
        version:1,ok:true,action:a.action,dry_run:a.dry_run,request_id:a.request_id,data}}}};
      const res=new EventEmitter();res.statusCode=opts.status??200;
      res.headers={'content-type':'application/json',...opts.headers};res.destroy=()=>{};
      queueMicrotask(()=>{callback(res);res.emit('data',Buffer.from(JSON.stringify(opts.change?.(value,phase)??value)));res.emit('end');});
    };return req;
  };
  const resolveSite=createPinnedDraftTitleResolver({
    now:()=>NOW,resolve4:opts.resolve4??(async()=>['93.184.216.34']),
    loadConsent:async(b,s)=>{assert.deepEqual(b,binding);s.throwIfAborted();return opts.loadConsent?opts.loadConsent():consent;},
    loadCredential:async(b,c,s)=>{loads++;assert.deepEqual(b,binding);assert.equal(c,consent.consent_id);
      s.throwIfAborted();return opts.loadCredential?opts.loadCredential():credential;},request:mock
  });
  return {resolveSite,calls,backup,loads:()=>loads,title:()=>title};
}
function signal(){return new AbortController().signal;}
test('central broker connects to exact native protocol, writes and restores under one standing grant',async t=>{
  const db=new DatabaseSync(':memory:');t.after(()=>db.close());
  for(const f of ['schema.sql','schema-direct-draft-title.sql'])db.exec(readFileSync(new URL('../'+f,import.meta.url),'utf8'));
  db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')").run(id.subject,id.tenant_id,id.subject);
  db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").run(id.site_id,id.tenant_id,id.origin);
  db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)').run(id.site_id,id.tenant_id,id.subject);
  db.prepare('INSERT INTO central_direct_draft_title_grants(grant_id,tenant_id,subject,site_id,origin,post_id,approved_at,expires_at) VALUES (?,?,?,?,?,?,?,?)').run(grantId,id.tenant_id,id.subject,id.site_id,id.origin,id.post_id,NOW/1000-60,NOW/1000+3600);
  const registry={prepare(sql){const stmt=db.prepare(sql);return {bind(...args){return {
    async first(){return stmt.get(...args);},async run(){return {success:true,meta:stmt.run(...args)};}
  };}};}};
  const f=fixture();
  const titleKey=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
  const broker=createDirectDraftTitleBroker({registry,titleKey,resolveSite:f.resolveSite,now:()=>NOW});
  assert.equal((await broker.directDraftTitle({...id,title:'Updated title'})).state,'verified');
  assert.equal(f.title(),'Updated title');
  assert.equal((await broker.directDraftTitle({...id,request_id:'request-restore01',title:'Original title'})).state,'verified');
  assert.equal(f.title(),'Original title');
  assert.deepEqual(f.calls,['prepare','apply','read','prepare','apply','read']);
  assert.equal(f.backup.get(requestId('apply',id.request_id)).title,'Original title');
  assert.equal(db.prepare("SELECT count(*) n FROM central_direct_draft_title_requests WHERE state='verified'").get().n,2);
  assert.equal(db.prepare('SELECT count(*) n FROM central_draft_title_locks').get().n,0);
});
test('unapproved scope, owner, target, grant, expiry or changed consent deny',async()=>{
  for(const c of [
    {...consent,scope:'wpconnector:read'}, {...consent,subject:'999999999'},
    {...consent,post_id:24},{...consent,grant_id:'different-grant01'},
    {...consent,expires_at:NOW},{...consent,administrator_approved:false},
    {...consent,revoked_at:NOW},{...consent,expires_at:NOW+2592000001}
  ]){
    const f=fixture({loadConsent:()=>c}),s=signal(),port=await f.resolveSite(id,grantId,s);
    await assert.rejects(port.prepareDraftTitle(id,s));assert.equal(f.loads(),0);assert.deepEqual(f.calls,[]);
  }
  let n=0;
  const f=fixture({loadConsent:()=>++n===1?consent:{...consent,consent_id:'changed-consent01'}});
  const s=signal(),p=await f.resolveSite(id,grantId,s);
  await assert.rejects(p.prepareDraftTitle(id,s));assert.deepEqual(f.calls,[]);
});
test('private or mixed DNS blocks before any scoped credential lookup',async()=>{
  for(const ips of [[],['127.0.0.1'],['10.1.1.1'],['93.184.216.34','169.254.169.254'],['::1']]){
    const f=fixture({resolve4:async()=>ips}),s=signal(),port=await f.resolveSite(id,grantId,s);
    await assert.rejects(port.prepareDraftTitle(id,s));assert.equal(f.loads(),0);assert.deepEqual(f.calls,[]);
  }
});
test('wrong token binding, consent, audience, scope and expiration deny before dispatch',async()=>{
  for(const c of [null,{...credential,scope:'wpconnector:read'},
    {...credential,scope:'wpconnector:read wpconnector:files wpconnector:draft-title'},
    {...credential,post_id:24},{...credential,consent_id:'different-consent01'},
    {...credential,grant_id:'different-grant01'},{...credential,expires_at:NOW},
    {...credential,expires_at:NOW+900001},{...credential,audience:'https://wrong.example.org'},
    {...credential,token:'not-a-native-token'}]){
    const f=fixture({loadCredential:()=>c}),s=signal(),port=await f.resolveSite(id,grantId,s);
    await assert.rejects(port.prepareDraftTitle(id,s));assert.deepEqual(f.calls,[]);
  }
});
test('recheck consent after loading token prevents revoked dispatch',async()=>{
  let revoked=false;
  const f=fixture({loadConsent:()=>({...consent,revoked_at:revoked?NOW:null}),
    loadCredential:()=>{revoked=true;return credential;}});
  const s=signal(),port=await f.resolveSite(id,grantId,s);
  await assert.rejects(port.prepareDraftTitle(id,s));assert.deepEqual(f.calls,[]);
});
test('no arbitrary payload, action, site, title or recovery reference crosses native transport',async()=>{
  const f=fixture(),s=signal(),p=await f.resolveSite(id,grantId,s);
  for(const x of [{...id,post_id:24},{...id,origin:'https://wrong.example.org'},{...id,url:id.origin}])
    await assert.rejects(p.prepareDraftTitle(x,s));
  const a={...id,title:'<bad>',snapshot:'b'.repeat(64),recovery_id:requestId('apply',id.request_id)};
  for(const x of [a,{...a,title:'Allowed',recovery_id:'wrong-recovery-id'},
    {...a,title:'Allowed',snapshot:'wrong'},{...a,title:'Allowed',status:'publish'}])await assert.rejects(p.applyDraftTitle(x,s));
  assert.deepEqual(f.calls,[]);
});
test('rejects wrong native receipt, target, status, phase, redirect and oversized body',async()=>{
  const edits=[
    x=>({...x,id:'wrong'}),
    x=>{x.result.isError=true;return x;},
    x=>{x.result.structuredContent.result.data.post_id=24;return x;},
    x=>{x.result.structuredContent.result.data.status='publish';return x;},
    x=>{x.result.structuredContent.result.data.recovery_id='wrong-recovery-id';return x;},
    x=>{x.result.structuredContent.result.data.unexpected=true;return x;},
    x=>{x.result.structuredContent.result.dry_run=true;return x;},
    x=>({...x,extra:'x'.repeat(70000)})
  ];
  for(const opts of [...edits.map(change=>({change})),{status:302},{status:403},{headers:{'content-encoding':'gzip'}}]){
    const f=fixture(opts),s=signal(),p=await f.resolveSite(id,grantId,s);
    await assert.rejects(p.prepareDraftTitle(id,s));
  }
});
test('cancellation during DNS or credential load cannot dispatch a late request',async()=>{
  for(const stage of ['dns','credential']){
    let release,entered;
    const ready=new Promise(r=>entered=r),stall=new Promise(r=>release=r);
    const f=fixture(stage==='dns'?{resolve4:()=>{entered();return stall;}}:
      {loadCredential:()=>{entered();return stall;}});
    const ctl=new AbortController(),p=await f.resolveSite(id,grantId,ctl.signal);
    const pending=p.prepareDraftTitle(id,ctl.signal);
    await ready;ctl.abort();await assert.rejects(pending);
    release(stage==='dns'?['93.184.216.34']:credential);
    await new Promise(r=>setImmediate(r));assert.deepEqual(f.calls,[]);
  }
});
