import {readProfile} from '../../src/native-read-profile.mjs';
// One-use browser state with atomic D1 consumption and separate AES-GCM key.
import {digestHex,HEX,fail} from '../../src/wordpress-oauth-contract.mjs';
const bytes=new TextEncoder(), decoder=new TextDecoder('utf-8',{fatal:true});
const hex=a=>Array.from(a,x=>x.toString(16).padStart(2,'0')).join('');
const unhex=s=>Uint8Array.from(s.match(/../g),x=>parseInt(x,16));
const b64=a=>btoa(String.fromCharCode(...a));
const decode=s=>Uint8Array.from(atob(s),x=>x.charCodeAt(0));
const phases=['central','wordpress'];
export async function createEnrollmentSessionStore({db,keyHex,now=Date.now,cryptoProvider=globalThis.crypto,profile}={}){
  const selected=readProfile(profile);
  if(!db||typeof db.prepare!=='function'||typeof keyHex!=='string'||!HEX.test(keyHex)||typeof now!=='function')fail();
  const key=await cryptoProvider.subtle.importKey('raw',unhex(keyHex),{name:'AES-GCM'},false,['encrypt','decrypt']);
  const version=selected.environment==='production'?'webactueel-production-enrollment-v1':selected.id==='managed-read'?'webactueel-managed-enrollment-v1':'webactueel-enrollment-v1';
  const aad=(state,browser,phase,expiry)=>bytes.encode(JSON.stringify([version,state,browser,phase,expiry]));
  async function hashes(state,browser,phase){
    if(typeof state!=='string'||!HEX.test(state)||typeof browser!=='string'||!HEX.test(browser)||!phases.includes(phase))fail();
    return [await digestHex(state,cryptoProvider),await digestHex(browser,cryptoProvider)];
  }
  async function read(state,browser,phase,consume){
      const [s,b]=await hashes(state,browser,phase);
      // One atomic delete; never get/delete across eventually consistent KV.
      const row=await db.prepare(consume?`DELETE FROM central_enrollment_sessions
        WHERE state_hash=? AND browser_hash=? AND phase=? AND expires_at>?
        RETURNING state_hash,browser_hash,phase,expires_at,iv,encrypted`:`SELECT state_hash,browser_hash,phase,expires_at,iv,encrypted FROM central_enrollment_sessions
        WHERE state_hash=? AND browser_hash=? AND phase=? AND expires_at>?`).bind(s,b,phase,now()).first();
      if(!row||row.state_hash!==s||row.browser_hash!==b||row.phase!==phase||!Number.isSafeInteger(row.expires_at)||
          row.expires_at<=now()||typeof row.iv!=='string'||!/^[a-f0-9]{24}$/.test(row.iv)||
          typeof row.encrypted!=='string'||row.encrypted.length>32768)fail();
      try{
        const plain=new Uint8Array(await cryptoProvider.subtle.decrypt({name:'AES-GCM',iv:unhex(row.iv),additionalData:aad(s,b,phase,row.expires_at)},key,decode(row.encrypted)));
        const value=JSON.parse(decoder.decode(plain));plain.fill(0);
        return value;
      }catch{fail();}
  }
  return Object.freeze({
    async put(state,browser,phase,expiry,value){
      const [s,b]=await hashes(state,browser,phase);
      if(!Number.isSafeInteger(expiry)||expiry<=now()||expiry>now()+600000)fail();
      const plain=bytes.encode(JSON.stringify(value));
      if(plain.byteLength>16384)fail();
      const iv=cryptoProvider.getRandomValues(new Uint8Array(12));
      const encrypted=new Uint8Array(await cryptoProvider.subtle.encrypt({name:'AES-GCM',iv,additionalData:aad(s,b,phase,expiry)},key,plain));
      plain.fill(0);
      // Bound active staging sessions; no unbounded abandoned-flow storage.
      await db.prepare('DELETE FROM central_enrollment_sessions WHERE expires_at<=?').bind(now()).run();
      const row=await db.prepare(`INSERT INTO central_enrollment_sessions(state_hash,browser_hash,phase,expires_at,iv,encrypted)
        SELECT ?,?,?,?,?,? WHERE (SELECT COUNT(*) FROM central_enrollment_sessions)<16
        RETURNING state_hash`).bind(s,b,phase,expiry,hex(iv),b64(encrypted)).first();
      if(row?.state_hash!==s)fail();
    },
    async take(state,browser,phase){return read(state,browser,phase,true);},
    async peekCentral(state,browser){return read(state,browser,'central',false);},
  });
}
