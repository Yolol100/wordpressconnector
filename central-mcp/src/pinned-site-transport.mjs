// Node-only adapter. Not a Cloudflare Worker polyfill: a verified private
// egress runtime must provide this transport, with the exact owner-approved
// site token. No public listener, proxy, automatic refresh or fallback.
import { resolve4 as dnsResolve4 } from 'node:dns/promises';
import { request as httpsRequest } from 'node:https';
import { isIP } from 'node:net';
import { canonicalSiteOrigin, READ_ACTIONS, AccessDenied } from './site-policy.mjs';
import { boundedJson } from './site-read-broker.mjs';
const PATH='/wp-json/webactueel-wordpress-connector/v1/mcp';
const fail=()=>{throw new AccessDenied('Private site transport unavailable');};
export function isPublicIPv4(ip){
  if(typeof ip!=='string'||isIP(ip)!==4)return false;
  const [a,b,c]=ip.split('.').map(Number);
  return a>0&&a<224&&a!==10&&a!==127&&!(a===100&&b>=64&&b<=127)&&!(a===169&&b===254)&&!(a===172&&b>=16&&b<=31)&&!(a===192&&(b===168||b===0||(b===88&&c===99)))&&!(a===198&&(b===18||b===19||(b===51&&c===100)))&&!(a===203&&b===0&&c===113);
}
export function createPinnedSiteTransport({origin,getCredential,resolve4=dnsResolve4,request=httpsRequest,now=Date.now}){
  if(typeof origin!=='string'||canonicalSiteOrigin(origin)!==origin||typeof getCredential!=='function')fail();
  const target=new URL(origin+PATH);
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
        const ips=await resolve4(target.hostname);
        if(!Array.isArray(ips)||ips.length===0||ips.length>32||!ips.every(isPublicIPv4))fail();
        checkApproval();
        const credential=await getCredential();
        if(!credential||credential.audience!==target.href||credential.scope!=='wpconnector:read'||!Number.isSafeInteger(credential.expires_at)||credential.expires_at<=now()||credential.expires_at>now()+3600000||typeof credential.token!=='string'||!/^[A-Za-z0-9._~+\/-]{20,4096}={0,2}$/.test(credential.token))fail();
        checkApproval();
        const pinned=ips[0];
        const body=JSON.stringify({jsonrpc:'2.0',id:rpc.id,method:'tools/call',params:{name:'wordpress_connector_execute',arguments:{action:args.action,payload:{},dry_run:true,confirm:false,request_id:rpc.id},_meta:{'io.modelcontextprotocol/protocolVersion':'2026-07-28','io.modelcontextprotocol/clientInfo':{name:'webactueel-private-read-broker',version:'0.1.0'},'io.modelcontextprotocol/clientCapabilities':{}}}});
        // HTTPS hostname/SNI and certificate verification remain against the
        // approved host; only the address lookup is replaced. No proxy/redirect.
        checkApproval();
        if(credential.expires_at<=now())fail();
        return await new Promise((resolve,reject)=>{
          const req=request(target,{method:'POST',agent:false,family:4,autoSelectFamily:false,servername:target.hostname,rejectUnauthorized:true,signal:controller.signal,lookup(host,opts,cb){if(host!==target.hostname)return cb(new Error('lookup refused'));return opts.all?cb(null,[{address:pinned,family:4}]):cb(null,pinned,4);},headers:{authorization:'Bearer '+credential.token,'content-type':'application/json',accept:'application/json','content-length':Buffer.byteLength(body),'cache-control':'no-store','mcp-protocol-version':'2026-07-28','mcp-method':'tools/call','mcp-name':'wordpress_connector_execute'}},res=>{
            if(res.statusCode!==200||!/^application\/json(?:\s*;|$)/i.test(res.headers['content-type']??'')||res.headers['content-encoding']){res.destroy();reject(new AccessDenied());return;}
            let n=0;const chunks=[];
            res.on('data',chunk=>{n+=chunk.length;if(n>65536){res.destroy();req.destroy();reject(new AccessDenied());return;}chunks.push(chunk);});
            res.on('error',reject);res.on('aborted',()=>reject(new AccessDenied()));res.on('end',()=>resolve(new Response(Buffer.concat(chunks),{headers:{'content-type':'application/json','cache-control':'no-store'}})));
          });
          req.on('error',reject);req.end(body);
        });
      };
      return await Promise.race([run(),deadline,cancelled]);
    }catch{throw new AccessDenied('Private site transport unavailable');}
    finally{clearTimeout(timer);if(incoming instanceof Request)incoming.signal.removeEventListener('abort',stop);}
  }};
}
