import {readProfile} from './native-read-profile.mjs';
// Node-only adapter. Not a Cloudflare Worker polyfill: a verified private
// egress runtime must provide this transport, with the exact owner-approved
// site token. No public listener, proxy or fallback.
import { resolve4 as dnsResolve4 } from 'node:dns/promises';
import { request as httpsRequest } from 'node:https';
import { isIP } from 'node:net';
import { canonicalSiteOrigin, READ_ACTIONS, AccessDenied } from './site-policy.mjs';
import { boundedJson, callNativeRead, validateApproval, nativeReadBody, NATIVE_READ_HEADERS } from './site-read-broker.mjs';
import {WP_NAMESPACE,NATIVE_MCP_PATH,WP_TOKEN,PKCE,tokenPair,exact,WP_SCOPE} from './wordpress-oauth-contract.mjs';
const fail=()=>{throw new AccessDenied('Private site transport unavailable');};
export function isPublicIPv4(ip){
  if(typeof ip!=='string'||isIP(ip)!==4)return false;
  const [a,b,c]=ip.split('.').map(Number);
  return a>0&&a<224&&a!==10&&a!==127&&!(a===100&&b>=64&&b<=127)&&!(a===169&&b===254)&&!(a===172&&b>=16&&b<=31)&&!(a===192&&(b===168||b===0||(b===88&&c===99)))&&!(a===198&&(b===18||b===19||(b===51&&c===100)))&&!(a===203&&b===0&&c===113);
}
// All native OAuth and MCP POSTs share this DNS-pinned TLS adapter.
// No redirects, proxy, generic URL or caller-controlled header forwarding.
export async function pinnedJsonPost(target,{request,pinned,signal,body,headers,limit=65536}){
  signal.throwIfAborted();
  return await new Promise((resolve,reject)=>{
    const req=request(target,{method:'POST',agent:false,family:4,autoSelectFamily:false,
      servername:target.hostname,rejectUnauthorized:true,signal,
      lookup(host,opts,cb){
        if(host!==target.hostname)return cb(new Error('lookup refused'));
        return opts.all?cb(null,[{address:pinned,family:4}]):cb(null,pinned,4);
      },headers:{...headers,'content-length':Buffer.byteLength(body),'cache-control':'no-store'}},res=>{
        if(res.statusCode!==200||!/^application\/json(?:\s*;|$)/i.test(res.headers['content-type']??'')||res.headers['content-encoding']){
          res.destroy();reject(new AccessDenied());return;
        }
        let size=0;const chunks=[];
        res.on('data',chunk=>{size+=chunk.length;if(size>limit){res.destroy();req.destroy();reject(new AccessDenied());return;}chunks.push(chunk);});
        res.on('error',reject);res.on('aborted',()=>reject(new AccessDenied()));
        res.on('end',()=>{if(signal.aborted){reject(new AccessDenied());return;}resolve(new Response(Buffer.concat(chunks),{headers:{'content-type':'application/json','cache-control':'no-store'}}));});
      });
    req.on('error',reject);req.end(body);
  });
}

export function createPinnedSiteTransport({origin,getCredential,resolve4=dnsResolve4,request=httpsRequest,nativePost,now=Date.now}){
  if(typeof origin!=='string'||canonicalSiteOrigin(origin)!==origin||typeof getCredential!=='function'||(nativePost!==undefined&&typeof nativePost!=='function'))fail();
  const target=new URL(origin+NATIVE_MCP_PATH);
  return {async fetch(incoming,{approvalExpiresAt}={}){
    const controller=new AbortController();
    let rejectCancelled;
    const cancelled=new Promise((_,reject)=>{rejectCancelled=reject;});
    const stop=()=>{controller.abort();rejectCancelled(new AccessDenied('Site transport cancelled'));};
    let timer;
    try{
      if(!(incoming instanceof Request)||incoming.url!==target.href||incoming.method!=='POST'||incoming.redirect!=='manual'||incoming.headers.has('authorization')||incoming.headers.has('cookie'))fail();
      incoming.signal.addEventListener('abort',stop,{once:true});
      if(incoming.signal.aborted)fail();
      // Only the trusted in-process broker supplies this deadline. Direct
      // adapter tests retain the original bounded transport contract.
      const checkApproval=()=>{
        controller.signal.throwIfAborted();
        if(approvalExpiresAt!==undefined && (!Number.isSafeInteger(approvalExpiresAt)||approvalExpiresAt<=now()))fail();
      };
      checkApproval();
      const remaining=approvalExpiresAt===undefined?3000:Math.min(3000,approvalExpiresAt-now());
      if(remaining<=0)fail();
      const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{controller.abort();reject(new AccessDenied());},remaining);});
      const run=async()=>{
        const rpc=await boundedJson(incoming,4096,controller.signal);
        checkApproval();
        const args=rpc?.params?.arguments;
        if(rpc?.jsonrpc!=='2.0'||rpc.method!=='tools/call'||Object.keys(rpc).sort().join(',')!=='id,jsonrpc,method,params'||!rpc.params||Object.keys(rpc.params).sort().join(',')!=='_meta,arguments,name'||rpc.params.name!=='wordpress_connector_execute'||!args||Object.keys(args).sort().join(',')!=='action,confirm,dry_run,payload,request_id'||!READ_ACTIONS.includes(args.action)||args.confirm!==false||args.dry_run!==true||!args.payload||Array.isArray(args.payload)||typeof args.payload!=='object'||Object.keys(args.payload).length||args.request_id!==rpc.id||typeof rpc.id!=='string'||!/^[0-9a-f-]{36}$/.test(rpc.id))fail();
        // Pin the actual TCP connection to a checked public IPv4 address;
        // never perform a second uncontrolled DNS lookup. IPv6-only denied.
        const ips=nativePost?null:await resolve4(target.hostname);
        if(!nativePost&&(!Array.isArray(ips)||ips.length===0||ips.length>32||!ips.every(isPublicIPv4)))fail();
        checkApproval();
        const credential=await getCredential(controller.signal);
        if(!credential||credential.audience!==target.href||credential.scope!==WP_SCOPE||!Number.isSafeInteger(credential.expires_at)||credential.expires_at<=now()||credential.expires_at>now()+3600000||typeof credential.token!=='string'||!/^[A-Za-z0-9._~+\/-]{20,4096}={0,2}$/.test(credential.token))fail();
        checkApproval();
        const pinned=ips?.[0];
        const body=nativeReadBody(args.action,rpc.id);
        // HTTPS hostname/SNI and certificate verification remain against the
        // approved host; only the address lookup is replaced. No proxy/redirect.
        checkApproval();
        if(credential.expires_at<=now())fail();
        return await (nativePost??pinnedJsonPost)(target,{request,pinned,signal:controller.signal,body,headers:{
          authorization:'Bearer '+credential.token,...NATIVE_READ_HEADERS}});
      };
      return await Promise.race([run(),deadline,cancelled]);
    }catch{throw new AccessDenied('Private site transport unavailable');}
    finally{clearTimeout(timer);if(incoming instanceof Request)incoming.signal.removeEventListener('abort',stop);}
  }};
}

/**
 * Private enrollment verifier. loadConsent is a separately authenticated
 * administrator-consent provider; loadCredential is its challenge-bound
 * private vault lookup. Neither can be derived from public request fields.
 * This module deliberately does not create a consent, token, or public route.
 */
export function createSiteOwnerVerifier({loadConsent,loadCredential,resolve4=dnsResolve4,request=httpsRequest,nativePost,now=Date.now,uuid=()=>crypto.randomUUID(),profile}={}) {
  const environment=readProfile(profile).environment;
  if(typeof loadConsent!=='function'||typeof loadCredential!=='function'||typeof resolve4!=='function'||
      typeof request!=='function'||typeof now!=='function'||typeof uuid!=='function')fail();
  const keys=['site_id','tenant_id','subject','origin','challenge_sha256','expires_at'];
  return async (input,signal)=>{
    if(!signal||typeof signal.throwIfAborted!=='function'||!exact(input,keys)||
        typeof input.challenge_sha256!=='string'||!/^[a-f0-9]{64}$/.test(input.challenge_sha256)||
        !Number.isSafeInteger(input.expires_at)||!Number.isSafeInteger(input.expires_at*1000))fail();
    // Snapshot the coordinator's identity. No token, consent or mutable
    // caller object can change the binding across asynchronous requests.
    const binding=Object.freeze(Object.fromEntries(keys.map(k=>[k,input[k]])));
    const approval=validateApproval({site_id:binding.site_id,tenant_id:binding.tenant_id,
      subject:binding.subject,origin:binding.origin,expires_at:binding.expires_at*1000},now());
    let consentId,approvedAt;
    const current=async()=>{
      signal.throwIfAborted();
      const before=now();
      validateApproval(approval,before);
      if(approval.expires_at-before>300000)fail();
      const consent=await loadConsent(binding,signal);
      signal.throwIfAborted();
      const time=now();
      validateApproval(approval,time);
      if(time<before||!exact(consent,[...keys,'consent_id','administrator_approved','approved_at','revoked_at','scope'])||
          !keys.every(k=>consent[k]===binding[k])||consent.administrator_approved!==true||
          consent.revoked_at!==null||consent.scope!==WP_SCOPE||
          typeof consent.consent_id!=='string'||!/^[A-Za-z0-9_-]{8,100}$/.test(consent.consent_id)||
          !Number.isSafeInteger(consent.approved_at)||consent.approved_at<approval.expires_at-300000||
          consent.approved_at>time||
          (consentId!==undefined&&(consent.consent_id!==consentId||consent.approved_at!==approvedAt)))fail();
      consentId=consent.consent_id;approvedAt=consent.approved_at;
      return consentId;
    };
    await current();
    const transport=createPinnedSiteTransport({origin:approval.origin,resolve4,request,nativePost,now,
      getCredential:async()=>{
        const id=await current();
        const credential=await loadCredential(binding,id,signal);
        // Revocation or a different consent while the vault was loading
        // prevents the HTTPS adapter from ever using that credential.
        await current();
        return credential;
      }});
    await callNativeRead({approval,transport,action:'connector.discover',signal,now,uuid,profile});
    await current();
    await callNativeRead({approval,transport,action:'site.identity.inspect',signal,now,uuid,profile});
    await current();
    // The canonical native reader verified actual origin, staging
    // environment, request correlation and authenticated identity response.
    // No WordPress fields, token, consent ID or raw challenge leave this layer.
    return Object.freeze({...binding,administrator_approved:true,origin_verified:true,
      read_verified:true,environment,scope:WP_SCOPE,verified_at:Math.floor(now()/1000)});
  };
}

/** Native OAuth token lifecycle for the same trusted pinned HTTPS egress. */
export function createPinnedSiteOAuth({origin,resolve4=dnsResolve4,request=httpsRequest,nativePost,now=Date.now,profile}={}){
  const selected=readProfile(profile);
  if(typeof origin!=='string'||canonicalSiteOrigin(origin)!==origin||typeof resolve4!=='function'||typeof request!=='function'||typeof now!=='function'||(nativePost!==undefined&&typeof nativePost!=='function'))fail();
  const resource=origin+NATIVE_MCP_PATH;
  const validToken=t=>typeof t==='string'&&WP_TOKEN.test(t);
  async function post(endpoint,fields,outer){
    if(!outer||typeof outer.throwIfAborted!=='function')fail();
    outer.throwIfAborted();
    const ctl=new AbortController();
    let timer,rejectAbort;
    const cancelled=new Promise((_,reject)=>{rejectAbort=reject;});
    const onAbort=()=>{ctl.abort();rejectAbort(new AccessDenied());};
    outer.addEventListener('abort',onAbort,{once:true});
    const started=now();
    try{
      outer.throwIfAborted();
      const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new AccessDenied());},3000);});
      const run=async()=>{
        const target=new URL(origin+WP_NAMESPACE+endpoint);
        const ips=nativePost?null:await resolve4(target.hostname);
        ctl.signal.throwIfAborted();
        if(!nativePost&&(!Array.isArray(ips)||ips.length===0||ips.length>32||!ips.every(isPublicIPv4)))fail();
        const body=new URLSearchParams({client_id:selected.client,resource,...fields}).toString();
        const response=await (nativePost??pinnedJsonPost)(target,{request,pinned:ips?.[0],signal:ctl.signal,body,limit:8192,
          headers:{'content-type':'application/x-www-form-urlencoded',accept:'application/json'}});
        const data=await boundedJson(response,8192,ctl.signal);
        ctl.signal.throwIfAborted();
        if(endpoint==='/oauth/revoke'){
          if(data===null||typeof data!=='object'||Object.keys(data).length!==0)fail();
          return true;
        }
        const pair=tokenPair(data,started);
        if(pair.expires_at<=now())fail();
        return pair;
      };
      return await Promise.race([run(),deadline,cancelled]);
    }catch{fail();}finally{clearTimeout(timer);outer.removeEventListener('abort',onAbort);}
  }
  return Object.freeze({
    exchange(code,verifier,signal){
      if(!validToken(code)||typeof verifier!=='string'||!PKCE.test(verifier))fail();
      return post('/oauth/token',{grant_type:'authorization_code',code,code_verifier:verifier,redirect_uri:selected.wpRedirect},signal);
    },
    refresh(refreshToken,signal){
      if(!validToken(refreshToken))fail();
      return post('/oauth/token',{grant_type:'refresh_token',refresh_token:refreshToken},signal);
    },
    revoke(token,signal){
      if(!validToken(token))fail();
      return post('/oauth/revoke',{token,token_type_hint:'refresh_token'},signal);
    },
  });
}
