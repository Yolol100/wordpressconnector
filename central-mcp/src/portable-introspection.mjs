// Resource-server introspection, not an OAuth issuer. The operator pins the
// issuer, endpoint, permitted client and resource independently of requests.
import { request as httpsRequest } from 'node:https';
import { canonicalSiteOrigin } from './site-policy.mjs';

const TOKEN = /^[A-Za-z0-9._~+\/-]{20,4096}={0,2}$/;
const TEXT = /^[\x21-\x7e]{1,2048}$/;
const MAX_BYTES = 16384;
const fail = () => new Error('OAuth token unavailable');
const formEncode = value => new URLSearchParams({v:value}).toString().slice(2);

export function createIntrospectionValidator({issuer, endpoint, resource, tenantId, clientId,
  introspectionId, introspectionSecret, request = httpsRequest,
  now = () => Math.floor(Date.now()/1000)} = {}) {
  const canonical = value => canonicalSiteOrigin(value) === value;
  if (!canonical(issuer) || typeof resource !== 'string' || !resource.endsWith('/mcp') ||
      !canonical(resource.slice(0,-4)) || ![tenantId,clientId,introspectionId,introspectionSecret].every(v=>typeof v==='string'&&TEXT.test(v)) ||
      typeof request !== 'function' || typeof now !== 'function') throw fail();
  const url = new URL(endpoint);
  if (url.origin !== issuer || url.href !== endpoint || url.username || url.password ||
      url.search || url.hash || !/^\/[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*$/.test(url.pathname)) throw fail();
  const authorization = 'Basic '+Buffer.from(formEncode(introspectionId)+':'+formEncode(introspectionSecret)).toString('base64');
  return async ({token, resource:aud, issuer:iss, signal} = {}) => {
    if (iss!==issuer || aud!==resource || typeof token!=='string' || !TOKEN.test(token) || !(signal instanceof AbortSignal)) throw fail();
    const ctl=AbortSignal.any([signal,AbortSignal.timeout(2500)]);
    const body=new URLSearchParams({token,token_type_hint:'access_token'}).toString();
    const data=await new Promise((resolve,reject)=>{
      let req;
      const rejectSafe=()=>reject(fail());
      try {
        ctl.throwIfAborted();
        req=request(url,{method:'POST',agent:false,minVersion:'TLSv1.2',rejectUnauthorized:true,signal:ctl,
          headers:{authorization,'content-type':'application/x-www-form-urlencoded',accept:'application/json','content-length':Buffer.byteLength(body),'cache-control':'no-store'}},res=>{
          res.on('error',rejectSafe);res.on('aborted',rejectSafe);
          if (res.statusCode!==200 || !/^application\/json(?:\s*;|$)/i.test(res.headers['content-type']||'') ||
              (res.headers['content-encoding'] && res.headers['content-encoding']!=='identity')) {res.destroy();rejectSafe();return;}
          const chunks=[];let size=0;
          res.on('data',chunk=>{size+=chunk.length;if(size>MAX_BYTES){res.destroy();rejectSafe();}else chunks.push(chunk);});
          res.on('end',()=>{try{ctl.throwIfAborted();if(!res.complete)throw fail();resolve(JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(Buffer.concat(chunks))));}catch{rejectSafe();}});
        });
        req.on('error',rejectSafe);req.end(body);
      }catch{req?.destroy();rejectSafe();}
    });
    const t=now();
    // Require the issuer's explicit access-token and trusted identity claims.
    // No refresh token, ID token, foreign client, future token or default scope.
    if (!data || data.active!==true || data.iss!==issuer || data.aud!==resource ||
        data.tenant_id!==tenantId || data.provider!=='github' || typeof data.sub!=='string' || !/^[1-9][0-9]{2,19}$/.test(data.sub) ||
        data.client_id!==clientId || data.token_use!=='access' || typeof data.token_type!=='string' || data.token_type.toLowerCase()!=='bearer' ||
        !Number.isSafeInteger(t) || t<=0 || !Number.isSafeInteger(data.exp) || data.exp<=t ||
        (data.nbf!==undefined && (!Number.isSafeInteger(data.nbf)||data.nbf>t)) || typeof data.scope!=='string' ||
        data.scope.length>1024 || !data.scope.split(' ').includes('sites:read')) throw fail();
    return Object.freeze({active:true,iss:issuer,aud:resource,tenant_id:tenantId,provider:'github',sub:data.sub,
      exp:data.exp,scopes:Object.freeze(data.scope.split(' ')),client_id:clientId});
  };
}
