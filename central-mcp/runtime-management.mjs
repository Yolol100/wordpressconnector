// Isolated Worker + D1 + real MCP SDK fixture. No production authorization
// server, site credentials or WordPress instance; never deploy these workers.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {Miniflare,Response,convertV4MiniflareOptions} from 'miniflare';
import {createManagementBroker,createManagementApproval} from './src/management-broker.mjs';
import {CAPABILITIES,operation,nativePlan} from './src/management-policy.mjs';

const origin='https://site.example.org',resource='https://fixture-mcp.example/mcp',issuer='https://fixture-auth.example';
const tenant='fixture-tenant',subject='123456789',siteId='fixture-site',readToken='synthetic-read-token',writeToken='synthetic-management-token';
const owner=Object.freeze({fixture:'owner-consent'}),hash=x=>createHash('sha256').update(x).digest('hex');
const fields=['tenant_id','subject','site_id','origin','request_id','capability','target_key'];
const fixture={
  file_text:{target:{path:'wp-content/themes/fixture/style.css'},before:'/* old */',next:'/* new */'},
  elementor_heading:{target:{post_id:71,element_id:'heading01'},before:'Original heading',next:'New heading'},
  woocommerce_draft_name:{target:{product_id:82},before:'Original product',next:'New product'},
};
const common={modules:true,compatibilityDate:'2026-11-22',compatibilityFlags:['nodejs_compat','global_fetch_strictly_public']};
const calls=[],denied=[];let broker;
const block=async req=>{denied.push(new URL(req.url).hostname);return new Response(null,{status:403});};
const mf=new Miniflare(await convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[
  {...common,name:'driver',routes:['fixture-driver.example/*'],script:`export default {async fetch(req,env){const headers=new Headers(req.headers);headers.set('host','fixture-mcp.example');return env.RESOURCE.fetch(new Request(${JSON.stringify(resource)},{method:req.method,headers,body:req.body}));}}`,
    serviceBindings:{RESOURCE:'resource'},outboundService:block},
  {...common,name:'resource',scriptPath:'.cloudflare/output/v1/workers/default/bundle/worker.js',routes:['fixture-mcp.example/*'],
    bindings:{MCP_SERVER_URL:resource,AUTH_SERVER_URL:issuer,DEPLOYMENT_MODE:'staging',SITE_MANAGEMENT_ENABLED:'1',SITE_MANAGEMENT_ORIGIN:origin},
    serviceBindings:{AUTH_SERVER:'fixture-auth',SITE_MANAGEMENT_BROKER:'fixture-broker'},d1Databases:{REGISTRY:'management-db'},outboundService:block},
  {...common,name:'fixture-auth',script:`import {WorkerEntrypoint} from 'cloudflare:workers';export default class extends WorkerEntrypoint {
    fetch(){return new Response(null,{status:404});}
    async validateToken(aud,token){if(aud!==${JSON.stringify(resource)}||![${JSON.stringify(readToken)},${JSON.stringify(writeToken)}].includes(token))return null;
      return {props:{tenantId:${JSON.stringify(tenant)},userId:${JSON.stringify(subject)}},audience:aud,expiresAt:Math.floor(Date.now()/1000)+60,
        userId:${JSON.stringify(subject)},clientId:'fixture-client',scope:token===${JSON.stringify(writeToken)}?${JSON.stringify(['sites:read',...Object.values(CAPABILITIES).map(x=>x.scope)])}:['sites:read']};}
  }`,outboundService:block},
  {...common,name:'fixture-broker',script:`import {WorkerEntrypoint} from 'cloudflare:workers';export default class extends WorkerEntrypoint {
    fetch(){return new Response(null,{status:404});}
    async manage(input){const r=await this.env.LOCAL.fetch(new Request('https://fixture-private.example/manage',{method:'POST',headers:{'content-type':'application/json'},body:JSON.stringify(input)}));if(r.status!==200)throw Error('Denied');return r.json();}
  }`,serviceBindings:{LOCAL:async req=>{
    assert.equal(req.url,'https://fixture-private.example/manage');assert.equal(req.headers.has('authorization'),false);
    assert.equal(req.headers.has('cookie'),false);
    try{return Response.json(await broker.manage(await req.json()));}catch{return new Response(null,{status:403});}
  }},outboundService:block},
]}));
let id=0;
async function rpc(token,method,params={}){
  const headers={host:'fixture-mcp.example',authorization:'Bearer '+token,'content-type':'application/json',accept:'application/json, text/event-stream',
    'mcp-protocol-version':'2026-07-28','mcp-method':method,...(params.name?{'mcp-name':params.name}:{})};
  const r=await mf.dispatchFetch('https://fixture-driver.example/mcp',{method:'POST',headers,body:JSON.stringify({jsonrpc:'2.0',id:++id,method,
    params:{...params,_meta:{'io.modelcontextprotocol/protocolVersion':'2026-07-28','io.modelcontextprotocol/clientInfo':{name:'fixture',version:'1.0'},'io.modelcontextprotocol/clientCapabilities':{}}}})});
  const raw=await r.text();let payload;try{payload=JSON.parse(raw);}catch{const s=raw.split('\n').find(x=>x.startsWith('data:'));if(s)payload=JSON.parse(s.slice(5));}
  return {status:r.status,payload};
}
function result(r){assert.equal(r.status,200,JSON.stringify(r.payload));assert.ok(r.payload?.result,JSON.stringify(r.payload));return r.payload.result;}
function data(r){const x=result(r);assert.notEqual(x.isError,true,JSON.stringify(x));return JSON.parse(x.content[0].text);}
const call=(token,name,args)=>rpc(token,'tools/call',{name,arguments:args});
const pass=s=>console.log('PASS '+s);
try{
  const db=await mf.getD1Database('REGISTRY','resource');
  for(const name of ['schema.sql','schema-management.sql']){
    const sql=await readFile(name,'utf8');await db.batch(sql.replace(/^--.*$/gm,'').split(';').map(x=>x.trim()).filter(Boolean).map(x=>db.prepare(x)));
  }
  await db.batch([
    db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").bind(siteId,tenant,origin),
    db.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)").bind(siteId,tenant,subject),
    db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active',CURRENT_TIMESTAMP)").bind(subject,tenant,subject),
  ]);
  const states=new Map();
  const raw=(capability,value,suffix)=>({tenant_id:tenant,subject,site_id:siteId,origin,
    request_id:'runtime-'+capability+'-'+suffix,capability,target:fixture[capability].target,value});
  for(const capability of Object.keys(fixture)){
    const op=operation(raw(capability,fixture[capability].next,'change'),origin);
    await db.prepare('INSERT INTO central_management_grants(tenant_id,subject,site_id,capability,target_key,grant_epoch,approved_at) VALUES (?,?,?,?,?,?,?)')
      .bind(tenant,subject,siteId,capability,op.target_key,hash(capability),Math.floor(Date.now()/1000)-1).run();
    states.set(capability,{value:fixture[capability].before,rev:1});
  }
  const key=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
  const snapshot=s=>hash(JSON.stringify([s.value,s.rev]));
  const get=input=>{assert.equal(input.origin,origin);assert.equal(input.site_id,siteId);assert.deepEqual(input.target,fixture[input.capability].target);return states.get(input.capability);};
  const receipt=(input,extra)=>({...Object.fromEntries(fields.map(k=>[k,input[k]])),environment:'staging',native_scope:CAPABILITIES[input.capability].nativeScope,...extra});
  const site={
    async preview(i,signal){signal.throwIfAborted();calls.push(['preview',i.capability]);const s=get(i);return receipt(i,{snapshot:snapshot(s),value:s.value});},
    async read(i,signal){signal.throwIfAborted();calls.push(['read',i.capability]);assert.ok(!Object.hasOwn(i,'value'));const s=get(i);return receipt(i,{snapshot:snapshot(s),value:s.value});},
    async apply(i,signal){signal.throwIfAborted();calls.push(['apply',i.capability]);const s=get(i);assert.equal(i.snapshot,snapshot(s));
      const op=operation(raw(i.capability,i.value,i.request_id.split('-').at(-1)),origin);
      assert.equal(i.request_id,op.request_id);
      assert.deepEqual(i.native_request,nativePlan(op,{snapshot:i.snapshot,before_sha256:i.capability==='file_text'?hash(s.value):undefined}).apply);
      s.value=i.value;s.rev++;return receipt(i,{state:'applied'});}
  };
  const cfg={registry:db,origin,key,site};
  broker=createManagementBroker(cfg);
  const approval=createManagementApproval({...cfg,verifyOwner:async(i,ctx,signal)=>{signal.throwIfAborted();assert.equal(ctx,owner);
    assert.equal(i.before,get(i).value);const {target,before,value,...binding}=i;return {...binding,administrator_approved:true,verified_at:Math.floor(Date.now()/1000)};}});
  assert.equal((await rpc('invalid','tools/list')).status,401);
  assert.ok(result(await rpc(readToken,'server/discover')).supportedVersions.includes('2026-07-28'));
  const listed=result(await rpc(readToken,'tools/list')).tools;
  assert.deepEqual(listed.map(t=>t.name).sort(),['wordpress_management_apply','wordpress_management_preview','wordpress_site_read_plan','wordpress_sites_list']);
  assert.equal(listed.find(t=>t.name==='wordpress_management_apply').annotations.readOnlyHint,false);
  assert.equal(listed.find(t=>t.name==='wordpress_management_apply').annotations.destructiveHint,true);
  assert.equal(listed.find(t=>t.name==='wordpress_management_preview').annotations.readOnlyHint,false);
  pass('real SDK discovery and conditional tool registration');
  const args=i=>{const {tenant_id,subject,origin,...a}=i;return a;};
  for(const capability of Object.keys(fixture)){
    const i=raw(capability,fixture[capability].next,'change');
    assert.equal(result(await call(readToken,'wordpress_management_preview',args(i))).isError,true);
    assert.equal(calls.filter(x=>x[1]===capability).length,0);
    const p=data(await call(writeToken,'wordpress_management_preview',args(i)));
    assert.equal(p.before,fixture[capability].before);assert.equal(p.proposed,i.value);
    assert.equal(result(await call(writeToken,'wordpress_management_apply',args(i))).isError,true);
    await approval.approve(i,owner);
    assert.equal(data(await call(writeToken,'wordpress_management_apply',args(i))).value,i.value);
    assert.deepEqual(calls.slice(-3),[['read',capability],['apply',capability],['read',capability]]);
    const restore=raw(capability,fixture[capability].before,'restore');
    assert.equal(data(await call(writeToken,'wordpress_management_preview',args(restore))).before,i.value);
    await approval.approve(restore,owner);
    assert.equal(data(await call(writeToken,'wordpress_management_apply',args(restore))).value,restore.value);
    assert.equal(states.get(capability).value,restore.value);
    pass(capability+' through Worker -> private RPC -> D1 -> synthetic native port; restore verified');
  }
  const final=await db.prepare('SELECT count(*) AS n FROM central_management_intents WHERE verified_at IS NOT NULL').first();
  assert.equal(final.n,6);assert.deepEqual(denied,[]);
  pass('six verified local intents; no outbound requests');
}finally{await mf.dispose();}
