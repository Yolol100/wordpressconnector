// Operator entrypoint for an explicitly authorized loopback-only broker host.
// Obtain the dedicated secret from a private runtime secret provider.
import {createLocalVPCWordPressListener} from './src/private-vpc-wordpress-node.mjs';
import {readProfile} from './src/native-read-profile.mjs';

try{
  if(process.argv.length!==3||process.argv[2]!=='--listen')throw new Error();
  const origin=process.env.WPC_PRIVATE_EGRESS_ORIGIN,key=process.env.WPC_PRIVATE_EGRESS_KEY;
  const raw=process.env.WPC_PRIVATE_EGRESS_PORT??'8788';
  if(!/^[1-9][0-9]{3,4}$/.test(raw)||Number(raw)>65535)throw new Error();
  const server=await createLocalVPCWordPressListener({origin,originsJson:process.env.WPC_PRIVATE_EGRESS_ORIGINS,key,profile:readProfile(process.env.WPC_PRIVATE_EGRESS_PROFILE).id});
  server.once('error',()=>{console.error('Private WordPress egress could not start');process.exitCode=1;});
  server.listen(Number(raw),'127.0.0.1',()=>console.log('Private WordPress egress listening on loopback only'));
  for(const name of ['SIGINT','SIGTERM'])process.once(name,()=>server.close());
}catch{console.error('Private WordPress egress configuration unavailable');process.exitCode=1;}
