// Private adapter for SQLite-backed Cloudflare Durable Objects.
// Only exact existing vault statements are accepted. It does not create
// an owner grant, mint a token, expose an RPC or change any egress policy.
import {Buffer} from 'node:buffer';
import {VAULT_SQL} from './wordpress-vault.mjs';

const deny=()=>{throw Error('Private vault storage unavailable');};
function parameter(v){
  if(Buffer.isBuffer(v)||v instanceof Uint8Array){
    // DO SQLite binds ArrayBuffer rather than an arbitrary Node view.
    return Uint8Array.from(v).buffer;
  }
  if(typeof v==='string'||(typeof v==='number'&&Number.isSafeInteger(v)))return v;
  return deny();
}
function rows(storage,query,args){
  const cursor=storage.sql.exec(query,...args.map(parameter));
  const result=cursor.toArray();
  if(!Array.isArray(result)||result.length>1)deny();
  return result;
}
export function createDurableVaultDb(storage){
  if(typeof storage?.sql?.exec!=='function'||typeof storage.sync!=='function')deny();
  return Object.freeze({
    exec(sql){
      if(sql!==VAULT_SQL.schema)deny();
      storage.sql.exec(sql).toArray();
    },
    prepare(sql){
      if(sql===VAULT_SQL.read)return Object.freeze({get(...args){
        if(args.length!==1)deny();
        const r=rows(storage,sql,args)[0];
        if(!r)return undefined;
        for(const field of ['iv','encrypted','tag']){
          if(!(r[field] instanceof ArrayBuffer)&&!(r[field] instanceof Uint8Array))deny();
          r[field]=Buffer.from(new Uint8Array(r[field]));
        }
        return r;
      }});
      const n=sql===VAULT_SQL.insert?4:sql===VAULT_SQL.update?8:0;
      if(!n)deny();
      return Object.freeze({run(...args){
        if(args.length!==n)deny();
        // Billing rowsWritten includes index writes. RETURNING counts exact
        // matched table rows and preserves the original CAS semantics.
        const result=rows(storage,sql+' RETURNING site_id',args);
        const expected=sql===VAULT_SQL.insert?args[0]:args[5];
        if(result.length===1&&result[0].site_id!==expected)deny();
        return {changes:result.length};
      }});
    },
    async sync(){await storage.sync();},
  });
}
