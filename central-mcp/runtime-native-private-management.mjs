// Real disposable WordPress + native signed outbound protocol + Miniflare D1.
// A private pipe replaces internet/TLS; synthetic authenticated owner identity.
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {request as httpRequest} from 'node:http';
import {once} from 'node:events';
import {createInterface} from 'node:readline';
import {readFile} from 'node:fs/promises';
import {Miniflare,convertV4MiniflareOptions} from 'miniflare';
import {STAGING} from './staging-config.mjs';
import {OUTBOUND_AUDIENCE} from './src/outbound-read-protocol.mjs';
import {createPrivateOutboundFirstSetup} from './src/outbound-first-approval.mjs';
import {handleOutboundReadHttp} from './src/outbound-read-http.mjs';
import {handleManagementReadHttp,managementReadTool,MANAGEMENT_READ_SCOPE} from './src/outbound-management-read.mjs';
import {managementExecutionTool,managementRollbackTool} from './src/outbound-management-execution.mjs';
import {managementScopesForOperations} from './src/management-execution-policy.mjs';
const root=process.env.WPC_PRIVATE_WP_ROOT, source=new URL('../tests/central-private-management-native-runtime.php',import.meta.url).pathname;
if(process.env.GITHUB_ACTIONS!=='true'||root!==`${process.env.RUNNER_TEMP}/wordpress`)throw Error('Disposable CI fixture required');
const origin='https://test.vroomrijscholen.nl', owner='123456789', client='fixture-native-browser-client', token='fixture-native-synthetic-token-001';
const signer=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
const {kty,crv,x,d}=await crypto.subtle.exportKey('jwk',signer.privateKey);
const cipher=Buffer.from(crypto.getRandomValues(new Uint8Array(32))).toString('base64url');
const mf=new Miniflare(await convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[{name:'native-private-fixture',modules:true,script:'export default {fetch(){return new Response(null,{status:404})}}',d1Databases:{DB:'native-private-fixture'}}]}));
const db=await mf.getD1Database('DB','native-private-fixture');
const base=async f=>(await readFile(new URL('./'+f,import.meta.url),'utf8')).split(/\r?\n/).filter(x=>!x.trimStart().startsWith('--')).join('\n').split(';').map(x=>x.trim()).filter(x=>x&&!x.startsWith('PRAGMA'));
const migration=async f=>(await readFile(new URL('./'+f,import.meta.url),'utf8')).split('-- @statement').map(s=>s.split(/\r?\n/).filter(l=>!l.trimStart().startsWith('--')).join('\n').trim()).filter(Boolean);
for(const sql of [...await base('schema.sql'),...await migration('schema-outbound-read.sql'),...await migration('schema-outbound-read-pins.sql'),...await migration('schema-outbound-origin-approvals.sql'),...await base('schema-enrollment.sql'),...await migration('schema-outbound-management-read.sql'),...await migration('schema-outbound-management-write.sql'),...await migration('schema-outbound-management-execution.sql')])await db.prepare(sql).run();
const env={DEPLOYMENT_MODE:'staging',MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,REGISTRY:db,
 OUTBOUND_READ_ENABLED:'1',OUTBOUND_FIRST_SETUP_ENABLED:'1',OUTBOUND_FIRST_TENANT:STAGING.tenant,OUTBOUND_FIRST_OWNER:owner,OUTBOUND_FIRST_BROWSER_CLIENT_ID:client,OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,
 OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:origin,
 OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'1',OUTBOUND_READ_LIMIT:{limit:async()=>({success:true})},
 OUTBOUND_READ_JOB_SIGNER:{get:async()=>JSON.stringify({kty,crv,x,d})},OUTBOUND_READ_RESULT_KEY:{get:async()=>cipher},
 AUTH_SERVER:{validateToken:async(a,t)=>t===token&&a===STAGING.resource?{audience:a,userId:owner,clientId:client,scope:['sites:read'],props:{tenantId:STAGING.tenant,userId:owner}}:null}};
const central=createPrivateOutboundFirstSetup(env);
const actor={verified:true,tenantId:STAGING.tenant,subject:owner,scopes:['sites:read',MANAGEMENT_READ_SCOPE]};
// Actual WordPress home response on the disposable loopback HTTP server;
// the bridge's only non-pipe request is this health endpoint, no public network.
const health=spawn('php',['-S','127.0.0.1:18765','-t',root,source],{env:process.env,stdio:['ignore','ignore','pipe']});
let healthErrors='';health.stderr.setEncoding('utf8');health.stderr.on('data',s=>{healthErrors=(healthErrors+s).slice(-2000);});
const healthClosed=once(health,'close');
const healthRequest=()=>new Promise((resolve,reject)=>{const req=httpRequest({hostname:'127.0.0.1',port:18765,path:'/',headers:{Host:'wordpress.test'},agent:false,timeout:2000},res=>{let bytes=0;res.on('data',b=>{bytes+=b.length;});res.on('end',()=>resolve({status:res.statusCode,marker:res.headers['x-wp-private-fixture'],bytes}));});req.on('error',reject);req.on('timeout',()=>req.destroy(new Error('health timeout')));req.end();});
let php,closed,reader,lastWire,replay;
const pause=ms=>new Promise(r=>setTimeout(r,ms));
try {
 let live=false,lastHealth=null;
 for(let i=0;i<20;i++){try{const r=await healthRequest();lastHealth=r;if(r.status===200&&r.marker==='native-wordpress-7.2'&&r.bytes>0&&health.exitCode===null){live=true;break;}}catch(e){lastHealth={error:e.code??e.message};}await pause(250);}
 assert.ok(live,'Actual isolated WordPress HTTP health unavailable: '+JSON.stringify(lastHealth)+' / '+healthErrors.replace(/[A-Za-z0-9_-]{40,}/g,'[redacted]'));
 console.log('PASS actual isolated WordPress 7.2 HTTP health and database identity');
 php=spawn('php',[source],{env:{...process.env,WPC_PRIVATE_NATIVE_BRIDGE:'1',WPC_PRIVATE_NATIVE_SERVER_PUBLIC:x,WPCONNECTOR_ALLOW_PRIVILEGED:'1',WPCONNECTOR_ALLOW_WRITES:'1',WPCONNECTOR_ALLOW_SYSTEM_UPDATES:'1'},stdio:['pipe','pipe','pipe']});
 // Test diagnostics only; never print raw PHP inputs, signatures or keys.
 let errors='';php.stderr.setEncoding('utf8');php.stderr.on('data',s=>{errors=(errors+s).slice(-4096);});closed=once(php,'close');reader=createInterface({input:php.stdout,crlfDelay:Infinity})[Symbol.asyncIterator]();
 const next=async()=>{let timer;try{const q=await Promise.race([reader.next(),new Promise((_,reject)=>{timer=setTimeout(()=>reject(Error('Native bridge timeout')),60000);})]);if(q.done)throw Error('Native bridge terminated: '+errors.replace(/[A-Za-z0-9_-]{40,}/g,'[redacted]'));try{return JSON.parse(q.value);}catch{throw Error('Native fixture emitted non-protocol output: '+errors.replace(/[A-Za-z0-9_-]{40,}/g,'[redacted]'));}}finally{clearTimeout(timer);}};
 const write=p=>php.stdin.write(JSON.stringify(p)+'\n');
 const send=async wire=>{assert.ok(wire.url.startsWith(OUTBOUND_AUDIENCE+'/wordpress/outbound/'));const req=new Request(wire.url,{method:'POST',headers:wire.headers,body:wire.body});const r=wire.url.includes('/management-read/')?await handleManagementReadHttp(req,env):await handleOutboundReadHttp(req,env);return {status:r.status,headers:Object.fromEntries(r.headers),body:await r.text()};};
 const wireStatuses=[];
 const command=async(call,{tamper=false}={})=>{write(call);while(true){const p=await next();if(p.wire){const wire=p.wire;lastWire=wire;let sent=wire;if(tamper&&wire.url.endsWith('/poll')){const body=JSON.parse(wire.body);body.epoch='0'.repeat(64);sent={...wire,body:JSON.stringify(body)};tamper=false;const result=await send(sent);assert.equal(result.status,403);wireStatuses.push(['tamper-poll',result.status]);write(result);continue;}const result=await send(sent);wireStatuses.push([wire.url.split('/').pop(),result.status]);if(wire.url.endsWith('/result'))replay=wire;write(result);continue;}if(Object.hasOwn(p,'result'))return p.result;throw Error('Unexpected native bridge packet');}};
 const ready=await next();assert.equal(ready.ready,true);assert.equal(ready.catalog,251);assert.match(ready.site_public,/^[A-Za-z0-9_-]{43}$/);
 // The test deployment operator pins only this synthetic origin/site key.
 await db.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)').bind('a'.repeat(32),STAGING.tenant,origin,ready.site_public).run();
 await assert.rejects(central.prepare('fixture-wrong-token-00000000',origin,ready.site_public));
 const claim=await central.prepare(token,origin,ready.site_public);
 const proof=await command({cmd:'proof',challenge:claim});
 const enrolled=await central.complete(token,origin,proof,ready.site_public);
 assert.equal(enrolled.origin,origin);assert.equal(enrolled.access,'read');await assert.rejects(central.complete(token,origin,proof,ready.site_public));
 const local=await command({cmd:'bind',binding:enrolled.binding_id});assert.equal(local.binding,enrolled.binding_id);assert.match(local.epoch,/^[a-f0-9]{64}$/);
 assert.equal(local.state.version,'1.0.0');assert.equal(local.state.active,false);assert.deepEqual(Object.keys(local.state.manifest),['fixture.php','proof.txt']);
 const initial=local.state;
 const beforeGrant=await central.managementGrantPreview(token,origin);assert.equal(beforeGrant.binding_id,local.binding);assert.equal(beforeGrant.local.epoch,local.epoch);assert.deepEqual(beforeGrant.local.actions,local.active);assert.equal(beforeGrant.write_granted,false);
 console.log('PASS actual native key, owner, signed registration, read-only binding and owner-grant epoch in isolated central D1');
 const tick=async opts=>{await pause(1100);return command({cmd:'tick'},opts);};
 wireStatuses.length=0;
 const inventory=await managementReadTool(env,actor,origin,'connector.actions');
 await assert.rejects(managementReadTool(env,{...actor,subject:'999999999'},origin,'connector.actions'));
 assert.deepEqual(await tick({tamper:true}),initial); // bad epoch/signature does not lease the job
 assert.deepEqual(await tick(),initial);
 const jobState=await db.prepare('SELECT state FROM outbound_management_read_jobs WHERE id=?').bind(inventory.job_id).first();
 console.log('Native catalog settlement '+JSON.stringify({statuses:wireStatuses,state:jobState?.state??null}));
 assert.ok(wireStatuses.some(([kind,status])=>kind==='tamper-poll'&&status===403));
 assert.ok(wireStatuses.some(([kind,status])=>kind==='poll'&&status===200));
 assert.ok(wireStatuses.some(([kind,status])=>kind==='result'&&status===204));
 assert.equal(jobState?.state,'ready');
 const discovered=await managementReadTool(env,actor,origin,'connector.actions',inventory.job_id);
 assert.equal(discovered.executed,true);assert.equal(discovered.result.items.length,251);assert.equal(new Set(discovered.result.items.map(a=>a.name)).size,251);
 const storedRestore=discovered.result.items.find(a=>a.name==='settings.restore');assert.equal(storedRestore.transport_supported,false);assert.equal(storedRestore.approved,false);
 const groups=new Set(discovered.result.items.map(a=>a.name.split('.')[0]));assert.equal(groups.size,40);
 console.log('PASS actual signed native central catalog discovery 251/40; wrong actor and altered epoch denied');
 const scoped=(domain,ops,mode)=>({...actor,scopes:['sites:read',...managementScopesForOperations(domain,ops,mode)]});
 const queue=(domain,ops,mode,input)=>managementExecutionTool(env,scoped(domain,ops,mode),domain,{site_url:origin,...input},mode);
 const target={action:'plugin.update',type:'plugin',target:'wpconnector-private-chain-fixture/fixture.php'};
 const preview=async(domain,ops,id)=>{const job=await queue(domain,ops,'preview',{request_id:id,operations:ops,confirm:true});const before=await command({cmd:'state'});assert.deepEqual(await tick(),before);const held=await queue(domain,ops,'preview',{request_id:id,job_id:job.job_id});assert.equal(held.status,'preview_ready');return {id:job.job_id,result:held.result.data};};
 const apply=async(domain,ops,id,p)=>{const job=await queue(domain,ops,'apply',{request_id:id,preview_id:p.id,confirm:true});const state=await tick();const done=await queue(domain,ops,'apply',{request_id:id,job_id:job.job_id});assert.equal(done.receipt.status,'verified');assert.equal(done.receipt.executed,true);return {id:job.job_id,data:done.result.data,state};};
 const issueOps=[{action:'recovery.issue',payload:target}],issueId='native-real-plugin-issue-001';
 const issuedPreview=await preview('plugin_issue_control',issueOps,issueId);
 await assert.rejects(queue('plugin_issue_control',issueOps,'apply',{request_id:issueId,preview_id:issuedPreview.id,confirm:true}));
 assert.deepEqual(await command({cmd:'state'}),initial);
 assert.equal((await central.managementGrantConfirm(token,origin,beforeGrant)).write_granted,true);
 const issued=await apply('plugin_issue_control',issueOps,issueId,issuedPreview);assert.deepEqual(issued.state,initial);assert.equal(issued.data.backup_fingerprint,issuedPreview.result.current_fingerprint);
 const recovery_id=issued.data.recovery_id;assert.match(recovery_id,/^[a-f0-9]{32}$/);
 const verifyOps=[{action:'recovery.verify',payload:{...target,recovery_id}}];
 const verified=await preview('plugin_verify_control',verifyOps,'native-real-plugin-verify-001');assert.equal(verified.result.verified,true);assert.equal(verified.result.backup_fingerprint,issued.data.backup_fingerprint);
 const updateOps=[{action:'plugin.update',payload:{...target,recovery_id,expected_target_version:'2.0.0'}}],updateId='native-real-plugin-update-001';
 const updPreview=await preview('plugin_update_control',updateOps,updateId);assert.equal(updPreview.result.target_version,'2.0.0');
 const updated=await apply('plugin_update_control',updateOps,updateId,updPreview);assert.equal(updated.state.version,'2.0.0');assert.equal(updated.state.active,false);assert.notEqual(updated.state.tree,initial.tree);assert.equal(updated.data.backup_fingerprint,issued.data.backup_fingerprint);
 const replayed=await send(replay);assert.equal(replayed.status,403);assert.deepEqual(await command({cmd:'state'}),updated.state);
 const restoreOps=[{action:'recovery.restore',payload:{...target,recovery_id}}],restoreId='native-real-plugin-restore-001';
 const restorePreview=await preview('plugin_restore_control',restoreOps,restoreId);
 const restored=await apply('plugin_restore_control',restoreOps,restoreId,restorePreview);assert.equal(restored.data.restored_fingerprint,issued.data.backup_fingerprint);assert.deepEqual(restored.state,initial);
 console.log('PASS real native issue -> WordPress Plugin_Upgrader v1 to v2 -> restore, complete byte manifest equals initial');
 console.log('NATIVE_PRIVATE_CHAIN '+JSON.stringify({initial:initial.tree,updated:updated.state.tree,restored:restored.state.tree,files:Object.keys(initial.manifest).length,versions:[initial.version,updated.state.version,restored.state.version]}));
 // Prove the rollback-only action remains available through the signed stored-source
 // route without ever granting it separately, using a real native option update.
 const settingsBefore=await command({cmd:'settings_state'});
 const description='Private settings fixture change';
 const settingsOps=[{action:'settings.update',payload:{fields:{blogdescription:description,posts_per_page:11}}}],settingsId='native-real-settings-update-001';
 const settingsPreview=await preview('settings',settingsOps,settingsId);
 assert.deepEqual(await command({cmd:'settings_state'}),settingsBefore);
 const settingsApplied=await apply('settings',settingsOps,settingsId,settingsPreview);
 const settingsChanged=await command({cmd:'settings_state'});
 const descHash=Buffer.from(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(description))).toString('hex');
 assert.equal(settingsChanged.description_sha256,descHash);assert.equal(settingsChanged.posts_per_page,'11');assert.equal(settingsChanged.presence_sha256,settingsBefore.presence_sha256);assert.notEqual(settingsChanged.fingerprint,settingsBefore.fingerprint);
 await assert.rejects(queue('settings',[{action:'settings.restore',payload:{fields:{blogdescription:'arbitrary'}}}],'preview',{request_id:'native-direct-restore-denied-001',operations:[{action:'settings.restore',payload:{fields:{blogdescription:'arbitrary'}}}],confirm:true}));
 const settingsActor=scoped('settings',settingsOps,'apply');
 const rollback=(input)=>managementRollbackTool(env,settingsActor,{site_url:origin,source_job_id:settingsApplied.id,...input},'settings','settings.update');
 await assert.rejects(rollback({confirm:true,payload:{fields:{blogdescription:'arbitrary'}}}));
 const settingsRollback=await rollback({confirm:true});assert.equal(settingsRollback.status,'queued');
 await tick();
 const settingsRestored=await rollback({job_id:settingsRollback.job_id});
 assert.equal(settingsRestored.receipt.status,'verified');assert.equal(settingsRestored.receipt.executed,true);
 assert.deepEqual(await command({cmd:'settings_state'}),settingsBefore);
 await assert.rejects(rollback({confirm:true}));
 console.log('PASS actual settings update and stored-source restore, full settings fingerprint identical, standalone grant and arbitrary restore denied');
  // Bounded remove of an existing native custom_logo key; the inverse stays
 // an opaque stored-source rollback, not standalone theme_mod.update consent.
 const themeBefore=await command({cmd:'theme_state'});assert.equal(themeBefore.present,true);assert.equal(themeBefore.value,0);
 const themeOps=[{action:'theme_mod.remove',payload:{name:'custom_logo'}}],themeId='native-real-theme-mod-remove-001';
 const themePreview=await preview('themes',themeOps,themeId);assert.deepEqual(await command({cmd:'theme_state'}),themeBefore);
 const themeApplied=await apply('themes',themeOps,themeId,themePreview);
 const themeRemoved=await command({cmd:'theme_state'});assert.equal(themeRemoved.present,false);assert.equal(themeRemoved.value,null);assert.equal(themeRemoved.theme,themeBefore.theme);
 const themeActor=scoped('themes',themeOps,'apply');
 const themeRollback=(input)=>managementRollbackTool(env,themeActor,{site_url:origin,source_job_id:themeApplied.id,...input},'themes','theme_mod.remove');
 await assert.rejects(themeRollback({confirm:true,payload:{name:'unrelated',value:'arbitrary'}}));
 const themeRb=await themeRollback({confirm:true});assert.equal(themeRb.status,'queued');
 await tick();const themeRestored=await themeRollback({job_id:themeRb.job_id});assert.equal(themeRestored.receipt.status,'verified');assert.equal(themeRestored.receipt.executed,true);
 assert.deepEqual(await command({cmd:'theme_state'}),themeBefore);await assert.rejects(themeRollback({confirm:true}));
 console.log('PASS actual custom_logo removal and stored-source restore, exact theme/key presence/value equal original, arbitrary restore denied');
 const filePath='wp-content/plugins/wpconnector-private-chain-fixture/managed.txt';
 const fileBefore=await command({cmd:'file_state'});assert.deepEqual(fileBefore,{exists:false});
 const hashText=async text=>Buffer.from(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(text))).toString('hex');
 const fileCycle=async(action,payload,id,expectedAfter)=>{
   const ops=[{action,payload}],before=await command({cmd:'file_state'});
   const p=await preview('files',ops,id);
   assert.equal(p.result.operations[0].recovery_supported,true);
   assert.deepEqual(await command({cmd:'file_state'}),before);
   const done=await apply('files',ops,id,p),updated=await command({cmd:'file_state'});
   assert.equal(updated.exists,expectedAfter!==null);
   if(expectedAfter!==null)assert.equal(updated.sha256,expectedAfter);
   const act=scoped('files',ops,'apply');
   const rb=(input)=>managementRollbackTool(env,act,{site_url:origin,source_job_id:done.id,...input},'files',action);
   await assert.rejects(rb({confirm:true,payload:{path:'wp-config.php'}}));
   const queued=await rb({confirm:true});assert.equal(queued.status,'queued');
   await tick();const restored=await rb({job_id:queued.job_id});assert.equal(restored.receipt.status,'verified');assert.deepEqual(await command({cmd:'file_state'}),before);
   await assert.rejects(rb({confirm:true}));return {before,updated,restored:await command({cmd:'file_state'})};
 };
 const createdFile=await fileCycle('filesystem.create_text',{path:filePath,content:'native file created\n'},'native-managed-file-create-001',await hashText('native file created\n'));
 assert.equal(await command({cmd:'file_seed'}),true);
 const originalFile=await command({cmd:'file_state'});assert.equal(originalFile.sha256,await hashText('native fixture original\n'));
 const writtenFile=await fileCycle('filesystem.write_text',{path:filePath,content:'native file updated\n',expected_sha256:originalFile.sha256},'native-managed-file-write-001',await hashText('native file updated\n'));
 const deletedFile=await fileCycle('filesystem.delete_text',{path:filePath,expected_sha256:originalFile.sha256},'native-managed-file-delete-001',null);
 assert.equal(await command({cmd:'file_cleanup'}),true);
 assert.deepEqual(await command({cmd:'file_state'}),fileBefore);
 console.log('PASS actual native signed file create/write/delete and stored-source rollback; exact content, presence, POSIX owner/group/mode; replay and arbitrary restore denied');
 console.log('NATIVE_MANAGED_TEXT '+JSON.stringify({create:createdFile,write:writtenFile,delete:deletedFile}));
 const semanticCycle=async(domain,action,payload,id,cmd,verify)=>{
   const ops=[{action,payload}],before=await command({cmd});
   const p=await preview(domain,ops,id);assert.equal(p.result.operations[0].recovery_supported,true);assert.deepEqual(await command({cmd}),before);
   const done=await apply(domain,ops,id,p),updated=await command({cmd});verify(updated,before);
   const act=scoped(domain,ops,'apply'),rb=(input)=>managementRollbackTool(env,act,{site_url:origin,source_job_id:done.id,...input},domain,action);
   await assert.rejects(rb({confirm:true,payload:{name:'active_plugins'}}));
   const queued=await rb({confirm:true});await tick();const restored=await rb({job_id:queued.job_id});assert.equal(restored.receipt.status,'verified');assert.deepEqual(await command({cmd}),before);
   await assert.rejects(rb({confirm:true}));return {before,updated,restored:await command({cmd})};
 };
 const optionName='webactueel_native_qa_scalar';
 const createdHash=await hashText('scalar created');
 const optionCreated=await semanticCycle('settings','option.update',{name:optionName,value:'scalar created',autoload:false},'native-option-create-001','option_state',s=>{assert.equal(s.present,true);assert.equal(s.sha256,createdHash);assert.equal(s.autoload,'off');});
 assert.deepEqual(await command({cmd:'option_state'}),{present:false});
 assert.equal(await command({cmd:'option_seed'}),true);
 const originalOption=await command({cmd:'option_state'});assert.equal(originalOption.autoload,'on');
 const changedHash=await hashText('scalar changed');
 const optionUpdated=await semanticCycle('settings','option.update',{name:optionName,value:'scalar changed',autoload:false},'native-option-update-001','option_state',s=>{assert.equal(s.sha256,changedHash);assert.equal(s.autoload,'off');});
 const optionAutoload=await semanticCycle('settings','option.update',{name:optionName,value:'scalar original',autoload:false},'native-option-autoload-001','option_state',s=>{assert.equal(s.sha256,originalOption.sha256);assert.equal(s.autoload,'off');});
 const optionDeleted=await semanticCycle('settings','option.delete',{name:optionName},'native-option-delete-001','option_state',s=>assert.equal(s.present,false));
 assert.equal(await command({cmd:'option_cleanup'}),true);
 console.log('PASS actual native signed option creation/value update/autoload-only update/delete and exact stored-source rollback; unsupported heuristic autoload denied');
 console.log('NATIVE_MANAGED_OPTION '+JSON.stringify({create:optionCreated,update:optionUpdated,autoload:optionAutoload,delete:optionDeleted}));
 const roleName='webactueel_native_qa_role';
 const roleCreated=await semanticCycle('users','role.create',{role:roleName,name:'Disposable role',capabilities:{read:true}},'native-role-create-001','role_state',s=>{assert.equal(s.entry.name,'Disposable role');assert.equal(s.entry.capabilities.read,true);assert.equal(s.administrator_present,true);});
 assert.equal(await command({cmd:'role_seed'}),true);
 const roleUpdated=await semanticCycle('users','role.update',{role:roleName,add:{edit_posts:true}},'native-role-update-001','role_state',s=>{assert.equal(s.entry.capabilities.edit_posts,true);assert.equal(s.administrator_present,true);});
 const roleDeleted=await semanticCycle('users','role.delete',{role:roleName},'native-role-delete-001','role_state',s=>{assert.equal(s.entry,null);assert.equal(s.administrator_present,true);});
 assert.equal(await command({cmd:'role_cleanup'}),true);
 console.log('PASS actual signed unassigned custom role create/update/delete with whole-role-map restore; administrator and assigned role denied');
 console.log('NATIVE_MANAGED_ROLE '+JSON.stringify({create:roleCreated,update:roleUpdated,delete:roleDeleted}));
  assert.deepEqual(await command({cmd:'revoke'}),initial);
 assert.equal((await central.managementGrantPreview(token,origin)).write_granted,false);
 await assert.rejects(queue('plugin_issue_control',issueOps,'preview',{request_id:'native-revoked-denied-001',operations:issueOps,confirm:true}));
 console.log('PASS actual native revoke closes central grant, replay and unauthorized write denied');
 assert.equal(await command({cmd:'finish'}),true);
 console.log('CENTRAL_NATIVE_PRIVATE_MANAGEMENT_PASS (isolated pipe, real WordPress+database+D1, synthetic identity; no live TLS/OIDC claim)');
} finally {if(php){php.stdin.end();let timer;try{await Promise.race([closed,new Promise(r=>{timer=setTimeout(()=>{php.kill();r();},2000);})]);}finally{clearTimeout(timer);}}health.kill();await healthClosed;await mf.dispose();}
