import {AccessDenied,assertReadPrincipal,isIdentifier,canonicalSiteOrigin} from './site-policy.mjs';
import {loadAuthorizedSite} from './registry.mjs';
import {DIRECT_DRAFT_TITLE_SCOPE} from './direct-draft-title-broker.mjs';
import {STAGING} from '../staging-config.mjs';

const exact=(v,k)=>!!v&&typeof v==='object'&&!Array.isArray(v)&&Object.keys(v).length===k.length&&k.every(x=>Object.hasOwn(v,x));
const ID=/^[A-Za-z0-9_-]{12,80}$/;
const TITLE=/^[^<>\u0000-\u001f\u007f\u202a-\u202e\u2066-\u2069]+$/u;
export function directDraftTitleAvailable(env){
  return env?.SITE_DIRECT_DRAFT_TITLE_ENABLED==='1'&&env.AUTH_SERVER_URL===STAGING.issuer&&
    env.MCP_SERVER_URL===STAGING.resource&&typeof env.SITE_DIRECT_DRAFT_TITLE_BROKER?.directDraftTitle==='function';
}
export async function delegateDirectDraftTitle(env,actor,input){
  if(!directDraftTitleAvailable(env))throw new AccessDenied('Direct draft title unavailable');
  assertReadPrincipal(actor);
  if(actor.tenantId!==STAGING.tenant||!actor.scopes.includes(DIRECT_DRAFT_TITLE_SCOPE)||
     !exact(input,['site_id','post_id','request_id','title'])||!isIdentifier(input.site_id)||
     !Number.isSafeInteger(input.post_id)||input.post_id<1||
     typeof input.request_id!=='string'||!ID.test(input.request_id)||
     typeof input.title!=='string'||input.title.length>160||!TITLE.test(input.title)||input.title.trim()!==input.title)
    throw new AccessDenied('Direct draft title unavailable');
  const args=Object.freeze({...input});
  const select=async()=>{
    const site=await loadAuthorizedSite(env.REGISTRY,actor,args.site_id);
    if(canonicalSiteOrigin(site.site_url)!==site.site_url)throw new AccessDenied();
    return site.site_url;
  };
  const origin=await select();
  // Resolve the exact authorized origin; never forward a caller URL or token.
  const {title,...target}=args;
  const binding=Object.freeze({tenant_id:actor.tenantId,subject:actor.subject,origin,...target});
  try{
    const r=await env.SITE_DIRECT_DRAFT_TITLE_BROKER.directDraftTitle({...binding,title});
    if(!exact(r,[...Object.keys(binding),'state'])||r.state!=='verified'||
       !Object.keys(binding).every(k=>r[k]===binding[k])||await select()!==origin)throw new AccessDenied();
    return {state:'verified',post_id:args.post_id,request_id:args.request_id};
  }catch{throw new AccessDenied('Direct draft title outcome unavailable; do not retry automatically');}
}
