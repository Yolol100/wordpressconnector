import {approvedOrigins,approvedOrigin} from './staging-origins.mjs';
import {readProfile,PRODUCTION_READ} from './native-read-profile.mjs';
import {timingSafeEqual} from 'node:crypto';
import {resolve4 as defaultResolve4} from 'node:dns/promises';
import {request as defaultRequest} from 'node:https';
import {boundedJson} from './site-read-broker.mjs';
import {pinnedJsonPost,isPublicIPv4} from './pinned-site-transport.mjs';
import {normalizeEgressCall,validateEgressConfig,VPC_URL,VPC_AUTH} from './private-vpc-wordpress.mjs';

const deny=()=>Response.json({error:'Private WordPress egress unavailable'},{status:403,headers:{'cache-control':'no-store'}});
export function createPrivateVPCWordPressEndpoint({origin,originsJson,key,profile,resolve4=defaultResolve4,request=defaultRequest}){
  const origins=approvedOrigins(origin,originsJson,readProfile(profile).id===PRODUCTION_READ);
  for(const target of origins)validateEgressConfig(target,key);
  if(typeof resolve4!=='function'||typeof request!=='function')throw new Error('Private WordPress egress unavailable');
  const expected=Buffer.from(key,'ascii');
  return Object.freeze({async fetch(incoming){
    if(!(incoming instanceof Request)||incoming.url!==VPC_URL||incoming.method!=='POST'||
       incoming.headers.has('authorization')||incoming.headers.has('cookie')||incoming.signal.aborted)return deny();
    const provided=incoming.headers.get(VPC_AUTH);
    if(!provided||!/^[a-f0-9]{64}$/.test(provided)||
       !timingSafeEqual(expected,Buffer.from(provided,'ascii')))return deny();
    const deadline=new AbortController();
    const signal=AbortSignal.any([incoming.signal,deadline.signal]);
    let timer,stop;
    try{
      const interrupted=new Promise((_,reject)=>{
        stop=()=>reject(new Error('Private egress interrupted'));
        if(signal.aborted)stop();
        else signal.addEventListener('abort',stop,{once:true});
        timer=setTimeout(()=>deadline.abort(),2500);
      });
      const run=async()=>{
        const data=await boundedJson(incoming,8192,signal);
        let selected=origin,payload=data;
        if(origins.length>1){
          if(!data||typeof data!=='object'||Array.isArray(data))return deny();
          const {origin:target,...rest}=data;
          selected=approvedOrigin(target,origins);payload=rest;
        }
        const safe=normalizeEgressCall(payload,selected,profile);
        const ips=await resolve4(safe.target.hostname);
        signal.throwIfAborted();
        if(!Array.isArray(ips)||ips.length<1||ips.length>32||!ips.every(isPublicIPv4))return deny();
        const response=await pinnedJsonPost(safe.target,{request,pinned:ips[0],signal,body:safe.body,headers:safe.headers,limit:safe.limit});
        const result=await boundedJson(response,safe.limit,signal);
        signal.throwIfAborted();
        return Response.json(result,{headers:{'cache-control':'no-store'}});
      };
      return await Promise.race([run(),interrupted]);
    }catch{return deny();}
    finally{clearTimeout(timer);signal.removeEventListener('abort',stop);deadline.abort();}
  }});
}

// The tunnel connector must run on the same host. This listener never binds
// a LAN interface and the VPC binding must be a single HTTP service.
export async function createLocalVPCWordPressListener(config){
  const {createServer}=await import('node:http');
  const {Readable}=await import('node:stream');
  const endpoint=createPrivateVPCWordPressEndpoint(config);
  const target=new URL(VPC_URL);
  const server=createServer({requestTimeout:3000,headersTimeout:3000,keepAliveTimeout:1000,maxHeaderSize:4096},async(req,res)=>{
    const stop=new AbortController();
    const disconnect=()=>stop.abort();
    res.once('close',disconnect);
    let response;
    try{
      const k=req.headersDistinct[VPC_AUTH],ct=req.headersDistinct['content-type'];
      if(req.socket.remoteAddress!=='127.0.0.1'||req.method!=='POST'||req.url!==target.pathname||
         req.headersDistinct.host?.length!==1||req.headers.host!==target.host||
         k?.length!==1||ct?.length!==1||req.headers.authorization||req.headers.cookie||
         req.headers['content-encoding'])response=deny();
      else response=await endpoint.fetch(new Request(VPC_URL,{method:'POST',signal:stop.signal,duplex:'half',
        headers:{'content-type':ct[0],[VPC_AUTH]:k[0]},body:Readable.toWeb(req)}));
      if(!res.destroyed){
        res.writeHead(response.status,{'content-type':'application/json','cache-control':'no-store','connection':'close'});
        res.end(await response.text());
      }
    }catch{if(!res.destroyed){res.writeHead(403,{'connection':'close'});res.end();}}
    finally{res.removeListener('close',disconnect);}
  });
  server.maxConnections=16;
  return server;
}
