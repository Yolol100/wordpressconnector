// Explicit POSIX-only operator runtime. No automatic registry creation,
// migrations, secrets in arguments or unverified Windows ACL assumptions.
import {constants,openSync,closeSync,readSync,fstatSync,lstatSync,realpathSync,existsSync} from 'node:fs';
import {isAbsolute,join,resolve} from 'node:path';
import {isIP} from 'node:net';
import {DatabaseSync} from 'node:sqlite';
const fail=()=>new Error('Private hub runtime configuration unavailable');
const fields=['origin','issuer','introspection_endpoint','tenant_id','client_id','introspection_client_id','bind_host','port'];
function privateFile(path,maximum,prefix=0){
  const before=lstatSync(path);
  if(!before.isFile()||before.nlink!==1||(before.mode&0o077)!==0||before.uid!==process.geteuid()||before.size<=0||(!prefix&&before.size>maximum))throw fail();
  const fd=openSync(path,constants.O_RDONLY|constants.O_NOFOLLOW);
  try{
    const opened=fstatSync(fd);
    if(opened.dev!==before.dev||opened.ino!==before.ino||opened.size!==before.size||opened.mode!==before.mode||opened.nlink!==1||opened.uid!==before.uid)throw fail();
    const data=Buffer.alloc(prefix||opened.size);let position=0;
    while(position<data.length){const n=readSync(fd,data,position,data.length-position,position);if(!n)throw fail();position+=n;}
    const after=fstatSync(fd),current=lstatSync(path);
    if([after,current].some(x=>x.dev!==opened.dev||x.ino!==opened.ino||x.size!==opened.size||x.mode!==opened.mode||x.nlink!==1||x.uid!==opened.uid||x.mtimeMs!==opened.mtimeMs||x.ctimeMs!==opened.ctimeMs))throw fail();
    return data;
  }finally{closeSync(fd);}
}
const text=data=>new TextDecoder('utf-8',{fatal:true}).decode(data);
export function loadPrivateRuntime(directory){
  let db;
  try{
    if(process.platform==='win32'||typeof process.geteuid!=='function'||typeof directory!=='string'||!isAbsolute(directory)||resolve(directory)!==directory||realpathSync(directory)!==directory)throw fail();
    const root=lstatSync(directory);
    if(!root.isDirectory()||root.uid!==process.geteuid()||(root.mode&0o077)!==0)throw fail();
    const cfg=JSON.parse(text(privateFile(join(directory,'hub.json'),8192)));
    if(!cfg||Array.isArray(cfg)||Object.keys(cfg).length!==fields.length||!fields.every(k=>Object.hasOwn(cfg,k))||
      !fields.filter(k=>k!=='port').every(k=>typeof cfg[k]==='string'&&cfg[k].length>0&&cfg[k].length<=2048)||
      !Number.isSafeInteger(cfg.port)||cfg.port<1||cfg.port>65535||!isIP(cfg.bind_host)||['0.0.0.0','::'].includes(cfg.bind_host))throw fail();
    const key=privateFile(join(directory,'tls.key'),65536),cert=privateFile(join(directory,'tls.crt'),262144);
    const secret=text(privateFile(join(directory,'issuer.secret'),4096)).replace(/\r?\n$/,'');
    if(!/^[\x21-\x7e]{1,2048}$/.test(secret))throw fail();
    const path=join(directory,'registry.sqlite');
    // Require a checkpointed ordinary SQLite database (no WAL or hot journal
    // sidecars) before opening the resource connection. The directory must
    // remain under exclusive trusted operator control throughout its lifetime.
    const header=privateFile(path,0,100);
    if(header.subarray(0,16).toString('ascii')!=='SQLite format 3\0'||header[18]!==1||header[19]!==1||['-wal','-shm','-journal'].some(s=>existsSync(path+s)))throw fail();
    db=new DatabaseSync(path,{readOnly:true,enableForeignKeyConstraints:true});
    db.prepare('SELECT id,tenant_id,canonical_origin,label,status,origin_verified,revoked_at FROM central_sites LIMIT 0').all();
    db.prepare('SELECT site_id,tenant_id,subject,read_granted,revoked_at FROM central_site_grants LIMIT 0').all();
    db.prepare('SELECT provider,provider_subject,tenant_id,subject,status,approved_at,revoked_at FROM central_identity_links LIMIT 0').all();
    return {config:Object.freeze(cfg),db,key,cert,secret};
  }catch{db?.close();throw fail();}
}
