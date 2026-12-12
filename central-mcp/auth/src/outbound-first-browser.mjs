// Browser-only handoff to the private outbound registration service.
import { STAGING } from '../../staging-config.mjs';
import { createEnrollmentSessionStore } from './enrollment-session.mjs';
import { challenge, randomHex, exact, HEX } from '../../src/wordpress-oauth-contract.mjs';

import {outboundOrigin,outboundPublicKey} from '../../src/outbound-sites.mjs';
import {OUTBOUND_CONFIGURE_PATH} from '../../src/outbound-read-protocol.mjs';
import {isRetiredEnrollmentClient} from './enrollment-client-retirement.mjs';
export const firstBrowserPaths=Object.freeze({
  setup:OUTBOUND_CONFIGURE_PATH,
  callback:OUTBOUND_CONFIGURE_PATH+'/callback',
  finish:OUTBOUND_CONFIGURE_PATH+'/finish',
});
const cookie='__Host-webactueel-outbound-first';
const safeId=x=>typeof x==='string'&&/^[A-Za-z0-9._~:/-]{3,512}$/.test(x);
const token=x=>typeof x==='string'&&/^[\x21-\x7e]{20,4096}$/.test(x);
const no=()=>{throw new Error('Outbound setup unavailable');};
const hdr=()=>new Headers({'cache-control':'no-store','referrer-policy':'no-referrer','x-content-type-options':'nosniff',
  'x-frame-options':'DENY','content-security-policy':"default-src 'none'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'",
  'permissions-policy':'camera=(), microphone=(), geolocation=()'});
const set=(h,value,age)=>h.set('set-cookie',cookie+'='+value+'; Path=/; Max-Age='+age+'; HttpOnly; Secure; SameSite=Lax');
const escape=s=>s.replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
function html(status,body,newCookie) {
  const h=hdr();h.set('content-type','text/html; charset=utf-8');
  if(newCookie!==undefined)set(h,newCookie,newCookie?300:0);
  return new Response('<!doctype html><html lang="nl"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Webactueel WordPress</title><main><h1>WordPress: alleen lezen</h1>'+body+'</main>',{status,headers:h});
}
const deny=(status=403)=>html(status,'<p>Geen toegang verleend. Start opnieuw via de vertrouwde instelpagina.</p>','');
function cookieValue(r) {
  const raw=r.headers.get('cookie')??'';
  if(raw.length>8192)no();
  const values=raw.split(';').map(x=>x.trim()).filter(x=>x.startsWith(cookie+'=')).map(x=>x.slice(cookie.length+1));
  if(values.length!==1||!HEX.test(values[0]))no();
  return values[0];
}
async function form(r,limit) {
  if(r.method!=='POST'||r.headers.get('origin')!==STAGING.issuer||
      (r.headers.has('sec-fetch-site')&&r.headers.get('sec-fetch-site')!=='same-origin')||
      r.headers.get('content-type')?.split(';')[0].trim().toLowerCase()!=='application/x-www-form-urlencoded')no();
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
  return new URLSearchParams(s);
}
export function firstBrowserReady(env) {
  return env?.OUTBOUND_FIRST_BROWSER_ENABLED==='1'&&env.DEPLOYMENT_MODE==='staging'&&env.ISSUER===STAGING.issuer&&
    env.MCP_SERVER_URL===STAGING.resource&&env.TENANT_ID===STAGING.tenant&&outboundPublicKey(env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY)&&
    safeId(env.OUTBOUND_FIRST_BROWSER_CLIENT_ID)&&env.OUTBOUND_FIRST_BROWSER_CLIENT_ID!==env.SITE_ENROLLMENT_CLIENT_ID&&
    !isRetiredEnrollmentClient(env,env.OUTBOUND_FIRST_BROWSER_CLIENT_ID)&&
    /^[1-9][0-9]{2,19}$/.test(env.GITHUB_ALLOWED_USER_ID??'')&&typeof env.OUTBOUND_FIRST_BROWSER_SESSIONS?.prepare==='function'&&
    typeof env.OUTBOUND_FIRST_BROWSER_KEY?.get==='function'&&typeof env.OUTBOUND_FIRST_SETUP?.prepare==='function'&&
    typeof env.OUTBOUND_FIRST_SETUP?.complete==='function';
}
export function createOutboundFirstBrowser({env,exchangeCentral,validateCentral,now=Date.now}) {
  const client=env?.OUTBOUND_FIRST_BROWSER_CLIENT_ID;
  const callback=STAGING.issuer+firstBrowserPaths.callback;
  const select=outboundOrigin;
  const store=()=>Promise.resolve(env.OUTBOUND_FIRST_BROWSER_KEY.get()).then(keyHex=>createEnrollmentSessionStore({
    db:env.OUTBOUND_FIRST_BROWSER_SESSIONS,keyHex,now,profile:'production-read',
  }));
  function identity(claims) {
    if(!claims||claims.clientId!==client||claims.audience!==STAGING.resource||claims.userId!==env.GITHUB_ALLOWED_USER_ID||
      claims.props?.userId!==claims.userId||claims.props?.tenantId!==STAGING.tenant||
      !Array.isArray(claims.scope)||claims.scope.length!==1||claims.scope[0]!=='sites:read')no();
  }
  async function home(r) {
    if(r.method==='GET')return html(200,'<p>Meld je aan met je bestaande account. Lezen kan pas na aparte toestemming in WordPress.</p><form method="post" action="'+firstBrowserPaths.setup+'"><label>Website (exacte HTTPS-hoofd-URL) <input name="site" type="url" maxlength="253" required></label><button name="intent" value="begin">Inloggen om te verbinden</button></form>');
    const f=await form(r,1024);if([...f.keys()].sort().join(',')!=='intent,site'||f.get('intent')!=='begin')no();
    const origin=select(f.get('site'));
    const state=randomHex(),sid=randomHex(),verifier=randomHex();
    await (await store()).put(state,sid,'central',now()+300000,{verifier,origin});
    const u=new URL(STAGING.issuer+'/authorize');
    u.search=new URLSearchParams({client_id:client,redirect_uri:callback,resource:STAGING.resource,
      response_type:'code',scope:'sites:read',state,code_challenge:await challenge(verifier),code_challenge_method:'S256'}).toString();
    const h=hdr();h.set('location',u.href);set(h,sid,300);return new Response(null,{status:303,headers:h});
  }
  async function returnFromLogin(r,u) {
    if(r.method!=='GET'||u.search.length>4096||[...u.searchParams.keys()].some(k=>!['state','code','iss'].includes(k)||u.searchParams.getAll(k).length!==1))no();
    const {state,code,iss}=Object.fromEntries(u.searchParams);
    if(!HEX.test(state??'')||!/^[a-zA-Z0-9._~:-]{8,2048}$/.test(code??'')||(iss&&iss!==STAGING.issuer))no();
    const session=await store(), temp=await session.take(state,cookieValue(r),'central');
    if(!exact(temp,['verifier','origin'])||!HEX.test(temp.verifier))no();
    const origin=select(temp.origin);
    const began=now();
    const pair=await exchangeCentral({grant_type:'authorization_code',client_id:client,redirect_uri:callback,
      resource:STAGING.resource,code,code_verifier:temp.verifier});
    const credential=pair?.access_token;
    if(!token(credential)||pair.refresh_token||String(pair.token_type).toLowerCase()!=='bearer'||
      !Number.isSafeInteger(pair.expires_in)||pair.expires_in<1||pair.expires_in>300)no();
    identity(await validateCentral(credential));
    const c=await env.OUTBOUND_FIRST_SETUP.prepare(credential,origin);
    if(!exact(c,['id','challenge','expires_at','origin','audience','server_public_key'])||c.origin!==origin||c.audience!==new URL(STAGING.resource).origin||
      !/^[a-f0-9]{32}$/.test(c.id??'')||!HEX.test(c.challenge??'')||c.server_public_key!==env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY||!Number.isSafeInteger(c.expires_at))no();
    const validUntil=Math.min(began+pair.expires_in*1000,c.expires_at*1000);
    const nextState=randomHex(),sid=randomHex();
    await session.put(nextState,sid,'wordpress',validUntil,{credential,id:c.id,origin});
    return html(200,'<p>Open de WordPress-beheerpagina van '+escape(origin)+', controleer de sleutel en geef daar apart toestemming. Gebruik deze eenmalige gegevens alleen in die beheerpagina.</p>'+
      '<textarea aria-label="Eenmalige registratie" readonly rows="8" cols="55">'+escape(JSON.stringify(c))+'</textarea>'+
      '<form method="post" action="'+firstBrowserPaths.finish+'"><input type="hidden" name="state" value="'+nextState+'">'+
      '<label>Eenmalig bewijs uit WordPress <textarea name="proof" required maxlength="512" rows="5" cols="55"></textarea></label>'+
      '<button>Leestoegang bevestigen</button></form>',sid);
  }
  async function finish(r) {
    const f=await form(r,2048);
    if([...f.keys()].sort().join(',')!=='proof,state'||!HEX.test(f.get('state')??''))no();
    const raw=f.get('proof');if(!raw||raw.length>512)no();
    const proof=JSON.parse(raw);
    if(!exact(proof,['id','challenge','signature'])||!/^[a-f0-9]{32}$/.test(proof.id??'')||
      !HEX.test(proof.challenge??'')||!/^[A-Za-z0-9_-]{86}$/.test(proof.signature??''))no();
    const pending=await (await store()).take(f.get('state'),cookieValue(r),'wordpress');
    if(!exact(pending,['credential','id','origin'])||!token(pending.credential)||pending.id!==proof.id)no();
    identity(await validateCentral(pending.credential));
    const origin=select(pending.origin);
    const result=await env.OUTBOUND_FIRST_SETUP.complete(pending.credential,origin,proof);
    if(!exact(result,['site_id','binding_id','origin','access'])||result.origin!==origin||result.access!=='read'||
      !/^site-[a-f0-9]{32}$/.test(result.site_id)||!/^[a-f0-9]{32}$/.test(result.binding_id))no();
    return html(200,'<p>De centrale leestoegang is geregistreerd. Leg de koppelcode vast in WordPress om de verbinding af te ronden. Er is nog geen leesopdracht uitgevoerd.</p><code>'+result.binding_id+'</code>','');
  }
  return {async fetch(r){
    try{
      const u=new URL(r.url);
      if(!firstBrowserReady(env)||u.origin!==STAGING.issuer||!Object.values(firstBrowserPaths).includes(u.pathname))return deny(404);
      if(r.headers.has('authorization')||(u.search&&u.pathname!==firstBrowserPaths.callback))no();
      if(u.pathname===firstBrowserPaths.setup)return await home(r);
      if(u.pathname===firstBrowserPaths.callback)return await returnFromLogin(r,u);
      return await finish(r);
    }catch{return deny();}
  }};
}
