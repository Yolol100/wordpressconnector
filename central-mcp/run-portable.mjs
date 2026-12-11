// Explicit read-only launch; no service installation, DNS, deployment,
// enrollment, credential import or write permission is performed here.
import {once} from 'node:events';
import {loadPrivateRuntime} from './src/portable-config.mjs';
import {createIntrospectionValidator} from './src/portable-introspection.mjs';
import {createPortableHttpsServer} from './src/portable-https.mjs';
import {createPortableResource} from './src/portable-resource.mjs';
import {createSqliteReadRegistry} from './src/sqlite-read-registry.mjs';
let runtime,server;
try{
  if(process.argv.length!==3||process.argv[2]!=='--listen')throw Error('Explicit listen required');
  runtime=loadPrivateRuntime(process.env.WPC_HUB_RUNTIME_DIR);
  const {config:c,db,key,cert,secret}=runtime;
  const validateToken=createIntrospectionValidator({issuer:c.issuer,endpoint:c.introspection_endpoint,resource:c.origin+'/mcp',tenantId:c.tenant_id,
    clientId:c.client_id,introspectionId:c.introspection_client_id,introspectionSecret:secret});
  const resource=createPortableResource({origin:c.origin,issuer:c.issuer,tenantId:c.tenant_id,registry:createSqliteReadRegistry(db),validateToken});
  server=createPortableHttpsServer({origin:c.origin,resource,key,cert});
  server.listen(c.port,c.bind_host);await once(server,'listening');
  console.log('Portable MCP read-only listener ready; site execution disabled.');
  const stop=()=>{server.close(()=>{db.close();process.exitCode=0;});server.closeAllConnections?.();};
  process.once('SIGINT',stop);process.once('SIGTERM',stop);
}catch{server?.close();runtime?.db.close();console.error('Portable MCP startup failed; verify private runtime configuration.');process.exitCode=1;}
