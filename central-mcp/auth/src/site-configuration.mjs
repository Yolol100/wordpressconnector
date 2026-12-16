import {readProfile} from '../../src/native-read-profile.mjs';
// Browser entry point for the existing central read-only enrollment flow.
// Never accepts an arbitrary outbound origin, credential or permission.
import {CONFIGURATION_PATH} from '../../staging-config.mjs';
import {canonicalSiteOrigin} from '../../src/site-policy.mjs';

export {CONFIGURATION_PATH};
const LIMIT=1024;
const STYLE=':root{color-scheme:light; font-family:system-ui,sans-serif;color:#15243b;background:#f3f6fb}body{margin:0}main{box-sizing:border-box;max-width:40rem;margin:clamp(1rem,7vw,5rem) auto;padding:clamp(1.25rem,5vw,3rem);background:#fff;border:1px solid #d8e1ee;border-radius:1rem}h1{font-size:1.75rem;line-height:1.2}p,li{line-height:1.6}label{display:block;font-weight:600;margin-top:1.5rem}input,button{box-sizing:border-box;width:100%;font:inherit;padding:.8rem;margin:.6rem 0;border-radius:.45rem}input{border:1px solid #526582}button{border:1px solid #164cb0;background:#164cb0;color:white;font-weight:600;cursor:pointer}button:focus-visible,input:focus-visible{outline:3px solid #072b70;outline-offset:3px}.eyebrow{color:#285291;font-size:.85rem;font-weight:700;letter-spacing:.06em}.notice{padding:1rem;background:#eef3fb;border-radius:.5rem}small{color:#42556f}';
const b64=bytes=>btoa(String.fromCharCode(...bytes));

// Ignore only the known ChatGPT link marker on the public entry GETs.
// Never pass it into OAuth state, callbacks, token requests or form POSTs.
export function publicEntryQuery(url,expectsOrigin=false){
  if(url.search.length>512)return false;
  const q=url.searchParams;
  const names=[...q.keys()];
  if(names.some(k=>q.getAll(k).length!==1))return false;
  if(expectsOrigin&&!q.has('origin'))return false;
  return names.every(k=>(expectsOrigin&&k==='origin')||(k==='utm_source'&&q.get(k)==='chatgpt.com'));
}

export function configurationRequest(request,profile){
  const selected=readProfile(profile);
  const url=new URL(request.url);
  return url.origin===selected.issuer&&url.pathname===selected.configure&&
    (url.search===''||(request.method==='GET'&&publicEntryQuery(url)))&&!request.headers.has('authorization');
}

export async function configurationPage(status=200,profile){
  const selected=readProfile(profile);
  // Constant HTML only. No user input, environment secrets, tokens, state
  // or configured site URL are interpolated into the page.
  const ready=status===200;
  const digest=b64(new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(STYLE))));
  const h=new Headers({
    'content-type':'text/html; charset=utf-8','cache-control':'no-store',
    // HTML navigation POSTs under no-referrer send Origin: null. Preserve
    // the required same-origin CSRF check without disclosing cross-origin referrers.
    'referrer-policy':ready?'same-origin':'no-referrer','x-content-type-options':'nosniff','x-frame-options':'DENY',
    'content-security-policy':"default-src 'none'; style-src 'sha256-"+digest+
      "'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'",
    'permissions-policy':'camera=(), microphone=(), geolocation=()',
  });
  if(status===405)h.set('allow','GET, POST');
  const message=ready
    ? '<p>Verbind een vooraf goedgekeurde WordPress-website met de bestaande Webactueel WordPress Connector in ChatGPT. Dit hoeft slechts eenmaal per website, zolang de toestemming geldig blijft.</p>'+
      '<ol><li>Voer het exacte HTTPS-adres van je website in.</li><li>Log in met het toegestane GitHub-account.</li><li>Geef als WordPress-beheerder afzonderlijk toestemming.</li></ol>'+
      '<form method="post" action="'+selected.configure+'" accept-charset="UTF-8">'+
      '<label for="origin">WordPress-website</label>'+
      '<input id="origin" name="origin" type="url" inputmode="url" autocomplete="url" maxlength="253" placeholder="https://voorbeeld.nl" required aria-describedby="site-hint">'+
      '<small id="site-hint">Gebruik het goedgekeurde HTTPS-hoofdadres, zonder extra pad, query of afsluitende slash.</small>'+
      '<button type="submit">Website koppelen</button></form>'+
      '<p class="notice">Deze koppeling geeft uitsluitend leesrechten voor de website-identiteit en het overzicht van beschikbare WordPress-functies. Via deze koppeling kun je geen berichten, bestellingen of bestanden uitlezen of wijzigen en geen instellingen beheren. Sluit de pagina pas nadat WordPress de koppeling heeft bevestigd.</p>'
    : '<p class="notice" role="alert">De websitekoppeling is niet beschikbaar of de aanvraag is geweigerd. Er zijn geen nieuwe rechten verleend door deze pagina.</p>'+
      '<p>Controleer het goedgekeurde adres en neem zo nodig contact op met de beheerder. <a href="'+selected.configure+'">Probeer de websitekoppeling opnieuw</a>.</p>';
  return new Response('<!doctype html><html lang="nl"><head><meta charset="utf-8">'+
    '<meta name="viewport" content="width=device-width,initial-scale=1"><title>Webactueel | Website koppelen</title>'+
    '<style>'+STYLE+'</style></head><body><main><p class="eyebrow">WEB ACTUEEL · WORDPRESS CONNECTOR</p>'+
    '<h1>Website koppelen</h1>'+message+'</main></body></html>',{status,headers:h});
}

// Same-origin POST only. Body is actually bounded; no duplicate fields,
// alternative redirect URI, arbitrary URL or CSRF-prone form submission.
export async function readConfigurationOrigin(request,approvedOrigin,profile){
  const selected=readProfile(profile);
  if(!configurationRequest(request,selected.id)||request.method!=='POST'||
      request.headers.get('origin')!==selected.issuer||
      (request.headers.has('sec-fetch-site')&&request.headers.get('sec-fetch-site')!=='same-origin')||
      (request.headers.get('content-type')??'').split(';',1)[0].trim().toLowerCase()!=='application/x-www-form-urlencoded'||
      !request.body)throw Error('Invalid configuration request');
  const declared=request.headers.get('content-length');
  if(declared!==null&&(!/^[0-9]{1,4}$/.test(declared)||Number(declared)>LIMIT))
    throw Error('Invalid configuration length');
  const reader=request.body.getReader();
  const ctl=new AbortController();
  let timer;
  const abort=()=>{ctl.abort();void reader.cancel().catch(()=>{});};
  request.signal.addEventListener('abort',abort,{once:true});
  try{
    request.signal.throwIfAborted();
    timer=setTimeout(abort,3000);
    const decoder=new TextDecoder('utf-8',{fatal:true});
    let size=0,text='';
    while(true){
      const {done,value}=await reader.read();
      ctl.signal.throwIfAborted();
      if(done)break;
      size+=value.byteLength;
      if(size>LIMIT)throw Error('Configuration body too large');
      text+=decoder.decode(value,{stream:true});
    }
    text+=decoder.decode();
    if(declared!==null&&Number(declared)!==size)throw Error('Configuration length mismatch');
    const form=new URLSearchParams(text);
    const value=form.get('origin');
    if([...form.keys()].length!==1||!value||canonicalSiteOrigin(value)!==value||
       !(Array.isArray(approvedOrigin)?approvedOrigin.includes(value):value===approvedOrigin))throw Error('Unapproved configuration origin');
    return value;
  }finally{
    clearTimeout(timer);request.signal.removeEventListener('abort',abort);
    void reader.cancel().catch(()=>{});reader.releaseLock();
  }
}
