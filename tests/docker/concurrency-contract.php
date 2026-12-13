<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(1);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
$checks=[];$fail=[];
function expect($condition,string $name): bool {global $checks,$fail;if($condition){$checks[]=$name;return true;}$fail[]=$name;return false;}
function rpc(?string $key,string $method,array $params=[],?string $session=null,?string $origin=null): array {
  $payload=['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>(object)$params];
  $h=['Host: qa.invalid','Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-11-25'];
  if($key!==null)$h[]='Authorization: Bearer '.$key;
  if($session!==null)$h[]='Mcp-Session-Id: '.$session;
  if($origin!==null)$h[]='Origin: '.$origin;
  $hdr=[];$ch=curl_init('http://127.0.0.1/?rest_route=/cowboy-mcp/v1/endpoint');
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload),CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_HEADERFUNCTION=>function($c,$l)use(&$hdr){if(str_contains($l,':')){[$k,$v]=explode(':',$l,2);$hdr[strtolower(trim($k))]=trim($v);}return strlen($l);}]);
  $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$err=curl_error($ch);curl_close($ch);
  if($body===false)throw new RuntimeException('HTTP transport failed: '.$err);
  $json=json_decode($body,true);
  if(!is_array($json)){foreach(explode("\n",$body)as $line){if(str_starts_with($line,'data: ')){$json=json_decode(substr($line,6),true);if(is_array($json)&&isset($json['id']))break;}}}
  return ['http'=>$status,'json'=>$json,'session'=>$hdr['mcp-session-id']??null,'cache'=>$hdr['cache-control']??''];
}
function calltool(string $key,string $name,array $args=[],?string $session=null): array {
 $r=rpc($key,'tools/call',['name'=>$name,'arguments'=>(object)$args],$session);
 $result=$r['json']['result']??[];
 $data=json_decode($result['content'][0]['text']??'',true);
 return ['ok'=>$r['http']===200&&!isset($r['json']['error'])&&isset($r['json']['result'])&&empty($result['isError']),'data'=>is_array($data)?$data:[],'error'=>$r['json']['error']['message']??($result['isError']??false),'http'=>$r['http']];
}

if(getenv('WEBACTUEEL_DOCKER_QA')!=='1'||get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid')exit(3);
wp_set_current_user(1);
$full=Cowboy_MCP_Auth::generate_key('Docker concurrency QA');$key=$full['key'];
$dir=WP_CONTENT_DIR.'/themes/wa-qa-race-'.bin2hex(random_bytes(5));$rel='themes/'.basename($dir).'/style.css';$path=$dir.'/style.css';
function parallel_file_writes(string $key,string $rel,string $sha,string $a,string $b):array{
 $mh=curl_multi_init();$handles=[];
 foreach([$a,$b]as $text){
  $payload=['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>'wp_write_file','arguments'=>['path'=>$rel,'content'=>$text,'expected_sha256'=>$sha,'confirm'=>true]]];
  $ch=curl_init('http://127.0.0.1/?rest_route=/cowboy-mcp/v1/endpoint');
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload),CURLOPT_HTTPHEADER=>['Host: qa.invalid','Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-11-25','Authorization: Bearer '.$key],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20]);
  curl_multi_add_handle($mh,$ch);$handles[]=$ch;
 }
 do{$status=curl_multi_exec($mh,$running);if($status!==CURLM_OK)throw new RuntimeException('multi error');if($running&&curl_multi_select($mh,1.0)===-1)usleep(1000);}while($running);
 $out=[];
 foreach($handles as $ch){
  $raw=curl_multi_getcontent($ch);$json=json_decode($raw,true);
  if(!is_array($json)){foreach(explode("\n",$raw)as $line){if(str_starts_with($line,'data: ')){$json=json_decode(substr($line,6),true);if(is_array($json)&&isset($json['id']))break;}}}
  $r=$json['result']??[];
  $d=json_decode($r['content'][0]['text']??'',true);
  $out[]=['http'=>curl_getinfo($ch,CURLINFO_RESPONSE_CODE),'ok'=>curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200&&!isset($json['error'])&&isset($json['result'])&&empty($r['isError']),'change_id'=>(int)($d['change_id']??0),'verified'=>!empty($d['readback_verified']),'error'=>substr((string)($json['error']['message']??$d['message']??$d['error']??(!empty($r['isError'])?($r['content'][0]['text']??'error'):'')),0,180)];
  curl_multi_remove_handle($mh,$ch);curl_close($ch);
 }
 curl_multi_close($mh);return $out;
}
$times=[];$cases=[];
try{
 if(!mkdir($dir,0755))throw new RuntimeException('fixture directory failed');
 for($i=0;$i<24;$i++){
  $orig='/* original '.$i.' */';file_put_contents($path,$orig);clearstatcache(true,$path);$sha=hash_file('sha256',$path);
  $a='/* A '.$i.' */'.str_repeat(' ',200000);$b='/* B '.$i.' */'.str_repeat(' ',200000);
  $t=hrtime(true);$r=parallel_file_writes($key,$rel,$sha,$a,$b);$times[]=(hrtime(true)-$t)/1e6;
  $winners=array_keys(array_filter($r,fn($v)=>$v['ok']&&$v['verified']&&$v['change_id']>0));
  $wins=count($winners);
  clearstatcache(true,$path);$actual=hash_file('sha256',$path);
  $ok=$wins===1&&$actual===hash('sha256',[$a,$b][$winners[0]])&&
      !$r[1-$winners[0]]['ok']&&$r[1-$winners[0]]['change_id']===0;
  expect($ok,'parallel_write_'.$i);$cases[]=['round'=>$i,'wins'=>$wins,'ok'=>$ok,'responses'=>$r];
 }
 // Deterministic contention: CLI holds the exact DB lock while an independent HTTP worker writes.
 Cowboy_MCP_Tools::boot_domains();
 file_put_contents($path,'locked fixture');clearstatcache(true,$path);
 $lock=cowboy_mcp_webactueel_acquire_file_lock($rel);
 if(is_wp_error($lock))$fail[]='controller_lock_unavailable';
 else {
  try {
   $r=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'must not write','expected_sha256'=>hash_file('sha256',$path),'confirm'=>true]);
   expect(!$r['ok']&&file_get_contents($path)==='locked fixture','foreign_db_lock_blocks_write');
  } finally {cowboy_mcp_webactueel_release_file_lock($lock);}
 }
 // A third-party write must cause a journal conflict, not overwrite the newer file.
 file_put_contents($path,'original');clearstatcache(true,$path);
 $r=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'first change','expected_sha256'=>hash_file('sha256',$path),'confirm'=>true]);
 if($r['ok']&&($r['data']['change_id']??0)>0){
  $lock=cowboy_mcp_webactueel_acquire_file_lock($rel);
  if(is_wp_error($lock))$fail[]='controller_undo_lock_unavailable';
  else {
   try {
    $u=calltool($key,'wp_undo_change',['change_id'=>(int)$r['data']['change_id'],'confirm'=>true]);
    expect(!$u['ok']&&file_get_contents($path)==='first change','foreign_db_lock_blocks_undo');
   } finally {cowboy_mcp_webactueel_release_file_lock($lock);}
  }
  file_put_contents($path,'external later change');clearstatcache(true,$path);
  $u=calltool($key,'wp_undo_change',['change_id'=>(int)$r['data']['change_id'],'confirm'=>true]);
  expect(!$u['ok']&&file_get_contents($path)==='external later change','undo_conflict_preserves_later_edit');
 }else $fail[]='undo_conflict:write_dependency';
}finally{Cowboy_MCP_Auth::revoke_key($full['id']);if(is_file($path))unlink($path);if(is_dir($dir))rmdir($dir);}
sort($times);echo json_encode(['passed'=>count($checks),'failed'=>$fail,'rounds'=>$cases,'median_pair_ms'=>round($times[intdiv(count($times),2)],2),'max_pair_ms'=>round(max($times),2)],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
