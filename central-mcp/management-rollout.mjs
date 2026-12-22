import {readFile} from 'node:fs/promises';

const UUID=/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
const normalize=sql=>sql.replace(/IF NOT EXISTS /g,'').replace(/;$/,'').replace(/\s+/g,' ').trim();
const prerequisites=new Map([
 ['central_sites','table'],['central_site_grants','table'],['central_identity_links','table'],
 ['outbound_read_bindings','table'],['outbound_current_bindings','view'],
]);

// The trusted release runner resolves this identity from the actual provider
// binding, never from request input or from a site claiming a registry ID.
export async function rolloutManagement({registry,expectedRegistryId,readRegistryIdentity,release}){
 if(typeof registry?.batch!=='function'||typeof registry.prepare!=='function'||
    typeof release!=='function'||typeof readRegistryIdentity!=='function'||
    typeof expectedRegistryId!=='string'||!UUID.test(expectedRegistryId))throw Error('Missing rollout binding or registry identity');
 if(await readRegistryIdentity(registry)!==expectedRegistryId)throw Error('Rollout registry identity mismatch');
 const {results:base}=await registry.prepare("SELECT name,type,sql FROM sqlite_schema WHERE name IN ('central_sites','central_site_grants','central_identity_links','outbound_read_bindings','outbound_current_bindings')").all();
 // Compare the relevant CREATE definitions with the repository baseline.
 // The BASE schemas are not installed here: a blank or mismatched registry is refused.
 const sqlBase=await readFile(new URL('./schema.sql',import.meta.url),'utf8');
 const sqlRead=await readFile(new URL('./schema-outbound-read.sql',import.meta.url),'utf8');
 for(const [name,type] of prerequisites){
  const source=name.startsWith('central_')?sqlBase:sqlRead;
  const ddl=source.match(new RegExp('^CREATE '+type.toUpperCase()+' IF NOT EXISTS '+name+'\\b[^;]+','m'))?.[0];
  const deployed=base.find(row=>row.name===name&&row.type===type)?.sql;
  if(!ddl||typeof deployed!=='string'||normalize(deployed)!==normalize(ddl))throw Error('Base schema mismatch: '+name);
 }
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
 for(const [name,sql] of expected){
  if(normalize(rows.find(row=>row.name===name)?.sql??'')!==normalize(sql))throw Error('Schema mismatch: '+name);
 }
 return release({verifiedObjects:expected.size});
}
