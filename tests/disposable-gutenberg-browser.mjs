// Test-only, secret-free Chrome DevTools driver. No external browsing or dependencies.
import {spawn} from "node:child_process";
import {mkdtemp,readFile,rm} from "node:fs/promises";
import {join,resolve} from "node:path";
import {setTimeout as delay} from "node:timers/promises";
import {once} from "node:events";
import assert from "node:assert/strict";

const root=process.env.RUNNER_TEMP;
const id=Number(process.argv[2]);
if(process.env.GITHUB_ACTIONS!=="true" || process.env.WPCONNECTOR_QA_DISPOSABLE!=="1"
    || !root || !root.startsWith("/") || resolve(root)==="/" || !Number.isSafeInteger(id) || id<1) {
  throw new Error("Require disposable fixture.");
}
const origin="http://127.0.0.1:8765";
const profile=await mkdtemp(join(root,"wpconnector-chrome-"));
const chrome=spawn("google-chrome",[
  "--headless=new","--no-sandbox","--disable-dev-shm-usage","--disable-background-networking",
  "--disable-sync","--disable-default-apps","--no-first-run","--disable-extensions",
  "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1",
  "--remote-debugging-address=127.0.0.1","--remote-debugging-port=0",
  "--user-data-dir="+profile,"about:blank"
],{stdio:"ignore"});
let socket, pending=new Map(), seq=0, fatal=null, requests=0;
const endedRequests=new Set(), interceptions=new Set();
function send(method,params={}) {
  const requestId=++seq;
  return new Promise((resolve,reject)=>{
    const timer=setTimeout(()=>{pending.delete(requestId);reject(new Error("CDP timed out: "+method));},20000);
    pending.set(requestId,{resolve,reject,timer,method});
    socket.send(JSON.stringify({id:requestId,method,params}));
  });
}
async function evaluate(expression) {
  if(fatal) throw fatal;
  const r=await send("Runtime.evaluate",{expression,awaitPromise:true,returnByValue:true});
  if(r.exceptionDetails) throw new Error("Browser evaluation failed.");
  return r.result.value;
}
async function waitFor(expression,label) {
  const deadline=Date.now()+45000;
  while(Date.now()<deadline) {
    if(fatal) throw fatal;
    try{if(await evaluate(expression)) return;}catch(error){if(fatal) throw fatal;}
    await delay(250);
  }
  throw new Error("Timed out: "+label);
}
try {
  let devtools;
  for(let n=0;n<100;n++) {
    try{devtools=(await readFile(join(profile,"DevToolsActivePort"),"utf8")).split("\n");break;}catch{}
    if(chrome.exitCode!==null) throw new Error("Chrome exited before DevTools.");
    await delay(100);
  }
  const port=Number(devtools?.[0]);
  assert(Number.isInteger(port)&&port>0&&port<=65535,"Local DevTools port required.");
  const tabs=await fetch("http://127.0.0.1:"+port+"/json/list",{signal:AbortSignal.timeout(5000)}).then(r=>r.json());
  const tab=tabs.find(t=>t.type==="page");
  assert(tab&&tab.webSocketDebuggerUrl,"Page target required.");
  const wsurl=new URL(tab.webSocketDebuggerUrl);
  assert(wsurl.hostname==="127.0.0.1" && Number(wsurl.port)===port,"DevTools must be loopback.");
  socket=new WebSocket(wsurl);
  await Promise.race([once(socket,"open"),delay(5000).then(()=>{throw new Error("DevTools open timeout.");})]);
  socket.addEventListener("message",event=>{
    const m=JSON.parse(String(event.data));
    if(m.id!==undefined){
      const p=pending.get(m.id);if(!p)return;
      pending.delete(m.id);clearTimeout(p.timer);
      if(m.error){
        const error=new Error("CDP request failed: "+p.method+" ("+m.error.code+")");
        error.cdpCode=m.error.code;
        error.expiredInterception=typeof m.error.message==="string" &&
          /^(Invalid InterceptionId\.?|Invalid requestId\.?|Invalid interception id\.?|Request with id .+ not found\.?|Request is not paused\.?)$/i.test(m.error.message);
        p.reject(error);
      }else p.resolve(m.result);
      return;
    }
    if(m.method==="Network.loadingFailed" || m.method==="Network.loadingFinished"){
      if(typeof m.params.requestId==="string")endedRequests.add(m.params.requestId);
    }
    if(m.method==="Fetch.requestPaused"){
      const p=m.params;
      let allowed=false;
      try{
        const u=new URL(p.request.url);
        allowed=u.origin===origin||["data:","blob:","about:"].includes(u.protocol);
      }catch{}
      if(allowed)requests++;
      const work=send(allowed?"Fetch.continueRequest":"Fetch.failRequest",
        allowed?{requestId:p.requestId}:{requestId:p.requestId,errorReason:"BlockedByClient"})
        .catch(async error=>{
          // A navigation may cancel an intercepted request before Chrome
          // receives our reply. Ignore only an explicitly expired interception
          // whose matching network request has already ended. Never allow
          // an external request or suppress an uncorrelated CDP failure.
          if(error.expiredInterception && typeof p.networkId==="string"){
            for(let i=0;i<10;i++){
              if(endedRequests.has(p.networkId))return;
              await delay(50);
            }
          }
          fatal=error;
        });
      interceptions.add(work);
      work.finally(()=>interceptions.delete(work));
    }
  });
  await send("Page.enable");
  await send("Runtime.enable");
  await send("Network.enable");
  await send("Fetch.enable",{patterns:[{urlPattern:"*",requestStage:"Request"}]});
  await send("Page.navigate",{url:origin+"/wp-login.php"});
  await waitFor("!!document.querySelector('#user_login') && !!document.querySelector('#user_pass')","login form");
  await evaluate("document.querySelector('#user_login').value='admin';document.querySelector('#user_pass').value='disposable-ci-password';document.querySelector('#loginform').submit();true");
  await waitFor("location.pathname.startsWith('/wp-admin') && !!document.querySelector('#wpadminbar')","authenticated WordPress admin");
  const editor=origin+"/wp-admin/post.php?post="+id+"&action=edit";
  const loaded="Number(window.wp?.data?.select('core/editor')?.getCurrentPostId?.())==="+id+" && (wp.data.select('core/block-editor')?.getBlocks?.()||[]).length>0";
  await send("Page.navigate",{url:editor});
  await waitFor(loaded,"Gutenberg block editor ready");
  assert(await evaluate("wp.data.select('core/block-editor').getBlocks().length===1 && wp.data.select('core/block-editor').getBlocks()[0].name==='core/paragraph' && wp.data.select('core/block-editor').getBlocks()[0].isValid!==false"),"Expected one valid original paragraph.");
  await evaluate("wp.data.dispatch('core/block-editor').insertBlock(wp.blocks.createBlock('core/paragraph',{content:'Browser saved fixture'}));true");
  await waitFor("wp.data.select('core/block-editor').getBlocks().length===2","editor inserted second block");
  await evaluate("(async()=>{await wp.data.dispatch('core/editor').savePost();return true;})()");
  await waitFor("!wp.data.select('core/editor').isSavingPost() && !wp.data.select('core/editor').isEditedPostDirty() && wp.data.select('core/editor').didPostSaveRequestSucceed()","native browser REST save");
  const oldTimeOrigin=await evaluate("performance.timeOrigin");
  const navigation=await send("Page.navigate",{url:editor});
  assert(!navigation.errorText,"Editor reload navigation failed.");
  await waitFor("performance.timeOrigin!=="+JSON.stringify(oldTimeOrigin)+" && ("+loaded+")","fresh browser editor readback");
  assert(await evaluate("(()=>{const b=wp.data.select('core/block-editor').getBlocks();return b.length===2 && b.every(x=>x.name==='core/paragraph'&&x.isValid!==false) && JSON.stringify(b[0].attributes).includes('Browser initial fixture') && JSON.stringify(b[1].attributes).includes('Browser saved fixture');})()"),"Browser refresh must retain exact two paragraphs.");
  await Promise.all([...interceptions]);
  if(fatal)throw fatal;
  assert(requests>5,"Expected actual browser network traffic.");
  console.log("REAL GUTENBERG BROWSER EDITOR SAVE AND RELOAD PASS");
}finally{
  if(socket&&socket.readyState===WebSocket.OPEN)socket.close();
  for(const p of pending.values()){clearTimeout(p.timer);p.reject(new Error("Driver closed."));}
  pending.clear();
  if(chrome.exitCode===null){
    chrome.kill("SIGTERM");
    await Promise.race([once(chrome,"exit"),delay(5000)]).catch(()=>{});
    if(chrome.exitCode===null)chrome.kill("SIGKILL");
  }
  // Chrome helper processes can finish writing profile files just after
  // the parent exits. Bounded retry still fails the job if cleanup fails.
  await rm(profile,{recursive:true,force:true,maxRetries:8,retryDelay:250});
}
