import {approvedOrigins,approvedOrigin} from '../../src/staging-origins.mjs';
import {readProfile,profilePaths,PRODUCTION_READ,MANAGED_READ,ALL_ENROLLMENT_PATHS} from '../../src/native-read-profile.mjs';
// Existing auth Worker browser flow. No public credential or pairing RPC.
// The central browser client is pre-registered ONCE on the existing issuer,
// with the exact callback and public PKCE. No extra GitHub app or MCP server.
import {controlPlaneProfile} from '../../control-plane-profile.mjs';
import {boundedJson} from '../../src/site-read-broker.mjs';
import {PREPARE_INGRESS,ABORT_INGRESS,
  ID,HEX,WP_TOKEN,PKCE,exact,record,fail,digestHex,randomHex,challenge,bindingOf,wordpressAuthorizeUrl} from '../../src/wordpress-oauth-contract.mjs';
import {createEnrollmentSessionStore} from './enrollment-session.mjs';
import {configurationRequest,configurationPage,readConfigurationOrigin,publicEntryQuery} from './site-configuration.mjs';
export const enrollmentPaths=ALL_ENROLLMENT_PATHS;
const safeToken=x=>typeof x==='string'&&x.length>=20&&x.length<=4096&&!/[\s\x00-\x1f\x7f]/.test(x);
const safeId=x=>typeof x==='string'&&x.length>=3&&x.length<=2048&&!/[\s\x00-\x1f\x7f]/.test(x);
const cookie=(name,value,age)=>name+'='+value+'; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age='+age;
const headers=()=>new Headers({'cache-control':'no-store','referrer-policy':'no-referrer','x-content-type-options':'nosniff',
  'content-security-policy':"default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'"});
function reply(status,text,cookieName){
  const h=headers();h.set('content-type','text/plain; charset=utf-8');if(cookieName)h.set('set-cookie',cookie(cookieName,'',0));return new Response(text,{status,headers:h});
}
function redirect(url,browser,ttl,cookieName){
  const h=headers();h.set('location',url);h.set('set-cookie',cookie(cookieName,browser,ttl));return new Response(null,{status:302,headers:h});
}
function browserCookie(request,cookieName){
  const cookies=(request.headers.get('cookie')??'');
  if(cookies.length>8192)fail();
  const matches=cookies.split(';').map(x=>x.trim()).filter(x=>x.startsWith(cookieName+'=')).map(x=>x.slice(cookieName.length+1));
  if(matches.length!==1||!HEX.test(matches[0]))fail();return matches[0];
}
function callbackQuery(url,{issuer,wordpress=false}={}){
  const q=url.searchParams;
  if(url.search.length>4096||[...q.keys()].some(k=>q.getAll(k).length!==1)||
      [...q.keys()].some(k=>!['state','code','error','iss',...(wordpress?[]:['error_description','error_uri'])].includes(k)))fail();
  const state=q.get('state'),code=q.get('code'),error=q.get('error'),iss=q.get('iss');
  if(!state||!HEX.test(state)||Boolean(code)===Boolean(error)||(wordpress?iss!==issuer:(iss!==null&&iss!==issuer)))fail();
  if(code&&!(wordpress?WP_TOKEN.test(code):/^[A-Za-z0-9._~:-]{8,2048}$/.test(code)))fail();
  if(error&&!/^[a-z_]{3,80}$/.test(error))fail();
  return {state,code,error};
}
function principal(claims,env,selected){
  if(!record(claims)||claims.audience!==selected.resource||claims.clientId!==env.SITE_ENROLLMENT_CLIENT_ID||
      claims.userId!==env.GITHUB_ALLOWED_USER_ID||!record(claims.props)||claims.props.userId!==claims.userId||
      claims.props.tenantId!==selected.tenant||!Array.isArray(claims.scope)||claims.scope.length!==1||claims.scope[0]!=='sites:read')fail();
  return claims.userId;
}
async function privateCall(broker,url,value){
  const ctl=new AbortController();let timer;
  try{
    const limit=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new Error('Private broker timeout'));},4500);});
    const run=async()=>{
      const result=await broker.fetch(new Request(url,{method:'POST',redirect:'manual',signal:ctl.signal,
        headers:{'content-type':'application/json',accept:'application/json','cache-control':'no-store'},body:JSON.stringify(value)}));
      ctl.signal.throwIfAborted();
      if(!(result instanceof Response)||result.status!==200||result.redirected)fail();
      const ack=await boundedJson(result,512,ctl.signal);
      ctl.signal.throwIfAborted();if(!exact(ack,['ok'])||ack.ok!==true)fail();return true;
    };
    return await Promise.race([run(),limit]);
  }finally{clearTimeout(timer);ctl.abort();}
}
export async function createEnrollmentController({env,exchangeCentral,validateCentral,revokeCentral,now=Date.now}={}){
  const control=controlPlaneProfile(env);
  if(!env||env.SITE_ENROLLMENT_ENABLED!=='1'||!control||
      !safeId(env.SITE_ENROLLMENT_CLIENT_ID)||!(/^[1-9][0-9]{2,19}$/).test(env.GITHUB_ALLOWED_USER_ID??'')||
      typeof env.SITE_ENROLLMENT_KEY?.get!=='function'||typeof env.SITE_ENROLLMENT?.reserve!=='function'||
      typeof env.SITE_ENROLLMENT?.complete!=='function'||typeof env.SITE_READ_BROKER?.fetch!=='function'||
      ![exchangeCentral,validateCentral,revokeCentral,now].every(f=>typeof f==='function'))fail();
  const selected=readProfile(env.SITE_ENROLLMENT_PROFILE);
  if(selected.issuer!==control.issuer||selected.resource!==control.resource||selected.tenant!==control.tenant)fail();
  const production=selected.id===PRODUCTION_READ;
  const paths=profilePaths(selected);
  const managed=selected.id===MANAGED_READ;
  const cookieName=production?'__Host-webactueel-production-enrollment':managed?'__Host-webactueel-managed-enrollment':'__Host-webactueel-site-enrollment';
  const forEnrollment=parameters=>(production||managed)?{...parameters,profile:selected.id}:parameters;
  const origins=approvedOrigins(env.SITE_ENROLLMENT_ORIGIN,env.SITE_ENROLLMENT_ORIGINS,production);
  const sessions=await createEnrollmentSessionStore({db:env.SITE_ENROLLMENT_SESSIONS,keyHex:await env.SITE_ENROLLMENT_KEY.get(),now,profile:selected.id});
  async function dispose(tokens){
    if(!tokens)return;
    // These are temporary central browser credentials, not the persistent WP
    // pair. Never send them to the private WordPress broker or the browser.
    for(const [token,hint] of [[tokens.refresh,'refresh_token'],[tokens.access,'access_token']]){
      if(safeToken(token)){try{await revokeCentral(token,hint);}catch{/* Expiry is the fallback; do not report remote success. */}}
    }
  }
  async function start(url){
    if(!publicEntryQuery(url,true))fail();
    return startApproved(approvedOrigin(url.searchParams.get('origin'),origins));
  }
  async function startApproved(origin,signal){
    approvedOrigin(origin,origins);
    signal?.throwIfAborted();
    const state=randomHex(),browser=randomHex(),verifier=randomHex();
    await sessions.put(state,browser,'central',now()+300000,{origin,verifier});
    const auth=new URL(selected.issuer+'/authorize');
    auth.search=new URLSearchParams({client_id:env.SITE_ENROLLMENT_CLIENT_ID,redirect_uri:selected.centralRedirect,
      response_type:'code',scope:'sites:read',resource:selected.resource,state,
      code_challenge:await challenge(verifier),code_challenge_method:'S256'}).toString();
    signal?.throwIfAborted();
    return redirect(auth.href,browser,300,cookieName);
  }
  async function configure(request){
    if(!configurationRequest(request,selected.id))return configurationPage(403,selected.id);
    if(request.method==='GET')return configurationPage(200,selected.id);
    if(request.method!=='POST')return configurationPage(405,selected.id);
    try{
      const origin=await readConfigurationOrigin(request,origins,selected.id);
      return await startApproved(origin,request.signal);
    }catch{return configurationPage(403,selected.id);}
  }
  async function central(request,url){
    const query=callbackQuery(url,{issuer:selected.issuer});
    const browser=browserCookie(request,cookieName),pending=await sessions.take(query.state,browser,'central');
    if(!exact(pending,['origin','verifier'])||typeof pending.verifier!=='string'||!PKCE.test(pending.verifier))fail();
    const origin=approvedOrigin(pending.origin,origins);
    if(query.error)return reply(403,'Connection cancelled. No WordPress permission was granted.',cookieName);
    let tokens,stored=false;
    try{
      const issuedAt=now();
      const pair=await exchangeCentral({code:query.code,code_verifier:pending.verifier,client_id:env.SITE_ENROLLMENT_CLIENT_ID,
        redirect_uri:selected.centralRedirect,resource:selected.resource,grant_type:'authorization_code'});
      // Capture any valid returned token for cleanup even on malformed metadata.
      tokens={access:pair?.access_token,refresh:pair?.refresh_token??null};
      if(!record(pair)||!safeToken(tokens.access)||(tokens.refresh!==null&&!safeToken(tokens.refresh))||
          String(pair.token_type??'').toLowerCase()!=='bearer'||!Number.isSafeInteger(pair.expires_in)||pair.expires_in<1||pair.expires_in>86400)fail();
      const subject=principal(await validateCentral(tokens.access),env,selected);
      const reservation=await env.SITE_ENROLLMENT.reserve(tokens.access,forEnrollment({origin}));
      if(!exact(reservation,['site_id','origin','secret','expires_at'])||reservation.origin!==origin||
          typeof reservation.site_id!=='string'||!ID.test(reservation.site_id)||typeof reservation.secret!=='string'||!HEX.test(reservation.secret))fail();
      const binding=bindingOf({site_id:reservation.site_id,tenant_id:selected.tenant,subject,origin,
        challenge_sha256:await digestHex(reservation.secret),expires_at:reservation.expires_at},origin,now(),false,selected.tenant);
      const nextState=randomHex(),nextBrowser=randomHex(),verifier=randomHex();
      const expiry=Math.min(binding.expires_at*1000,issuedAt+pair.expires_in*1000);
      const target=await wordpressAuthorizeUrl(origin,nextState,verifier,selected.id);
      const ttl=Math.floor((expiry-now())/1000);
      if(ttl<1)fail();
      await sessions.put(nextState,nextBrowser,'wordpress',expiry,{binding,secret:reservation.secret,verifier,tokens});
      stored=true;return redirect(target,nextBrowser,ttl,cookieName);
    }finally{if(!stored)await dispose(tokens);}
  }
  async function wordpress(request,url){
    // Read issuer before consuming state only after exact callback validation.
    const origin=approvedOrigin(url.searchParams.get('iss'),origins);
    const q=callbackQuery(url,{issuer:origin,wordpress:true});
    const pending=await sessions.take(q.state,browserCookie(request,cookieName),'wordpress');
    let binding,tokens,attempted=false,completed=false;
    try{
      if(!exact(pending,['binding','secret','verifier','tokens'])||!exact(pending.tokens,['access','refresh']))fail();
      tokens=pending.tokens;
      if(!safeToken(tokens.access)||(tokens.refresh!==null&&!safeToken(tokens.refresh)))fail();
      binding=bindingOf(pending.binding,origin,now(),false,selected.tenant);
      if(typeof pending.secret!=='string'||!HEX.test(pending.secret)||await digestHex(pending.secret)!==binding.challenge_sha256||
          typeof pending.verifier!=='string'||!PKCE.test(pending.verifier))fail();
      if(q.error)return reply(403,'WordPress permission denied. The website is not connected.',cookieName);
      if(principal(await validateCentral(tokens.access),env,selected)!==binding.subject)fail();
      attempted=true;
      // Only this private service sees the native code/verifier. No central
      // token, raw registry secret, admin cookie or arbitrary URL is forwarded.
      await privateCall(env.SITE_READ_BROKER,PREPARE_INGRESS,{binding,code:q.code,verifier:pending.verifier});
      const site=await env.SITE_ENROLLMENT.complete(tokens.access,forEnrollment({site_id:binding.site_id,origin,secret:pending.secret}));
      if(!exact(site,['site_id','site_url','access'])||site.site_id!==binding.site_id||site.site_url!==origin||site.access!=='read')fail();
      completed=true;
      return reply(200,'Website connected with read-only access. Return to the existing Webactueel Management app in ChatGPT.',cookieName);
    }finally{
      if(attempted&&!completed&&binding){try{await privateCall(env.SITE_READ_BROKER,ABORT_INGRESS,{binding});}catch{/* Locally uncertain records must be quarantined; never report success. */}}
      await dispose(tokens);
    }
  }
  return Object.freeze({async fetch(request){
    try{
      const url=new URL(request.url);
      if(!paths.includes(url.pathname))return reply(404,'Site connection unavailable.');
      if(url.pathname===selected.configure)return await configure(request);
      if(url.origin!==selected.issuer||request.method!=='GET'||request.headers.has('authorization'))fail();
      if(url.pathname===selected.start)return await start(url);
      if(url.pathname===selected.central)return await central(request,url);
      return await wordpress(request,url);
    }catch{return reply(403,'Site connection unavailable. Start again from the approved WordPress installation.',cookieName);}
  }});
}
