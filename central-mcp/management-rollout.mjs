import {readFile} from 'node:fs/promises';

// The caller supplies a pre-authorized D1 binding, never a database from request input.
export async function rolloutManagement({registry,release}){
 if(typeof registry?.batch!=='function'||typeof release!=='function')throw Error('Missing rollout binding');
 const statements=[];
 const expected=new Map();
 for(const name of ['read','write','execution']){
  const sql=await readFile(new URL('./schema-outbound-management-'+name+'.sql',import.meta.url),'utf8');
  for(const item of sql.split(/^-- @statement\s*$/m)){
   const query=item.replace(/^--.*$/gm,'').trim();
   const object=query.match(/^CREATE (?:UNIQUE )?(TABLE|INDEX|TRIGGER) IF NOT EXISTS (\w+)/);
   if(object)expected.set(object[2],query);
   else if(!/^DROP INDEX IF EXISTS outbound_management_execution_(open|unknown_write);$/.test(query))throw Error('Unexpected migration');
   statements.push(registry.prepare(query));
  }
 }
 const results=await registry.batch(statements);
 if(results.length!==statements.length||results.some(r=>r.success!==true))throw Error('Incomplete migration');
 const {results:rows}=await registry.prepare("SELECT name,sql FROM sqlite_schema WHERE name LIKE 'outbound_management_%'").all();
 const normalize=s=>s.replace(/IF NOT EXISTS /g,'').replace(/;$/,'').replace(/\s+/g,' ').trim();
 for(const [name,sql] of expected){
  if(normalize(rows.find(row=>row.name===name)?.sql??'')!==normalize(sql))throw Error('Schema mismatch: '+name);
 }
 return release({verifiedObjects:expected.size});
}
