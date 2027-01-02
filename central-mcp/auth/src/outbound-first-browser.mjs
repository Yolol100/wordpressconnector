// One-click browser handoff. All registration challenges/proofs stay on the
// two servers; only a short-lived PKCE authorization code crosses the browser.
import { STAGING,managementExecutionTargets,managementExecutionConfiguredTargetAllowed } from '../../staging-config.mjs';
import { createEnrollmentSessionStore } from './enrollment-session.mjs';
import { challenge, randomHex, exact, HEX, digestHex } from '../../src/wordpress-oauth-contract.mjs';
import {outboundOrigin,outboundPublicKey} from '../../src/outbound-sites.mjs';
import {OUTBOUND_CONFIGURE_PATH,OUTBOUND_AUDIENCE} from '../../src/outbound-read-protocol.mjs';
import {isRetiredEnrollmentClient} from './enrollment-client-retirement.mjs';
import {readConsentForm} from './consent-form.mjs';
export const firstBrowserPaths=Object.freeze({
  setup:OUTBOUND_CONFIGURE_PATH,
  callback:OUTBOUND_CONFIGURE_PATH+'/callback',
  exchange:OUTBOUND_CONFIGURE_PATH+'/exchange',
  finish:OUTBOUND_CONFIGURE_PATH+'/finish',
  management:OUTBOUND_CONFIGURE_PATH+'/management',
  managementConfirm:OUTBOUND_CONFIGURE_PATH+'/management/confirm',
});
const cookie='__Host-webactueel-outbound-first';
const safeId=x=>typeof x==='string'&&/^[A-Za-z0-9._~:/-]{3,512}$/.test(x);
const token=x=>typeof x==='string'&&/^[\x21-\x7e]{20,4096}$/.test(x);
const no=()=>{throw new Error('Outbound setup unavailable');};
const hdr=()=>new Headers({'cache-control':'no-store','referrer-policy':'no-referrer','x-content-type-options':'nosniff',
  'x-frame-options':'DENY','content-security-policy':"default-src 'none'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'",
  'permissions-policy':'camera=(), microphone=(), geolocation=()'});
const set=(h,value,age)=>h.set('set-cookie',cookie+'='+value+'; Path=/; Max-Age='+age+'; HttpOnly; Secure; SameSite=Lax');
const escapeHtml=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const html=(status,body,title='WordPress: alleen lezen')=>{const h=hdr();h.set('content-type','text/html; charset=utf-8');
  return new Response('<!doctype html><html lang="nl"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Webactueel WordPress</title><main><h1>'+escapeHtml(title)+'</h1>'+body+'</main>',{status,headers:h});};
const deny=(status=403)=>html(status,'<p>Geen toegang verleend. Open WordPress en start de verbinding opnieuw.</p>');
const json=value=>{const h=hdr();h.set('content-type','application/json');return new Response(JSON.stringify(value),{headers:h});};
function cookieValue(r) {
  const raw=r.headers.get('cookie')??'';
  if(raw.length>8192)no();
  const values=raw.split(';').map(x=>x.trim()).filter(x=>x.startsWith(cookie+'=')).map(x=>x.slice(cookie.length+1));
  if(values.length!==1||!HEX.test(values[0]))no();
  return values[0];
}
async function body(r,limit) {
  if(r.method!=='POST'||r.headers.has('cookie')||r.headers.has('origin')||
      r.headers.has('authorization')||r.headers.has('sec-fetch-site')||
      r.headers.get('content-type')?.split(';')[0].trim().toLowerCase()!=='application/json')no();
  const reader=r.body?.getReader();if(!reader)no();
  const ctl=AbortSignal.timeout(2500),dec=new TextDecoder('utf-8',{fatal:true});
  const cancel=()=>{void reader.cancel().catch(()=>{});};
  let size=0,s='';
  ctl.addEventListener('abort',cancel,{once:true});
  try{
    while(true){ const {done,value}=await reader.read();ctl.throwIfAborted();
      if(done)break;size+=value.byteLength;if(size>limit)no();s+=dec.decode(value,{stream:true});
    }
    s+=dec.decode();
  }finally{ctl.removeEventListener('abort',cancel);cancel();reader.releaseLock();}
  return JSON.parse(s);
}
export function firstBrowserReady(env) {
  return env?.OUTBOUND_FIRST_BROWSER_ENABLED==='1'&&env.DEPLOYMENT_MODE==='staging'&&env.ISSUER===STAGING.issuer&&
    env.MCP_SERVER_URL===STAGING.resource&&env.TENANT_ID===STAGING.tenant&&outboundPublicKey(env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY)&&
    safeId(env.OUTBOUND_FIRST_BROWSER_CLIENT_ID)&&env.OUTBOUND_FIRST_BROWSER_CLIENT_ID!==env.SITE_ENROLLMENT_CLIENT_ID&&
    !isRetiredEnrollmentClient(env,env.OUTBOUND_FIRST_BROWSER_CLIENT_ID)&&
    /^[1-9][0-9]{2,19}$/.test(env.GITHUB_ALLOWED_USER_ID??'')&&typeof env.OUTBOUND_FIRST_BROWSER_SESSIONS?.prepare==='function'&&
    typeof env.OUTBOUND_FIRST_BROWSER_KEY?.get==='function'&&typeof env.OUTBOUND_FIRST_SETUP?.prepare==='function'&&
    typeof env.OUTBOUND_FIRST_SETUP?.complete==='function'&&typeof env.OUTBOUND_FIRST_BROWSER_LIMIT?.limit==='function';
}
const sessions=(env,now=Date.now)=>Promise.resolve(env.OUTBOUND_FIRST_BROWSER_KEY.get()).then(keyHex=>createEnrollmentSessionStore({
  db:env.OUTBOUND_FIRST_BROWSER_SESSIONS,keyHex,now,profile:'production-read',
}));
const startKeys=['origin','siteKey','siteState','siteChallenge','verifier'];
function checkedStart(temp,env){
  if(!exact(temp,startKeys)||!HEX.test(temp.verifier)||!HEX.test(temp.siteState)||!HEX.test(temp.siteChallenge)||
    !outboundPublicKey(temp.siteKey)||temp.siteKey===env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY)no();
  outboundOrigin(temp.origin);return temp;
}
function managementBrowserReady(env){
  return firstBrowserReady(env)&&env.OUTBOUND_MANAGEMENT_READ_ENABLED==='1'&&env.OUTBOUND_MANAGEMENT_EXECUTION_ENABLED==='1'&&
    managementExecutionTargets(env)!==null&&
    typeof env.OUTBOUND_FIRST_SETUP?.managementGrantPreview==='function'&&typeof env.OUTBOUND_FIRST_SETUP?.managementGrantConfirm==='function';
}
function checkedManagementStart(temp,env){
  if(!managementBrowserReady(env)||!exact(temp,['purpose','origin','verifier'])||temp.purpose!=='management'||
    !managementExecutionConfiguredTargetAllowed(env,temp.origin)||!HEX.test(temp.verifier))no();
  return temp;
}
function checkedOwnerSnapshot(s,origin){
  if(!exact(s,['origin','site_id','binding_id','write_granted','local'])||s.origin!==origin||
    !/^site-[a-f0-9]{32}$/.test(s.site_id??'')||!/^[a-f0-9]{32}$/.test(s.binding_id??'')||typeof s.write_granted!=='boolean')no();
  if(s.local!==null&&(!exact(s.local,['epoch','expires_at','actions'])||!HEX.test(s.local.epoch)||!Number.isSafeInteger(s.local.expires_at)||
    !Array.isArray(s.local.actions)||s.local.actions.length>600||new Set(s.local.actions).size!==s.local.actions.length||
    !s.local.actions.every(x=>typeof x==='string'&&/^[a-z0-9][a-z0-9._-]{1,159}$/.test(x))||JSON.stringify(s.local.actions).length>10000))no();
  return s;
}
// Sign-in identifies the owner only. The later browser form separately grants or revokes site writes.
export async function outboundConsentContext(env,request,state){
  if(!firstBrowserReady(env)||typeof state!=='string'||!HEX.test(state))no();
  const temp=await (await sessions(env)).peekCentral(state,cookieValue(request));
  if(temp?.purpose==='management')return {origin:checkedManagementStart(temp,env).origin,purpose:'management'};
  return {origin:checkedStart(temp,env).origin,purpose:'read'};
}
export async function outboundConsentOrigin(env,request,state){
  return (await outboundConsentContext(env,request,state)).origin;
}
export function createOutboundFirstBrowser({env,exchangeCentral,validateCentral,now=Date.now}) {
  const client=env?.OUTBOUND_FIRST_BROWSER_CLIENT_ID;
  const callback=STAGING.issuer+firstBrowserPaths.callback;
  const store=()=>sessions(env,now);
  function identity(claims) {
    if(!claims||claims.clientId!==client||claims.audience!==STAGING.resource||claims.userId!==env.GITHUB_ALLOWED_USER_ID||
      claims.props?.userId!==claims.userId||claims.props?.tenantId!==STAGING.tenant||
      !Array.isArray(claims.scope)||claims.scope.length!==1||claims.scope[0]!=='sites:read')no();
  }
  async function limit(){
    if((await env.OUTBOUND_FIRST_BROWSER_LIMIT.limit({key:'wordpress-outbound-setup'}))?.success!==true)no();
  }
  async function home(r,u) {
    if(r.method!=='GET')no();
    // ChatGPT may append its exact attribution to a public entry link.
    // This path remains read-only and never starts an enrollment session.
    // All actual enrollment, callback and server exchange parameters stay strict.
    if(!u.search||u.search==='?utm_source=chatgpt.com')return html(200,'<p>Open in WordPress de bestaande connector en klik op Verbinden met Webactueel. Er zijn geen sleutels of codes nodig.</p>');
    await limit();
    if(u.search.length>1024||[...u.searchParams.keys()].sort().join(',')!=='code_challenge,site,site_key,state')no();
    const state=randomHex(),sid=randomHex(),verifier=randomHex();
    const temp=checkedStart({origin:u.searchParams.get('site'),siteKey:u.searchParams.get('site_key'),
      siteState:u.searchParams.get('state'),siteChallenge:u.searchParams.get('code_challenge'),verifier},env);
    await (await store()).put(state,sid,'central',now()+300000,temp);
    const next=new URL(STAGING.issuer+'/authorize');
    next.search=new URLSearchParams({client_id:client,redirect_uri:callback,resource:STAGING.resource,
      response_type:'code',scope:'sites:read',state,code_challenge:await challenge(verifier),code_challenge_method:'S256'}).toString();
    const h=hdr();h.set('location',next.href);set(h,sid,300);return new Response(null,{status:303,headers:h});
  }
  async function managementHome(r,u){
    if(!managementBrowserReady(env)||r.method!=='GET')no();
    if(u.search&&u.search!=='?utm_source=chatgpt.com'&&
       ([...u.searchParams.keys()].join(',')!=='site'||!managementExecutionConfiguredTargetAllowed(env,u.searchParams.get('site'))))no();
    await limit();
    const state=randomHex(),sid=randomHex(),verifier=randomHex(),origin=u.searchParams.get('site')??env.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN;
    await (await store()).put(state,sid,'central',now()+300000,{purpose:'management',origin,verifier});
    const next=new URL(STAGING.issuer+'/authorize');
    next.search=new URLSearchParams({client_id:client,redirect_uri:callback,resource:STAGING.resource,
      response_type:'code',scope:'sites:read',state,code_challenge:await challenge(verifier),code_challenge_method:'S256'}).toString();
    const h=hdr();h.set('location',next.href);set(h,sid,300);return new Response(null,{status:303,headers:h});
  }
  async function managementReview(session,temp,credential,expiry,browser){
    const snapshot=checkedOwnerSnapshot(await env.OUTBOUND_FIRST_SETUP.managementGrantPreview(credential,temp.origin),temp.origin);
    const title=env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN===temp.origin?'Centrale productieschrijfrechten':'Centrale staging-schrijfrechten';
    const wp=escapeHtml(temp.origin+'/wp-admin/options-general.php?page=wordpressconnector');
    const origin=escapeHtml(temp.origin);
    const eligible=snapshot.local!==null&&snapshot.local.expires_at*1000>now()&&snapshot.local.actions.includes('connector.batch')&&snapshot.local.actions.includes('site.identity.update');
    const intro='<p>Website: <strong>'+origin+'</strong></p><p>Centrale schrijfrechten: '+(snapshot.write_granted?'actief':'nog niet gesynchroniseerd')+'</p>';
    if(expiry<=now())no();
    const actionList=snapshot.local===null?'':('<details><summary>Actueel lokaal goedgekeurde acties ('+snapshot.local.actions.length+')</summary><ul>'+snapshot.local.actions.map(a=>'<li>'+escapeHtml(a)+'</li>').join('')+'</ul></details>');
    const description=snapshot.write_granted
      ?'<p>De centrale schrijfmachtiging is actief. ChatGPT moet daarnaast de bijbehorende OAuth-scope hebben. Lokale intrekking trekt de centrale machtiging automatisch in.</p>'
      :eligible
        ?'<p>De lokale beheerautorisatie is aanwezig. Bevestig hieronder een centrale schrijfmachtiging voor uitsluitend deze website.</p>'
        :'<p>Er is nog geen actuele lokale eigenaarautorisatie met de vereiste beheeracties. Open <a href="'+wp+'">WordPress Connector</a> om de verbinding te herstellen.</p>';
    const handle=randomHex();
    if(eligible)await session.put(handle,browser,'central',expiry,{purpose:'management-confirm',origin:temp.origin,credential,snapshot});
    const button=eligible?'<form method="post" action="'+firstBrowserPaths.managementConfirm+'"><input type="hidden" name="handle" value="'+handle+'"><button type="submit" name="decision" value="approve">'+(snapshot.write_granted?'Centrale schrijftoegang intrekken':'Centrale schrijftoegang toestaan')+'</button></form>':'';
    const page=html(200,intro+description+actionList+button+'<p><a href="'+wp+'">Beheerrechten bekijken of intrekken in WordPress</a></p>',title);
    if(eligible){
      // A browser may send Origin: null with no-referrer on a top-level POST.
      // On staging send only the origin, never the OAuth callback path or query.
      if(env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN!==temp.origin)page.headers.set('referrer-policy','strict-origin');
      set(page.headers,browser,300);
    }else set(page.headers,'',0);
    return page;
  }
  function sameOriginManagementPost(request){
  const origin=request.headers.get('origin');
  if(origin!==null){try{return new URL(origin).origin===STAGING.issuer;}catch{return false;}}
  // Some managed Chromium form submissions omit Origin. Accept that case only
  // when Fetch Metadata confirms a same-origin navigation; the __Host- cookie,
  // one-use handle and encrypted session remain independently mandatory.
  return request.headers.get('sec-fetch-site')==='same-origin'&&request.headers.get('sec-fetch-mode')==='navigate';
}
async function managementConfirm(r){
    if(!managementBrowserReady(env)||!sameOriginManagementPost(r)||r.headers.has('authorization'))no();
    const form=await readConsentForm(r,{allowSameOriginNavigation:true});
    if(form.status!==200||!HEX.test(form.handle)||form.decision!=='approve')no();
    await limit();
    const saved=await (await store()).take(form.handle,cookieValue(r),'central');
    if(!exact(saved,['purpose','origin','credential','snapshot'])||saved.purpose!=='management-confirm'||
      !managementExecutionConfiguredTargetAllowed(env,saved.origin)||!token(saved.credential))no();
    const snapshot=checkedOwnerSnapshot(saved.snapshot,saved.origin);
    identity(await validateCentral(saved.credential));
    let message='Geen toestemming gewijzigd.';
    if(form.decision==='approve'){
      const result=await env.OUTBOUND_FIRST_SETUP.managementGrantConfirm(saved.credential,saved.origin,snapshot);
      if(!exact(result,['origin','site_id','write_granted'])||result.origin!==saved.origin||result.site_id!==snapshot.site_id||
         result.write_granted!==!snapshot.write_granted)no();
      message=result.write_granted?'Centrale site-schrijfmachtiging opgeslagen. De uitvoerschakelaars en ChatGPT-OAuth blijven afzonderlijk vereist.':'Centrale site-schrijfmachtiging ingetrokken.';
    }
    const page=html(200,'<p>'+escapeHtml(message)+'</p>','Centrale productieschrijfrechten');set(page.headers,'',0);return page;
  }
  async function returnFromLogin(r,u) {
    if(r.method!=='GET'||u.search.length>4096||[...u.searchParams.keys()].some(k=>!['state','code','iss'].includes(k)||u.searchParams.getAll(k).length!==1))no();
    const {state,code,iss}=Object.fromEntries(u.searchParams);
    if(!HEX.test(state??'')||!/^[a-zA-Z0-9._~:-]{8,2048}$/.test(code??'')||(iss&&iss!==STAGING.issuer))no();
    await limit();
    const session=await store(),raw=await session.take(state,cookieValue(r),'central');
    const management=raw?.purpose==='management';
    const temp=management?checkedManagementStart(raw,env):checkedStart(raw,env);
    const began=now();
    const pair=await exchangeCentral({grant_type:'authorization_code',client_id:client,redirect_uri:callback,
      resource:STAGING.resource,code,code_verifier:temp.verifier});
    const credential=pair?.access_token;
    if(!token(credential)||pair.refresh_token||String(pair.token_type).toLowerCase()!=='bearer'||
      !Number.isSafeInteger(pair.expires_in)||pair.expires_in<1||pair.expires_in>300)no();
    identity(await validateCentral(credential));
    if(management)return managementReview(session,temp,credential,began+pair.expires_in*1000,cookieValue(r));
    const c=await env.OUTBOUND_FIRST_SETUP.prepare(credential,temp.origin,temp.siteKey);
    const keys=['id','challenge','expires_at','origin','audience','server_public_key'];
    if(!c||(!exact(c,keys)&&!exact(c,[...keys,'recovery_binding']))||c.origin!==temp.origin||c.audience!==OUTBOUND_AUDIENCE||
      !/^[a-f0-9]{32}$/.test(c.id??'')||!HEX.test(c.challenge??'')||c.server_public_key!==env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY||
      !Number.isSafeInteger(c.expires_at)||c.expires_at*1000<=now()||c.expires_at*1000>now()+300000||
      (c.recovery_binding!==undefined&&!/^[a-f0-9]{32}$/.test(c.recovery_binding)))no();
    const expiry=Math.min(began+pair.expires_in*1000,c.expires_at*1000);
    const wpCode=randomHex();
    // The verifier is known only to the initiating authenticated WP session.
    // The browser code is delivered only to the exact approved HTTPS admin URL.
    await session.put(wpCode,temp.siteChallenge,'wordpress',expiry,{stage:'exchange',credential,origin:temp.origin,siteKey:temp.siteKey,claim:c,expiry});
    const next=new URL(temp.origin+'/wp-admin/admin-post.php');
    next.search=new URLSearchParams({action:'wpconnector_outbound_return',state:temp.siteState,code:wpCode}).toString();
    const h=hdr();h.set('location',next.href);set(h,'',0);return new Response(null,{status:303,headers:h});
  }
  async function redeem(r,finish){
    const f=await body(r,2048);
    if(!exact(f,finish?['code','verifier','site','proof']:['code','verifier','site'])||
      !HEX.test(f.code??'')||!HEX.test(f.verifier??''))no();
    const origin=outboundOrigin(f.site),pkce=await digestHex(f.verifier);
    await limit();
    const session=await store(),p=await session.take(f.code,pkce,'wordpress');
    if(!exact(p,['stage','credential','origin','siteKey','claim','expiry'])||p.stage!==(finish?'finish':'exchange')||
      origin!==p.origin||!token(p.credential)||!outboundPublicKey(p.siteKey)||!Number.isSafeInteger(p.expiry)||p.expiry<=now())no();
    identity(await validateCentral(p.credential));
    if(!finish){
      const next=randomHex();
      await session.put(next,pkce,'wordpress',p.expiry,{...p,stage:'finish'});
      const {recovery_binding,...claim}=p.claim;
      return json({code:next,claim});
    }
    const proof=f.proof;
    if(!exact(proof,['id','challenge','signature'])||proof.id!==p.claim.id||proof.challenge!==p.claim.challenge||
      !/^[A-Za-z0-9_-]{86}$/.test(proof.signature??''))no();
    const result=await env.OUTBOUND_FIRST_SETUP.complete(p.credential,origin,proof,p.siteKey,
      p.claim.recovery_binding===undefined?undefined:p.claim);
    if(!exact(result,['site_id','binding_id','origin','access'])||result.origin!==origin||result.access!=='read'||
      !/^site-[a-f0-9]{32}$/.test(result.site_id)||!/^[a-f0-9]{32}$/.test(result.binding_id))no();
    return json(result);
  }
  return {async fetch(r){
    try{
      const u=new URL(r.url);
      if(!firstBrowserReady(env)||u.origin!==STAGING.issuer||!Object.values(firstBrowserPaths).includes(u.pathname))return deny(404);
      if(r.headers.has('authorization')||(u.search&&![firstBrowserPaths.setup,firstBrowserPaths.callback,firstBrowserPaths.management].includes(u.pathname)))no();
      if(u.pathname===firstBrowserPaths.setup)return await home(r,u);
      if(u.pathname===firstBrowserPaths.callback)return await returnFromLogin(r,u);
      if(u.pathname===firstBrowserPaths.management)return await managementHome(r,u);
      if(u.pathname===firstBrowserPaths.managementConfirm)return await managementConfirm(r);
      return await redeem(r,u.pathname===firstBrowserPaths.finish);
    }catch{return deny();}
  }};
}
