// Actual TLS listener for the portable resource. No proxy-header trust or
// public enrollment/broker route. The host and TLS material are operator-owned.
import { createServer } from 'node:https';
import { canonicalSiteOrigin } from './site-policy.mjs';
const MAX_BODY=16384, MAX_REPLY=262144;
const paths=new Set(['/mcp','/.well-known/oauth-protected-resource/mcp']);
const inputHeaders=new Set(['host','origin','cookie','authorization','content-type','accept','mcp-protocol-version','mcp-method','mcp-name','content-length','transfer-encoding']);
const outputHeaders=new Set(['content-type','www-authenticate','allow']);
function sendError(res,status,error){if(res.destroyed||res.headersSent)return;res.writeHead(status,{'content-type':'application/json','cache-control':'no-store',connection:'close'});res.end(JSON.stringify({error}));}
function readBody(req,signal){return new Promise((resolve,reject)=>{
  const chunks=[];let size=0;
  const cleanup=()=>{req.off('data',data);req.off('end',end);req.off('error',abort);req.off('aborted',abort);signal.removeEventListener('abort',abort);};
  const abort=()=>{cleanup();req.pause();reject(408);};
  const data=chunk=>{size+=chunk.length;if(size>MAX_BODY){cleanup();req.pause();reject(413);}else chunks.push(chunk);};
  const end=()=>{cleanup();resolve(Buffer.concat(chunks));};
  if(signal.aborted){abort();return;}
  signal.addEventListener('abort',abort,{once:true});req.on('error',abort);req.on('aborted',abort);req.on('end',end);req.on('data',data);
});}
async function replyBytes(response,signal){
  if(!response.body)return Buffer.alloc(0);
  const reader=response.body.getReader();const chunks=[];let size=0;
  const cancel=()=>{void reader.cancel().catch(()=>{});};signal.addEventListener('abort',cancel,{once:true});
  try{while(true){signal.throwIfAborted();const {done,value}=await reader.read();signal.throwIfAborted();if(done)break;size+=value.byteLength;if(size>MAX_REPLY)throw Error('Response limit');chunks.push(value);}return Buffer.concat(chunks);}
  finally{signal.removeEventListener('abort',cancel);cancel();reader.releaseLock();}
}
export function createPortableHttpsServer({origin,resource,key,cert}={}){
  if(canonicalSiteOrigin(origin)!==origin||typeof resource?.fetch!=='function'||!key||!cert)throw Error('Missing trusted server configuration');
  const host=new URL(origin).host;
  const server=createServer({key,cert,minVersion:'TLSv1.2',maxHeaderSize:16384,headersTimeout:5000,requestTimeout:10000,keepAliveTimeout:2000},async(req,res)=>{
    const ctl=new AbortController();const stop=()=>ctl.abort();res.once('close',stop);const timer=setTimeout(stop,12000);
    try{
      const headers=new Headers();const seen=new Set();
      for(let i=0;i<req.rawHeaders.length;i+=2){const name=req.rawHeaders[i].toLowerCase();if(!inputHeaders.has(name))continue;if(seen.has(name)){sendError(res,400,'invalid_request');return;}seen.add(name);headers.set(name,req.rawHeaders[i+1]);}
      if(headers.get('host')!==host||headers.has('cookie')){sendError(res,400,'invalid_request');return;}
      if(!paths.has(req.url)){sendError(res,404,'not_found');return;}
      if(!['GET','POST'].includes(req.method)){sendError(res,405,'method_not_allowed');return;}
      const length=headers.get('content-length');if(length!==null&&(!/^\d+$/.test(length)||Number(length)>MAX_BODY)){sendError(res,413,'request_too_large');return;}
      const body=await readBody(req,ctl.signal);
      if(req.method==='GET'&&body.length){sendError(res,400,'invalid_request');return;}
      const response=await resource.fetch(new Request(origin+req.url,{method:req.method,headers,body:req.method==='POST'?body:undefined,signal:ctl.signal}));
      if(!(response instanceof Response))throw Error('Invalid resource response');
      const bytes=await replyBytes(response,ctl.signal);ctl.signal.throwIfAborted();
      const out={'cache-control':'no-store','content-length':bytes.length};for(const [name,value] of response.headers)if(outputHeaders.has(name))out[name]=value;
      res.writeHead(response.status,out);res.end(bytes);
    }catch(error){sendError(res,error===413?413:ctl.signal.aborted||error===408?408:500,error===413?'request_too_large':ctl.signal.aborted||error===408?'request_timeout':'request_failed');}
    finally{clearTimeout(timer);res.off('close',stop);}
  });
  server.maxHeadersCount=64;server.maxConnections=32;server.setTimeout(15000,socket=>socket.destroy());
  server.on('checkContinue',(_req,res)=>sendError(res,417,'expectation_failed'));
  server.on('upgrade',(_req,socket)=>socket.destroy());server.on('connect',(_req,socket)=>socket.destroy());
  return server;
}
