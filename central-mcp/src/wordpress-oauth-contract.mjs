import {readProfile} from './native-read-profile.mjs';
// Fixed first-party WordPress client. No caller-selected OAuth endpoints.
import {STAGING} from '../staging-config.mjs';
import {canonicalSiteOrigin,AccessDenied} from './site-policy.mjs';

export const WP_CLIENT=readProfile().client;
export const WP_CALLBACK=readProfile().wpRedirect;
export const WP_SCOPE='wpconnector:read';
export const WP_NAMESPACE='/wp-json/webactueel-wordpress-connector/v1';
export const NATIVE_MCP_PATH=WP_NAMESPACE+'/mcp';
export const CENTRAL_CALLBACK=readProfile().centralRedirect;
export const PREPARE_INGRESS='https://site-read-broker.internal/v1/pairing/prepare';
export const ABORT_INGRESS='https://site-read-broker.internal/v1/pairing/abort';
export const ID=/^site-[a-f0-9]{32}$/;
export const HEX=/^[a-f0-9]{64}$/;
export const WP_TOKEN=/^[A-Za-z0-9_-]{43}$/;
export const PKCE=/^[A-Za-z0-9._~-]{43,128}$/;
export const record=x=>x!==null&&typeof x==='object'&&!Array.isArray(x);
export const exact=(x,keys)=>record(x)&&Object.keys(x).length===keys.length&&keys.every(k=>Object.hasOwn(x,k));
export const fail=()=>{throw new AccessDenied('Site connection unavailable');};
const BINDING_KEYS=['site_id','tenant_id','subject','origin','challenge_sha256','expires_at'];
export const digestHex=async(value,cryptoProvider=globalThis.crypto)=>Array.from(new Uint8Array(await cryptoProvider.subtle.digest('SHA-256',new TextEncoder().encode(value))),x=>x.toString(16).padStart(2,'0')).join('');
export const randomHex=(cryptoProvider=globalThis.crypto)=>Array.from(cryptoProvider.getRandomValues(new Uint8Array(32)),x=>x.toString(16).padStart(2,'0')).join('');
export async function challenge(verifier,cryptoProvider=globalThis.crypto){
  if(typeof verifier!=='string'||!PKCE.test(verifier))fail();
  return btoa(String.fromCharCode(...new Uint8Array(await cryptoProvider.subtle.digest('SHA-256',new TextEncoder().encode(verifier))))).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
}
export function bindingOf(input,origin,now=Date.now(),allowExpired=false,tenant=STAGING.tenant){
  if(!exact(input,BINDING_KEYS)||typeof input.site_id!=='string'||!ID.test(input.site_id)||
      input.tenant_id!==tenant||typeof input.subject!=='string'||!/^[1-9][0-9]{2,19}$/.test(input.subject)||
      input.origin!==origin||canonicalSiteOrigin(origin)!==origin||typeof input.challenge_sha256!=='string'||!HEX.test(input.challenge_sha256)||
      !Number.isSafeInteger(input.expires_at)||!Number.isSafeInteger(input.expires_at*1000)||input.expires_at<=0||
      input.expires_at*1000>now+300000||(!allowExpired&&input.expires_at*1000<=now))fail();
  return Object.freeze(Object.fromEntries(BINDING_KEYS.map(k=>[k,input[k]])));
}
export const sameBinding=(a,b)=>BINDING_KEYS.every(k=>a?.[k]===b?.[k]);
export function tokenPair(data,issuedAt){
  if(!exact(data,['access_token','refresh_token','token_type','expires_in','scope'])||
      typeof data.access_token!=='string'||!WP_TOKEN.test(data.access_token)||typeof data.refresh_token!=='string'||!WP_TOKEN.test(data.refresh_token)||
      data.access_token===data.refresh_token||data.token_type!=='Bearer'||data.scope!==WP_SCOPE||data.expires_in!==900||
      !Number.isSafeInteger(issuedAt)||issuedAt<=0)fail();
  return Object.freeze({access_token:data.access_token,refresh_token:data.refresh_token,expires_at:issuedAt+900000});
}
export async function wordpressAuthorizeUrl(origin,state,verifier,profile){
  const selected=readProfile(profile);
  if(canonicalSiteOrigin(origin)!==origin||typeof state!=='string'||!HEX.test(state))fail();
  const u=new URL(origin+'/wp-admin/admin-post.php');
  u.search=new URLSearchParams({action:'wpconnector_oauth_authorize',client_id:selected.client,redirect_uri:selected.wpRedirect,
    response_type:'code',state,code_challenge:await challenge(verifier),code_challenge_method:'S256',
    resource:origin+NATIVE_MCP_PATH,scope:WP_SCOPE}).toString();
  return u.href;
}
