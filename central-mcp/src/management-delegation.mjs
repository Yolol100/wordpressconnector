// Resource gateway. Only authenticated actors and current site grants enter
// the private broker; never use the caller's URL, scope or native action.
import {AccessDenied,canonicalSiteOrigin} from './site-policy.mjs';
import {loadAuthorizedSite} from './registry.mjs';
import {CAPABILITIES,exact,deny,operation,checkValue} from './management-policy.mjs';

export function managementAvailable(env){
  if(env?.DEPLOYMENT_MODE!=='staging'||env?.SITE_MANAGEMENT_ENABLED!=='1'||
     typeof env?.SITE_MANAGEMENT_BROKER?.manage!=='function')return false;
  try{return canonicalSiteOrigin(env.SITE_MANAGEMENT_ORIGIN)===env.SITE_MANAGEMENT_ORIGIN;}catch{return false;}
}
export async function delegateManagement(env,actor,input){
  if(!managementAvailable(env)||actor?.verified!==true||!Array.isArray(actor.scopes)||
     !exact(input,['site_id','request_id','capability','target','value','mode'])||
     typeof input.capability!=='string'||!Object.hasOwn(CAPABILITIES,input.capability)||!actor.scopes.includes('sites:read')||
     !actor.scopes.includes(CAPABILITIES[input.capability].scope)||!['preview','apply'].includes(input.mode))deny();
  const mode=input.mode;
  const op=operation({tenant_id:actor.tenantId,subject:actor.subject,origin:env.SITE_MANAGEMENT_ORIGIN,
    site_id:input.site_id,request_id:input.request_id,capability:input.capability,target:input.target,value:input.value},env.SITE_MANAGEMENT_ORIGIN);
  const {target_key,...raw}=op;
  const ident=['tenant_id','subject','site_id','origin','request_id','capability','target_key'];
  const ctl=new AbortController();let timer;
  try{
    const select=async()=>{
      ctl.signal.throwIfAborted();const selected=await loadAuthorizedSite(env.REGISTRY,actor,op.site_id);
      ctl.signal.throwIfAborted();if(selected.site_url!==op.origin)deny();
    };
    const task=async()=>{
      await select();
      const result=await env.SITE_MANAGEMENT_BROKER.manage({...raw,mode});
      ctl.signal.throwIfAborted();
      if(!exact(result,[...ident,'state',...(mode==='preview'?['before','expires_at']:['value'])])||
        ident.some(k=>result[k]!==op[k])||result.state!==(mode==='preview'?'preview':'verified'))deny();
      await select();
      if(mode==='preview'){
        const t=Math.floor(Date.now()/1000);
        if(!Number.isSafeInteger(result.expires_at)||result.expires_at<=t||result.expires_at>t+300||
          checkValue(op.capability,result.before)===op.value)deny();
        return {state:'preview',capability:op.capability,target:op.target,request_id:op.request_id,
          before:result.before,proposed:op.value,expires_at:result.expires_at};
      }
      if(result.value!==op.value)deny();
      return {state:'verified',capability:op.capability,target:op.target,request_id:op.request_id,value:result.value};
    };
    const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new AccessDenied());},10000);});
    return await Promise.race([task(),deadline]);
  }catch{
    if(mode==='apply')throw new AccessDenied('Management write not verified; do not retry automatically');
    deny();
  }finally{clearTimeout(timer);ctl.abort();}
}
