// The existing isolated D1 registry is the single source of operator-pinned
// outbound origins and public keys. A pin alone never grants site access.
import {canonicalSiteOrigin,AccessDenied,isIdentifier} from './site-policy.mjs';
const fail=()=>{throw new AccessDenied('Outbound site configuration unavailable');};
export const outboundPublicKey=x=>typeof x==='string'&&/^[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]$/.test(x);
export function outboundOrigin(origin){
  if(canonicalSiteOrigin(origin)!==origin||!/\.[a-z]{2,63}$/.test(origin))fail();
  return origin;
}
export async function outboundSiteKey(db,tenant,origin,serverKey){
  outboundOrigin(origin);
  if(!isIdentifier(tenant)||!outboundPublicKey(serverKey)||typeof db?.prepare!=='function')fail();
  const pin=await db.prepare('SELECT public_key FROM outbound_site_pins WHERE tenant_id=? AND origin=? AND active=1')
    .bind(tenant,origin).first();
  if(!pin||!outboundPublicKey(pin.public_key)||pin.public_key===serverKey)fail();
  return pin.public_key;
}
