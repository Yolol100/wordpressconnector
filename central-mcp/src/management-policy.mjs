// Deliberately narrow staging-only first management capabilities. The user
// cannot choose a native action, scope, arbitrary URL, role or field name.
import {AccessDenied,canonicalSiteOrigin,isIdentifier} from './site-policy.mjs';

export const CAPABILITIES=Object.freeze({
  'file_text':Object.freeze({scope:'sites:files-text',nativeScope:'wpconnector:central-files-text'}),
  'elementor_heading':Object.freeze({scope:'sites:elementor-heading',nativeScope:'wpconnector:central-elementor-heading'}),
  'woocommerce_draft_name':Object.freeze({scope:'sites:woocommerce-draft-name',nativeScope:'wpconnector:central-woocommerce-draft-name'}),
});
export const DIRECT_MANAGEMENT_SCOPES=Object.freeze(Object.fromEntries(Object.entries(CAPABILITIES).map(([name,cap])=>[name,cap.scope+':direct'])));
export const exact=(value,keys)=>value!==null&&typeof value==='object'&&!Array.isArray(value)&&
  Object.keys(value).length===keys.length&&keys.every(k=>Object.hasOwn(value,k));
export const deny=()=>{throw new AccessDenied('Management operation unavailable');};
export const HEX=/^[a-f0-9]{64}$/;
const REQUEST=/^[A-Za-z0-9_-]{12,80}$/;
const SEGMENT=/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,79}$/;
const positive=n=>Number.isSafeInteger(n)&&n>0;
const unicode=value=>typeof value==='string'&&value.isWellFormed();
export function parseTarget(capability,target){
  if(!Object.hasOwn(CAPABILITIES,capability))deny();
  let key,canonical;
  if(capability==='file_text'){
    if(!exact(target,['path'])||typeof target.path!=='string'||target.path.length>220)deny();
    const parts=target.path.split('/');
    if(parts.length<4||parts[0]!=='wp-content'||!['plugins','themes'].includes(parts[1])||
       !parts.every(p=>SEGMENT.test(p)&&p!=='..'&&p!=='.')||
       !/\.(?:css|txt|md)$/.test(target.path)||
       parts.slice(2).some(p=>/(?:^|[_.-])(?:secret|credential|password|token|backup|private|auth)(?:[_.-]|$)/i.test(p)))deny();
    key=target.path;canonical={path:target.path};
  }else if(capability==='elementor_heading'){
    if(!exact(target,['post_id','element_id'])||!positive(target.post_id)||
       typeof target.element_id!=='string'||!/^[a-zA-Z0-9_-]{3,80}$/.test(target.element_id))deny();
    key=String(target.post_id)+':'+target.element_id;canonical={post_id:target.post_id,element_id:target.element_id};
  }else{
    if(!exact(target,['product_id'])||!positive(target.product_id))deny();
    key=String(target.product_id);canonical={product_id:target.product_id};
  }
  return Object.freeze({target:Object.freeze(canonical),target_key:key});
}
export function checkValue(capability,value){
  if(!unicode(value)||/[\u202a-\u202e\u2066-\u2069]/u.test(value))deny();
  if(capability==='file_text'){
    if(new TextEncoder().encode(value).length>16384||/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/u.test(value))deny();
  }else if(!value||value.length>160||value.trim()!==value||/[<>\[\]{}\u0000-\u001f\u007f]/u.test(value))deny();
  return value;
}
export function operation(input,origin){
  if(!exact(input,['tenant_id','subject','site_id','origin','request_id','capability','target','value'])||
     ![input.tenant_id,input.subject,input.site_id].every(isIdentifier)||
     typeof input.request_id!=='string'||!REQUEST.test(input.request_id)||
     input.origin!==origin||canonicalSiteOrigin(origin)!==origin||
     typeof input.capability!=='string'||!Object.hasOwn(CAPABILITIES,input.capability))deny();
  const t=parseTarget(input.capability,input.target);
  return Object.freeze({tenant_id:input.tenant_id,subject:input.subject,site_id:input.site_id,origin,
    request_id:input.request_id,capability:input.capability,target:t.target,target_key:t.target_key,
    value:checkValue(input.capability,input.value)});
}
// Fixed mapping to existing native adapters. This is a private plan, not an
// authorization decision and never a general execute() tool. The native port
// must independently authenticate the dedicated native scope, enforce the
// approved target and draft/widget predicate, and lock/recheck the snapshot.
export function nativePlan(op,{snapshot,before_sha256}={}){
  const t=op.target;
  let readAction,readPayload,writeAction,writePayload;
  switch(op.capability){
    case 'file_text':
      readAction='filesystem.read_text';readPayload={path:t.path};
      writeAction='filesystem.write_text';writePayload={path:t.path,content:op.value};
      if(before_sha256!==undefined){
        if(typeof before_sha256!=='string'||!HEX.test(before_sha256))deny();
        writePayload.expected_sha256=before_sha256;
      }
      if(t.path.endsWith('.css'))writePayload.acknowledge_active_content=true;
      break;
    case 'elementor_heading':
      readAction='elementor.inspect';readPayload={id:t.post_id};
      writeAction='elementor.patch_element';writePayload={id:t.post_id,element_id:t.element_id,settings:{title:op.value}};break;
    case 'woocommerce_draft_name':
      readAction='woocommerce.product.get';readPayload={id:t.product_id};
      writeAction='woocommerce.product.update';writePayload={id:t.product_id,name:op.value};break;
    default:deny();
  }
  if(snapshot!==undefined&&(typeof snapshot!=='string'||!HEX.test(snapshot)))deny();
  if(snapshot!==undefined&&op.capability==='file_text'&&before_sha256===undefined)deny();
  return Object.freeze({read:Object.freeze({action:readAction,payload:readPayload,dry_run:true,confirm:false}),
    preview:Object.freeze({action:writeAction,payload:writePayload,dry_run:true,confirm:false}),
    ...(snapshot===undefined?{}:{apply:Object.freeze({action:writeAction,payload:writePayload,dry_run:false,confirm:true,
      expected_state_token:snapshot,request_id:op.request_id})})});
}
