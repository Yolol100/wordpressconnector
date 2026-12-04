// Isolated cross-language acceptance: real central broker, real WordPress
// OAuth/MCP + MariaDB; only the HTTP/TLS wire is replaced by a private pipe.
// No site enrollment, Cloudflare runtime, real owner consent or public I/O.
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {once,EventEmitter} from 'node:events';
import {createInterface} from 'node:readline';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createPinnedDraftTitleResolver,WP_DRAFT_TITLE_SCOPE} from './src/native-draft-title-port.mjs';
import {createDirectDraftTitleBroker} from './src/direct-draft-title-broker.mjs';
import {NATIVE_MCP_PATH} from './src/wordpress-oauth-contract.mjs';
import {STAGING} from './staging-config.mjs';

const container=process.env.WPCONNECTOR_DRAFT_BRIDGE_CONTAINER;
if(!/^wpdt-bridge-[a-f0-9]{10}-wp$/.test(container??''))throw Error('Disposable bridge container required');
const php=spawn('docker',['exec','-i',container,'php','/src/tests/central-draft-title-native-runtime.php','bridge'],
  {stdio:['pipe','pipe','pipe']});
// Never expose the fixture's private token or raw response.
php.stderr.resume();
const closed=once(php,'close');
const reader=createInterface({input:php.stdout,crlfDelay:Infinity})[Symbol.asyncIterator]();
const next=async()=>{
  let timer;
  try{
    const item=await Promise.race([reader.next(),new Promise((_,reject)=>{timer=setTimeout(()=>reject(Error('Bridge deadline')),10000);})]);
    if(item.done)throw Error('Bridge terminated');
    return JSON.parse(item.value);
  }finally{clearTimeout(timer);}
};
const db=new DatabaseSync(':memory:');
try{
  const ready=await next();
  if(ready.ready!==true||!Number.isSafeInteger(ready.post_id)||ready.post_id<1||
     typeof ready.token!=='string'||!/^[A-Za-z0-9_-]{43}$/.test(ready.token)||
     !Number.isSafeInteger(ready.grant_expires_at)||ready.grant_expires_at<=Date.now())throw Error('Native fixture not ready');
  const now=Date.now(),sec=Math.floor(now/1000);
  const id={tenant_id:STAGING.tenant,subject:'123456789',site_id:'fixture-site',
    origin:'https://draft-fixture.example.org',post_id:ready.post_id};
  const binding={...id,grant_id:'grant-fixture-site'};
  const consent={...binding,consent_id:'consent-fixture01',administrator_approved:true,
    scope:WP_DRAFT_TITLE_SCOPE,approved_at:now,expires_at:ready.grant_expires_at,revoked_at:null};
  const cred={...binding,consent_id:consent.consent_id,audience:id.origin+NATIVE_MCP_PATH,
    scope:WP_DRAFT_TITLE_SCOPE,token:ready.token,expires_at:now+800000};
  let persisted,revoked=false;
  const phases=[];
  const privateRequest=(url,options,callback)=>{
    if(url.href!==id.origin+NATIVE_MCP_PATH||options.servername!=='draft-fixture.example.org'||
       options.rejectUnauthorized!==true||options.agent!==false||
       options.headers.authorization!=='Bearer '+ready.token)throw Error('Unexpected wire boundary');
    options.lookup(url.hostname,{},(e,ip,family)=>{
      if(e||ip!=='93.184.216.34'||family!==4)throw Error('Unexpected synthetic DNS pin');
    });
    const req=new EventEmitter();req.destroy=()=>{};
    req.end=body=>{
      phases.push(JSON.parse(body).params.arguments.action.split('.').at(-1));
      // No actual network request is made by this fixture transport.
      php.stdin.write(JSON.stringify({body,headers:options.headers})+'\n');
      void next().then(packet=>{
        persisted=packet.persisted;
        const res=new EventEmitter();res.statusCode=packet.status;
        res.headers={'content-type':'application/json'};res.destroy=()=>{};
        callback(res);res.emit('data',Buffer.from(JSON.stringify(packet.body)));res.emit('end');
      },()=>req.emit('error',Error('Native fixture pipe failed')));
    };
    return req;
  };
  const resolveSite=createPinnedDraftTitleResolver({
    loadConsent:async b=>{assert.deepEqual(b,binding);return {...consent,revoked_at:revoked?Date.now():null};},
    loadCredential:async (b,c)=>{assert.deepEqual(b,binding);assert.equal(c,consent.consent_id);return cred;},
    resolve4:async()=>['93.184.216.34'],request:privateRequest
  });
  for(const f of ['schema.sql','schema-direct-draft-title.sql'])db.exec(readFileSync(new URL(f,import.meta.url),'utf8'));
  db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')").run(id.subject,id.tenant_id,id.subject);
  db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").run(id.site_id,id.tenant_id,id.origin);
  db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)').run(id.site_id,id.tenant_id,id.subject);
  db.prepare('INSERT INTO central_direct_draft_title_grants(grant_id,tenant_id,subject,site_id,origin,post_id,approved_at,expires_at) VALUES (?,?,?,?,?,?,?,?)').run(binding.grant_id,id.tenant_id,id.subject,id.site_id,id.origin,id.post_id,sec,Math.floor(ready.grant_expires_at/1000));
  const registry={prepare(sql){const stmt=db.prepare(sql);return {bind(...args){return {
    async first(){return stmt.get(...args);},async run(){return {success:true,meta:stmt.run(...args)};}
  };}};}};
  const titleKey=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
  const broker=createDirectDraftTitleBroker({registry,titleKey,resolveSite});
  const check=title=>assert.deepEqual(persisted,{title,status:'draft',content:'Unrelated fixture body',
    excerpt:'Unrelated excerpt',other_title:'Other fixture'});
  const started=performance.now();
  const updated="Central native title \u03a9 ' verified";
  assert.equal((await broker.directDraftTitle({...id,request_id:'bridge-change001',title:updated})).state,'verified');
  check(updated);
  console.log('PASS central broker -> real WordPress native prepare/apply/read + independent database readback');
  assert.equal((await broker.directDraftTitle({...id,request_id:'bridge-restore01',title:'Original fixture title'})).state,'verified');
  check('Original fixture title');
  console.log('PASS central broker -> real WordPress native restore and independent database readback');
  assert.deepEqual(phases,['prepare','apply','read','prepare','apply','read']);
  assert.equal(db.prepare("SELECT count(*) n FROM central_direct_draft_title_requests WHERE state='verified'").get().n,2);
  assert.equal(db.prepare('SELECT count(*) n FROM central_draft_title_locks').get().n,0);
  revoked=true;
  await assert.rejects(broker.directDraftTitle({...id,request_id:'bridge-denied001',title:'Must not write'}));
  assert.equal(phases.length,6);
  console.log('PASS revoked private consent prevents native dispatch; no unresolved successful-write locks');
  console.log('CENTRAL_NATIVE_BRIDGE_PASS '+Math.round(performance.now()-started)+'ms (isolated pipe; not internet latency)');
}finally{
  db.close();php.stdin.end();
  let timer;
  try{await Promise.race([closed,new Promise(resolve=>{timer=setTimeout(()=>{php.kill();resolve();},2000);})]);}
  finally{clearTimeout(timer);}
}
