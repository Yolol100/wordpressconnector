// Internal, disabled-by-default protocol. This is not a grant store or an HTTP route.
import { canonicalSiteOrigin } from './site-policy.mjs';
import { IDENTITY_FIELDS } from './site-read-broker.mjs';
import {controlPlaneAudience} from '../control-plane-profile.mjs';
import {PRODUCTION} from '../staging-config.mjs';

const domain='webactueel/wordpress-outbound-read/v1';
export const OUTBOUND_ACTION='site.identity.inspect';
export const OUTBOUND_CONFIGURE_PATH='/wordpress/outbound-configure';
export const OUTBOUND_AUDIENCE='https://webactueel-central-mcp-staging.andrew-baeten.workers.dev';
export const PRODUCTION_OUTBOUND_AUDIENCE=new URL(PRODUCTION.resource).origin;
export const outboundAudience=env=>controlPlaneAudience(env);
const hex=/^[a-f0-9]{32}$/;
const b64=/^[A-Za-z0-9_-]{86}$/;
const encoder=new TextEncoder();
const equalKeys=(o,ks)=>o!==null&&typeof o==='object'&&!Array.isArray(o)&&Object.keys(o).length===ks.length&&ks.every(k=>Object.hasOwn(o,k));
function context(scope) {
  if (!equalKeys(scope,['aud','site','grant']) || ![OUTBOUND_AUDIENCE,PRODUCTION_OUTBOUND_AUDIENCE].includes(scope.aud) || scope.site!==canonicalSiteOrigin(scope.site) || !/\.[a-z]{2,63}$/.test(scope.site) || typeof scope.grant!=='string' || !hex.test(scope.grant)) throw new Error('Invalid protocol scope');
}
function frame(kind,body) { return encoder.encode(domain+'\n'+kind+'\n'+body); }
function decodeSignature(sig) {
  if(typeof sig!=='string'||!b64.test(sig))throw new Error('Invalid signature');
  const bytes=Uint8Array.from(atob(sig.replace(/-/g,'+').replace(/_/g,'/')+'=='),c=>c.charCodeAt(0));
  if(encodeSignature(bytes)!==sig)throw new Error('Noncanonical signature');
  return bytes;
}
function encodeSignature(buf) {return btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');}
function parse(body,cap) {
  if(typeof body!=='string'||body.length>cap||encoder.encode(body).byteLength>cap)throw new Error('Invalid envelope size');
  return JSON.parse(body);
}
function assertTime(t, min, max) {
  if(!Number.isSafeInteger(t)||t<min||t>max)throw new Error('Invalid envelope time');
}
function matches(v,c) {return v.aud===c.aud&&v.site===c.site&&v.grant===c.grant;}
export async function makeReadJob(key, scope, input, now) {
  context(scope);
  if(!Number.isSafeInteger(now)||!equalKeys(input,['nonce','job','lease','exp'])||
    ![input.nonce,input.job,input.lease].every(x=>typeof x==='string'&&hex.test(x)))throw new Error('Invalid read job');
  assertTime(input.exp,now+1,now+30);
  const body=JSON.stringify({aud:scope.aud,site:scope.site,grant:scope.grant,...input,action:OUTBOUND_ACTION});
  const sig=await crypto.subtle.sign('Ed25519',key,frame('job',body));
  return {body,signature:encodeSignature(sig)};
}
export async function verifySiteMessage(key,kind,body,signature,scope,now) {
  context(scope);
  if(!Number.isSafeInteger(now)||!['poll','result','revoke'].includes(kind))throw new Error('Invalid message kind');
  const result=kind==='result';
  const v=parse(body,result?12288:1024);
  const fields=['aud','site','grant','nonce','ts',...(result?['job','lease','identity']:[])];
  if(!equalKeys(v,fields)||!matches(v,scope)||typeof v.nonce!=='string'||!hex.test(v.nonce))throw new Error('Invalid site message');
  assertTime(v.ts,now-30,now+5);
  if(result&&(![v.job,v.lease].every(x=>typeof x==='string'&&hex.test(x))||
    !equalKeys(v.identity,['fields','fingerprint'])||
    !equalKeys(v.identity.fields,IDENTITY_FIELDS)||
    !Object.values(v.identity.fields).every(x=>typeof x==='string'&&encoder.encode(x).byteLength<=1024)||
    typeof v.identity.fingerprint!=='string'||!/^[a-f0-9]{64}$/.test(v.identity.fingerprint)))throw new Error('Invalid result projection');
  if(!await crypto.subtle.verify('Ed25519',key,decodeSignature(signature),frame(kind,body)))throw new Error('Invalid site signature');
  // The caller must atomically claim the poll clock or nonce under the current active grant;
  // a verified signature alone never authorizes an operation or releases data.
  return v;
}
