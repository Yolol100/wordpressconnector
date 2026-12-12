// Private, operator-managed staging origin policy. Never infer approval from
// a caller-selected URL. Legacy single-origin and production profiles are unchanged.
import {canonicalSiteOrigin,AccessDenied} from './site-policy.mjs';
const fail=()=>{throw new AccessDenied('Unapproved site origin');};
export function approvedOrigins(single,multiple,production=false){
  if(multiple===undefined){
    if(canonicalSiteOrigin(single)!==single)fail();
    return Object.freeze([single]);
  }
  if(production||single!==undefined||typeof multiple!=='string'||multiple.length>65536)fail();
  let values;try{values=JSON.parse(multiple);}catch{fail();}
  if(!Array.isArray(values)||values.length<2||values.length>512||
      new Set(values).size!==values.length||
      values.some(value=>canonicalSiteOrigin(value)!==value))fail();
  return Object.freeze(values.slice());
}
export function approvedOrigin(value,origins){
  if(typeof value!=='string'||!origins.includes(value))fail();
  return value;
}
