// Isolated private-directory and existing database fixture. POSIX only.
import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtempSync,writeFileSync,chmodSync,readFileSync,rmSync,linkSync,symlinkSync,unlinkSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {DatabaseSync} from 'node:sqlite';
import {loadPrivateRuntime} from './src/portable-config.mjs';
const dir=mkdtempSync(join(tmpdir(),'wpc-private-config-'));
const file=name=>join(dir,name);
const config={origin:'https://hub.example.com',issuer:'https://issuer.example.com',introspection_endpoint:'https://issuer.example.com/oauth/introspect',tenant_id:'fixture-tenant',client_id:'fixture-mcp-client',introspection_client_id:'fixture-resource',bind_host:'127.0.0.1',port:8443};
function write(name,content){writeFileSync(file(name),content,{mode:0o600});chmodSync(file(name),0o600);}
write('hub.json',JSON.stringify(config));write('tls.key','synthetic key placeholder');write('tls.crt','synthetic certificate placeholder');write('issuer.secret','synthetic-private-secret\n');
const database=file('registry.sqlite');
const db=new DatabaseSync(database);db.exec('CREATE TABLE central_sites(id,tenant_id,canonical_origin,label,status,origin_verified,revoked_at);CREATE TABLE central_site_grants(site_id,tenant_id,subject,read_granted,revoked_at);CREATE TABLE central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at,revoked_at);');db.close();chmodSync(database,0o600);
const initial=readFileSync(database);
test('only explicit existing private registry is opened read-only',()=>{
 const runtime=loadPrivateRuntime(dir);assert.deepEqual(runtime.config,config);assert.equal(runtime.secret,'synthetic-private-secret');assert.throws(()=>runtime.db.exec('DELETE FROM central_sites'));runtime.db.close();assert.deepEqual(readFileSync(database),initial);
});
test('unsafe permissions, symlinks, hardlinks, wildcard bind, missing configuration and sidecars fail closed',()=>{
 chmodSync(dir,0o755);assert.throws(()=>loadPrivateRuntime(dir));chmodSync(dir,0o700);
 chmodSync(file('issuer.secret'),0o644);assert.throws(()=>loadPrivateRuntime(dir));chmodSync(file('issuer.secret'),0o600);
 linkSync(file('issuer.secret'),file('extra-link'));assert.throws(()=>loadPrivateRuntime(dir));unlinkSync(file('extra-link'));
 write('other-secret','synthetic-private-secret');unlinkSync(file('issuer.secret'));symlinkSync(file('other-secret'),file('issuer.secret'));assert.throws(()=>loadPrivateRuntime(dir));unlinkSync(file('issuer.secret'));write('issuer.secret','synthetic-private-secret');
 write('hub.json',JSON.stringify({...config,bind_host:'0.0.0.0'}));assert.throws(()=>loadPrivateRuntime(dir));write('hub.json',JSON.stringify(config));
 write('registry.sqlite-wal','fixture');assert.throws(()=>loadPrivateRuntime(dir));unlinkSync(file('registry.sqlite-wal'));
 assert.throws(()=>loadPrivateRuntime(file('missing')));assert.deepEqual(readFileSync(database),initial);
});
test.after(()=>rmSync(dir,{recursive:true,force:true}));
