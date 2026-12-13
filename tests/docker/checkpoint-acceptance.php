<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(1);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid'||is_multisite())exit(3);
wp_set_current_user(1);
require_once ABSPATH.'wp-admin/includes/plugin.php';
$pass=[];$fail=[];$keyId=null;$old=[];
function check($v,string $n):void{global $pass,$fail;if($v)$pass[]=$n;else $fail[]=$n;}
function toolcall(string $key,string $name,array $args=[]):array {
 $ch=curl_init('http://127.0.0.1/?rest_route=/cowboy-mcp/v1/endpoint');
 curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>(object)$args]],JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Host: qa.invalid','Content-Type: application/json','Accept: application/json, text/event-stream','Authorization: Bearer '.$key,'MCP-Protocol-Version: 2025-11-25'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15]);
 $raw=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 $j=is_string($raw)?json_decode($raw,true):null;
 if(!is_array($j)&&is_string($raw))foreach(explode("\n",$raw)as $line){if(str_starts_with($line,'data: ')){$j=json_decode(substr($line,6),true);if(is_array($j)&&isset($j['id']))break;}}
 $r=$j['result']??[];$data=json_decode($r['content'][0]['text']??'',true);
 return ['ok'=>$http===200&&isset($j['result'])&&empty($r['isError']),'data'=>is_array($data)?$data:[]];
}

global $wpdb;
$fixture=0;$created=[];$originalBytes=null;$path=null;$keyIds=[];$oldSettings=get_option('cowboy_mcp_settings',[]);
$baseline=array_map('intval',array_column(Cowboy_MCP_Checkpoint::list_all(),'id'));
function fresh_key(string $label,array $scope=[]):array{
 global $keyIds;
 $k=Cowboy_MCP_Auth::generate_key($label,$scope);
 $keyIds[]=$k['id'];return $k;
}
function fresh_content(int $id):?string{clean_post_cache($id);$p=get_post($id);return $p?$p->post_content:null;}
function fail_if($condition,string $message):void{if($condition)throw new RuntimeException($message);}
try {
 // This is the only site where the test may restore a database. No user data.
 fail_if(!defined('DB_NAME')||DB_NAME!=='waqa','Wrong isolated database');
 fail_if($baseline!==[],'Expected no checkpoints before this test');
 $owner=fresh_key('Disposable checkpoint owner');$ro=fresh_key('Disposable checkpoint reader',['mode'=>'read_only']);
 $oldKey=fresh_key('Disposable pre-checkpoint key',['mode'=>'read_only']);
 $initial='WAQA_ORIGINAL_MARKER_'.bin2hex(random_bytes(8));
 $changed='WAQA_CHANGED_MARKER_'.bin2hex(random_bytes(8));
 $fixture=wp_insert_post(['post_type'=>'page','post_status'=>'draft','post_title'=>'Disposable checkpoint test','post_content'=>$initial."\n100% exact \"quoted\" UTF-8 \xE2\x82\xAC"],true);
 fail_if(is_wp_error($fixture)||!$fixture,'Cannot create checkpoint fixture');
 $initialContent=fresh_content($fixture);
 update_post_meta($fixture,'wa_qa_checkpoint',['phase'=>'original','special'=>'100%']);
 $r=toolcall($ro['key'],'wp_create_checkpoint',['label'=>'Should be refused','confirm'=>true,'dry_run'=>false]);
 check(!$r['ok']&&Cowboy_MCP_Checkpoint::list_all()===[],'checkpoint_readonly_creation_denied');
 $r=toolcall($owner['key'],'wp_create_checkpoint',['label'=>'Disposable workflow checkpoint','confirm'=>true,'dry_run'=>false]);
 $id=(int)($r['data']['checkpoint_id']??0);
 check($r['ok']&&$id>0&&(int)($r['data']['size_bytes']??0)>0&&(int)($r['data']['tables_count']??0)>0,'checkpoint_native_create');
 fail_if(!$r['ok']||!$id,'Native checkpoint creation failed');
 $created[]=$id;
 $record=Cowboy_MCP_Checkpoint::get($id);$dir=Cowboy_MCP_Checkpoint::dir();
 fail_if(!is_array($record)||is_wp_error($dir)||!preg_match('/^checkpoint-[a-z0-9-]+\.sql\.gz$/D',$record['file']??''),'Invalid checkpoint metadata');
 $path=$dir.'/'.$record['file'];$real=realpath($path);$base=realpath($dir);
 fail_if(!$base||!$real||!str_starts_with($real,$base.'/')||is_link($path)||!is_file($path)||filesize($path)>32*1024*1024,'Invalid checkpoint path or size');
 $originalBytes=file_get_contents($path);
 fail_if(!is_string($originalBytes)||$originalBytes==='','Checkpoint file unreadable');
 $manifest=json_decode((string)$record['checksums'],true);
 check(is_array($manifest)&&count($manifest)===(int)$record['tables_count']&&isset($manifest[$wpdb->posts],$manifest[$wpdb->options],$manifest[$wpdb->postmeta]),'checkpoint_native_manifest');
 $r=toolcall($ro['key'],'wp_list_checkpoints');
 $list=$r['data']['checkpoints']??[];
 check($r['ok']&&count($list)===1&&($list[0]['verifiable']??false)===true&&!isset($list[0]['file'],$list[0]['checksums']),'checkpoint_list_no_storage_path');
 // Verify the exact archived resource is not downloadable over the local site.
 $url=wp_upload_dir()['baseurl'].'/cowboy-mcp/checkpoints/'.$record['file'];
 $local=wp_parse_url($url,PHP_URL_PATH);
 fail_if(!is_string($local)||!str_starts_with($local,'/wp-content/uploads/cowboy-mcp/checkpoints/'),'Unexpected test archive URL');
 $ch=curl_init('http://127.0.0.1'.$local);
 curl_setopt_array($ch,[CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Host: qa.invalid'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>10]);
 curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 check(in_array($status,[403,404],true),'checkpoint_archive_web_denied');
 // Mutate through native APIs only after the first backup is complete.
 wp_update_post(['ID'=>$fixture,'post_content'=>$changed],true);
 update_post_meta($fixture,'wa_qa_checkpoint',['phase'=>'changed']);
 Cowboy_MCP_Auth::revoke_key($oldKey['id']);
 $newKey=fresh_key('Disposable post-checkpoint key',['mode'=>'read_only']);
 $settings=get_option('cowboy_mcp_settings',[]);$settings['checkpoint_max']=7;update_option('cowboy_mcp_settings',$settings);
 $r=toolcall($ro['key'],'wp_restore_checkpoint',['checkpoint_id'=>$id,'confirm'=>true,'dry_run'=>false]);
 check(!$r['ok']&&fresh_content($fixture)===$changed,'checkpoint_readonly_restore_denied');
 $r=toolcall($owner['key'],'wp_restore_checkpoint',['checkpoint_id'=>$id,'dry_run'=>false]);
 check(!$r['ok']&&fresh_content($fixture)===$changed,'checkpoint_restore_requires_confirmation');
 // Alter one synthetic data value inside the known backup, leaving its manifest untouched.
 // Same table count and syntactically valid SQL; content integrity must refuse the swap.
 $sql=gzdecode($originalBytes,128*1024*1024);
 fail_if(!is_string($sql)||substr_count($sql,$initial)!==1,'Cannot identify exact synthetic dump marker');
 $corrupt=str_replace($initial,'WAQA_CORRUPTED_MARKER',$sql);
 $compressed=gzencode($corrupt,6);
 fail_if(!is_string($compressed)||file_put_contents($path,$compressed,LOCK_EX)!==strlen($compressed),'Cannot prepare test corruption');
 try{
  $r=toolcall($owner['key'],'wp_restore_checkpoint',['checkpoint_id'=>$id,'confirm'=>true,'dry_run'=>false]);
  check(!$r['ok']&&fresh_content($fixture)===$changed&&get_post_meta($fixture,'wa_qa_checkpoint',true)===['phase'=>'changed'],'checkpoint_corrupt_content_refused');
 }finally{
  fail_if(file_put_contents($path,$originalBytes,LOCK_EX)!==strlen($originalBytes),'Cannot restore original test archive');
 }
 check(hash_file('sha256',$path)===hash('sha256',$originalBytes),'checkpoint_original_archive_reinstated');
 $r=toolcall($owner['key'],'wp_restore_checkpoint',['checkpoint_id'=>$id,'confirm'=>true,'dry_run'=>false]);
 $pre=(int)($r['data']['pre_restore_checkpoint_id']??0);
 if($pre>0)$created[]=$pre;
 $ok=$r['ok']&&($r['data']['restored']??false)===true&&($r['data']['verification']['method']??'')==='content'&&$pre>0;
 check($ok,'checkpoint_content_verified_restore');
 fail_if(!$ok,'Checkpoint restore did not complete');
 check(fresh_content($fixture)===$initialContent&&get_post_meta($fixture,'wa_qa_checkpoint',true)===['phase'=>'original','special'=>'100%'],'checkpoint_database_content_restored');
 wp_cache_delete('alloptions','options');wp_cache_delete('cowboy_mcp_settings','options');
 check((int)(get_option('cowboy_mcp_settings',[])['checkpoint_max']??0)===7,'checkpoint_live_settings_preserved');
 check(toolcall($newKey['key'],'wp_list_checkpoints')['ok']&&!toolcall($oldKey['key'],'wp_list_checkpoints')['ok'],'checkpoint_live_key_not_resurrected');
 $r=toolcall($owner['key'],'wp_restore_checkpoint',['checkpoint_id'=>$pre,'confirm'=>true,'dry_run'=>false]);
 $second=(int)($r['data']['pre_restore_checkpoint_id']??0);if($second>0)$created[]=$second;
 check($r['ok']&&($r['data']['verification']['method']??'')==='content'&&fresh_content($fixture)===$changed&&get_post_meta($fixture,'wa_qa_checkpoint',true)===['phase'=>'changed'],'checkpoint_pre_restore_reversal');
 // No temporary/old tables may survive either failed or successful imports.
 $tables=$wpdb->get_col('SHOW TABLES');
 check(is_array($tables)&&!array_filter($tables,static fn($t)=>str_starts_with($t,Cowboy_MCP_Checkpoint::TEMP_PREFIX)||str_starts_with($t,Cowboy_MCP_Checkpoint::OLD_PREFIX)),'checkpoint_no_temporary_tables');
} catch(Throwable $e){$fail[]='exception:'.get_class($e).':'.$e->getMessage();}
finally {
 // Restore original bytes before any cleanup even after an interrupted assertion.
 if(is_string($originalBytes)&&is_string($path)&&is_file($path)&&!is_link($path))file_put_contents($path,$originalBytes,LOCK_EX);
 // All new records belong to this guarded, initially empty disposable site.
 foreach(Cowboy_MCP_Checkpoint::list_all()as $cp){$id=(int)$cp['id'];if(!in_array($id,$baseline,true))Cowboy_MCP_Checkpoint::delete($id);}
 foreach($keyIds as $kid)Cowboy_MCP_Auth::revoke_key($kid);
 if(is_int($fixture)&&$fixture>0)wp_delete_post($fixture,true);
 if(is_array($oldSettings))update_option('cowboy_mcp_settings',$oldSettings);
}
check(Cowboy_MCP_Checkpoint::list_all()===[]&&(!is_int($fixture)||$fixture===0||get_post($fixture)===null)&&($path===null||!file_exists($path)),'checkpoint_fixture_cleanup');
echo json_encode(['suite'=>'native-checkpoint-acceptance','checks_passed'=>count($pass),'passed'=>$pass,'failed'=>$fail,'provider_updraft_restore'=>'NOT_RUN','full_site_file_restore'=>'NOT_RUN'],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
