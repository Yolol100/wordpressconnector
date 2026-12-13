'use strict';
const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const http = require('node:http');
const fs = require('node:fs');

const base = 'http://qa.invalid';
const callback = 'http://127.0.0.1:17891/callback';
const passed = [], failed = [];
let browser, context, page, server, stage = 'bootstrap';
function check(label, value) {
  stage = label;
  assert.ok(value);
  passed.push(label);
}
function local(url) {
  const u = new URL(url);
  assert.equal(u.origin, base);
  return u.href;
}
async function section(label, run) {
  stage = label;
  try { await run(); }
  catch(e) { failed.push({section:label, stage, error:e.name}); }
}
async function main() {
  const fixture = JSON.parse(fs.readFileSync(0,'utf8'));
  assert.ok(fixture.login && fixture.password && Number.isInteger(fixture.pageId));
  server = http.createServer((req,res) => {
    if (req.method !== 'GET' || new URL(req.url, callback).pathname !== '/callback') { res.writeHead(404); res.end(); return; }
    res.writeHead(200,{'content-type':'text/plain','cache-control':'no-store'});
    res.end('Disposable callback received');
  });
  await new Promise((resolve,reject)=>{server.once('error',reject);server.listen(17891,'127.0.0.1',resolve);});
  browser = await chromium.launch({headless:true});
  context = await browser.newContext({viewport:{width:1280,height:900},serviceWorkers:'block'});
  context.setDefaultTimeout(18000);
  context.setDefaultNavigationTimeout(25000);
  await context.route('**/*', async route=>{
    try {
      const u=new URL(route.request().url());
      if (u.origin===base || (u.origin==='http://127.0.0.1:17891'&&u.pathname==='/callback')) return route.continue();
    } catch {}
    return route.abort('blockedbyclient');
  });
  page=await context.newPage();
  const request=context.request;
  let client, token, session, resource;
  await section('browser_oauth', async()=>{
    stage='metadata';
    const pr=await request.get(base+'/.well-known/oauth-protected-resource');
    check('root_protected_resource',pr.ok());
    const protectedResource=await pr.json();resource=local(protectedResource.resource);
    const metadata=await request.get(base+'/.well-known/oauth-authorization-server');
    check('root_authorization_metadata',metadata.ok());
    const meta=await metadata.json();
    const register=local(meta.registration_endpoint), authorize=local(meta.authorization_endpoint), exchange=local(meta.token_endpoint);
    const registration=await request.post(register,{data:{client_name:'Disposable browser QA',redirect_uris:[callback]}});
    check('native_dynamic_registration',registration.status()===201);
    client=(await registration.json()).client_id;
    check('native_client_id',typeof client==='string'&&client.length>0);
    const grant=()=>{
      const verifier=crypto.randomBytes(32).toString('hex');
      const state=crypto.randomBytes(16).toString('hex');
      const u=new URL(authorize);
      for(const [k,v] of Object.entries({client_id:client,redirect_uri:callback,response_type:'code',state,code_challenge:crypto.createHash('sha256').update(verifier).digest('base64url'),code_challenge_method:'S256',scope:'mcp',resource}))u.searchParams.set(k,v);
      return {url:u.href,state,verifier};
    };
    let g=grant();
    stage='anonymous_authorization';
    await page.goto(g.url,{waitUntil:'domcontentloaded'});
    await page.locator('#user_login').waitFor({state:'visible'});
    check('authorization_requires_wordpress_login',new URL(page.url()).origin===base);
    await page.locator('#user_login').fill(fixture.login);
    await page.locator('#user_pass').fill(fixture.password);
    await page.locator('#wp-submit').click();
    const deny=page.locator('button[name=cowboy_mcp_oauth_deny]');
    await deny.waitFor({state:'visible'});
    check('real_browser_consent_visible',await page.locator('input[name=_wpnonce]').count()===1);
    const consent=await page.goto(g.url,{waitUntil:'domcontentloaded'});
    const headers=await consent.allHeaders();
    check('consent_clickjacking_headers',headers['x-frame-options']==='DENY'&&(headers['content-security-policy']||'').includes("frame-ancestors 'none'"));
    await Promise.all([page.waitForURL(callback+'?*'),deny.click()]);
    let reply=new URL(page.url());
    check('real_browser_deny_state',reply.searchParams.get('error')==='access_denied'&&reply.searchParams.get('state')===g.state&&!reply.searchParams.has('code'));
    g=grant();
    await page.goto(g.url,{waitUntil:'domcontentloaded'});
    await page.locator('input[name=cowboy_mcp_oauth_scope_mode][value=read_only]').check();
    await Promise.all([page.waitForURL(callback+'?*'),page.locator('button[name=cowboy_mcp_oauth_approve]').click()]);
    reply=new URL(page.url());
    const code=reply.searchParams.get('code');
    check('real_browser_approve_state',!!code&&reply.searchParams.get('state')===g.state&&!reply.searchParams.has('error'));
    const tokenResult=await request.post(exchange,{data:{grant_type:'authorization_code',client_id:client,redirect_uri:callback,code,code_verifier:g.verifier}});
    const tokens=await tokenResult.json();
    check('browser_pkce_exchange',tokenResult.ok()&&typeof tokens.access_token==='string'&&typeof tokens.refresh_token==='string'&&tokens.scope==='mcp'&&(tokenResult.headers()['cache-control']||'').includes('no-store'));
    token=tokens.access_token;
    let id=0;
    const rpc=async(method,params={})=>{
      const headers={Authorization:'Bearer '+token,Accept:'application/json, text/event-stream','MCP-Protocol-Version':'2025-11-25'};
      if(session)headers['Mcp-Session-Id']=session;
      const res=await request.post(resource,{headers,data:{jsonrpc:'2.0',id:++id,method,params}});
      const raw=await res.text();let data;
      try{data=JSON.parse(raw);}catch{for(const line of raw.split('\n'))if(line.startsWith('data: ')){try{const item=JSON.parse(line.slice(6));if(item.id===id){data=item;break;}}catch{}}}
      return {status:res.status(),data,session:res.headers()['mcp-session-id']};
    };
    let r=await rpc('initialize',{protocolVersion:'2025-11-25',capabilities:{},clientInfo:{name:'Disposable browser QA',version:'1'}});
    session=r.session;
    check('browser_grant_mcp_initialize',r.status===200&&!!r.data?.result&&!!session);
    r=await rpc('tools/list');
    check('browser_grant_mcp_gateway',r.status===200&&r.data?.result?.tools?.some(t=>t.name==='cowboy_run'));
    r=await rpc('tools/call',{name:'cowboy_run',arguments:{tool:'wp_get_post',arguments:{post_id:fixture.pageId}}});
    let data=JSON.parse(r.data?.result?.content?.[0]?.text||'{}');
    check('browser_grant_read',r.status===200&&!r.data?.result?.isError&&data.ID===fixture.pageId);
    r=await rpc('tools/call',{name:'cowboy_run',arguments:{tool:'wp_read_batch',arguments:{calls:[
      {name:'wp_get_post',arguments:{post_id:fixture.pageId}},
      {name:'wp_list_posts',arguments:{post_type:'page',search:'Disposable browser V4 page',per_page:5}}
    ]}}});
    data=JSON.parse(r.data?.result?.content?.[0]?.text||'{}');
    check('browser_grant_batch_read',r.status===200&&!r.data?.result?.isError&&data.all_succeeded===true&&data.results?.length===2&&data.results[0]?.data?.ID===fixture.pageId&&data.results[1]?.data?.posts?.some(p=>p.ID===fixture.pageId));
    check('browser_batch_projection_no_metadata',!Object.hasOwn(data.results[0].data,'meta')&&!Object.hasOwn(data.results[0].data,'author')&&!Object.hasOwn(data.results[0].data,'author_id'));
    r=await rpc('tools/call',{name:'cowboy_run',arguments:{tool:'wp_write_file',arguments:{path:'themes/wa-browser-denied.css',content:'/* disposable fixture */',confirm:true,dry_run:false}}});
    check('browser_readonly_write_refused',r.status!==200||!!r.data?.error||r.data?.result?.isError===true);
  });
  await section('wordpress_admin',async()=>{
    // Visit the normal activation landing first; its one-time redirect must not
    // silently replace the requested Settings tab. Never disable that behavior.
    const landing=base+'/wp-admin/options-general.php?page=cowboy-mcp';
    const settings=landing+'&tab=settings';
    const adminDiagnostic=async(label,response)=>{
      const u=new URL(page.url());
      const info=await page.evaluate(()=>({
        login:!!document.querySelector('#user_login'),
        wpAdmin:!!document.querySelector('#wpadminbar'),
        console:!!document.querySelector('.wrap.cmcp'),
        tabCount:document.querySelectorAll('.cmcp-tab').length,
        selected:[...document.querySelectorAll('.cmcp-tab[aria-current=page]')].map(x=>x.textContent.trim()),
        critical:/critical error/i.test(document.body?.innerText||''),
        denied:/not allowed to access this page/i.test(document.body?.innerText||''),
        ready:document.readyState
      }));
      console.log('BROWSER_ADMIN_DIAGNOSTIC '+JSON.stringify({label,status:response?.status()??null,local:u.origin===base,path:u.origin===base?u.pathname:'nonlocal',tab:u.searchParams.get('tab')==='settings'?'settings':'other',providerOnboarding:u.searchParams.get('page')==='elementor-app'&&u.hash.includes('onboarding'),...info}));
      return info;
    };
    stage='admin_landing_navigation';
    let response=await page.goto(landing,{waitUntil:'domcontentloaded'});
    let info=await adminDiagnostic('landing',response);
    if(info.login){
      stage='admin_login';
      await page.locator('#user_login').fill(fixture.login);
      await page.locator('#user_pass').fill(fixture.password);
      await Promise.all([page.waitForURL(u=>u.origin===base&&u.pathname.startsWith('/wp-admin/')),page.locator('#wp-submit').click()]);
      response=await page.goto(landing,{waitUntil:'domcontentloaded'});
      info=await adminDiagnostic('landing_after_login',response);
    }
    check('native_admin_landing_http',response?.ok()&&info.wpAdmin&&!info.critical&&!info.denied);
    stage='admin_landing_console';
    await page.locator('.wrap.cmcp .cmcp-tabs').waitFor({state:'visible'});
    check('native_admin_connections_visible',await page.locator('.cmcp-tab[aria-current=page]').innerText()==='Connections');
    stage='settings_navigation';
    await Promise.all([page.waitForURL(u=>u.origin===base&&u.searchParams.get('tab')==='settings'),page.locator('.cmcp .cmcp-tab').filter({hasText:'Settings'}).click()]);
    info=await adminDiagnostic('settings_after_click',null);
    stage='settings_render';
    await page.locator('.cmcp-settings-form').waitFor({state:'visible'});
    check('native_admin_settings_visible',(await page.locator('.cmcp-tab[aria-current=page]').innerText()).trim()==='Settings');
    check('native_admin_safe_defaults',await page.locator('#cmcp-safe-mode').isChecked()&&!(await page.locator('#cmcp-power-mode').isChecked())&&await page.locator('#cmcp-rate-limit').inputValue()==='120');
    stage='connections_navigation';
    await page.locator('.cmcp .cmcp-tab').filter({hasText:'Connections'}).click();
    await page.locator('.cmcp-tab[aria-current=page]').filter({hasText:'Connections'}).waitFor({state:'visible'});
    check('native_admin_connections_tab',(await page.locator('.cmcp-tab[aria-current=page]').innerText()).trim()==='Connections');
  });
  await section('elementor_frontend_browser',async()=>{
    stage='frontend';
    const r=await page.goto(base+'/?page_id='+fixture.pageId,{waitUntil:'domcontentloaded'});
    check('native_page_http',r.ok());
    await page.getByRole('heading',{name:'WABrowserAtomic',exact:true}).waitFor({state:'visible'});
    check('atomic_heading_visible_desktop',true);
    await page.setViewportSize({width:390,height:844});
    check('atomic_heading_visible_mobile',await page.getByRole('heading',{name:'WABrowserAtomic',exact:true}).isVisible());
  });
  await section('elementor_editor_browser',async()=>{
    await page.setViewportSize({width:1280,height:900});
    stage='editor';
    await page.goto(base+'/wp-admin/post.php?post='+fixture.pageId+'&action=elementor',{waitUntil:'domcontentloaded'});
    const preview=page.frameLocator('#elementor-preview-iframe');
    await preview.getByRole('heading',{name:'WABrowserAtomic',exact:true}).waitFor({state:'visible',timeout:30000});
    check('native_elementor_editor_preview_atomic_heading',true);
  });
  console.log('BROWSER_QA_RESULT '+JSON.stringify({browser:browser.version(),passed,failed,external_chatgpt_consent:'NOT_RUN',elementor_editor_mutation:'NOT_RUN',scope:'disposable local site only'}));
  if(failed.length)process.exitCode=1;
}
main().catch(e=>{console.error('BROWSER_QA_FAILURE '+JSON.stringify({stage,error:e.name}));process.exitCode=1;}).finally(async()=>{
  if(context)await context.close().catch(()=>{});
  if(browser)await browser.close().catch(()=>{});
  if(server)await new Promise(resolve=>server.close(resolve));
});
