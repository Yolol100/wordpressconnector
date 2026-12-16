import {approvedOrigins,approvedOrigin} from './staging-origins.mjs';
import {readProfile,PRODUCTION_READ,MANAGED_READ} from './native-read-profile.mjs';
import {DurableObject,WorkerEntrypoint} from 'cloudflare:workers';
import {Buffer} from 'node:buffer';
import {controlPlaneProfile} from '../control-plane-profile.mjs';
import {createDurableVaultDb} from './durable-vault-db.mjs';
import {createManagedSiteBroker} from './managed-site-broker.mjs';
import {createVPCWordPressPost} from './private-vpc-wordpress.mjs';
import {READ_INGRESS,OWNER_PROOF_INGRESS,boundedJson} from './site-read-broker.mjs';
import {PREPARE_INGRESS,ABORT_INGRESS} from './wordpress-oauth-contract.mjs';

const allowed=new Set([READ_INGRESS,OWNER_PROOF_INGRESS,PREPARE_INGRESS,ABORT_INGRESS]);
const unavailable=()=>Response.json({error:'Private site connection unavailable'},{status:403,headers:{'cache-control':'no-store'}});
const enabled=(env,req)=>env.SITE_PRIVATE_VPC_ENABLED==='1'&&controlPlaneProfile(env)!==null&&req instanceof Request&&req.method==='POST'&&
  allowed.has(req.url)&&!req.headers.has('authorization')&&!req.headers.has('cookie')&&!req.signal.aborted;
async function secret(value){
  const key=typeof value?.get==='function'?await value.get():value;
  if(typeof key!=='string'||!/^[a-f0-9]{64}$/.test(key))throw new Error('Secret unavailable');
  return key;
}

// Named service only: never expose it from the public default or map it to a route.
export class ManagedSiteRead extends WorkerEntrypoint {
  async fetch(req){
    if(!enabled(this.env,req)||typeof this.env.SITE_PRIVATE_VAULT?.getByName!=='function')return unavailable();
    try{const selected=readProfile(this.env.SITE_ENROLLMENT_PROFILE);
      const name=selected.id===PRODUCTION_READ?'private-production-read-vault-v1':selected.id===MANAGED_READ?'private-managed-read-vault-v1':'private-staging-read-vault-v1';
      return await this.env.SITE_PRIVATE_VAULT.getByName(name).fetch(req);}
    catch{return unavailable();}
  }
}
export class PrivateSiteReadVault extends DurableObject {
  async fetch(req){
    if(!enabled(this.env,req))return unavailable();
    try{
      const env=this.env,selected=readProfile(env.SITE_ENROLLMENT_PROFILE),profile=selected.id,control=controlPlaneProfile(env);
      if(!control||selected.resource!==control.resource||selected.issuer!==control.issuer||selected.tenant!==control.tenant)return unavailable();
      const origins=approvedOrigins(env.SITE_ENROLLMENT_ORIGIN,env.SITE_ENROLLMENT_ORIGINS,profile===PRODUCTION_READ);
      let origin=origins[0],forward=req;
      if(origins.length>1){
        const signal=AbortSignal.any([req.signal,AbortSignal.timeout(1000)]);
        const data=await boundedJson(req,4096,signal);
        origin=approvedOrigin(req.url===PREPARE_INGRESS||req.url===ABORT_INGRESS?data?.binding?.origin:data?.origin,origins);
        forward=new Request(req.url,{method:'POST',signal:req.signal,headers:{'content-type':'application/json'},body:JSON.stringify(data)});
      }
      const [key,egressKey]=await Promise.all([secret(env.SITE_PRIVATE_VAULT_KEY),secret(env.SITE_PRIVATE_EGRESS_KEY)]);
      if(key===egressKey||req.signal.aborted)return unavailable();
      const nativePost=createVPCWordPressPost({binding:env.SITE_PRIVATE_EGRESS,origin,key:egressKey,profile,multiple:origins.length>1});
      const broker=createManagedSiteBroker({origin,nativePost,profile,registry:env.REGISTRY,key:Buffer.from(key,'hex'),
        vaultDb:createDurableVaultDb(this.ctx.storage)});
      return await broker.fetch(forward);
    }catch{return unavailable();}
  }
}
