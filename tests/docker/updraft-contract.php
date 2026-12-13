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
function read_fixture_option($name){return get_option($name,false);}
$names=['updraft_backup_history','updraft_interval','updraft_retain','updraft_interval_database','updraft_retain_db'];
try{
 $plugin=get_plugin_data(WP_PLUGIN_DIR.'/updraftplus/updraftplus.php',false,false);
 check(($plugin['Version']??'')==='1.26.17'&&class_exists('UpdraftPlus')&&is_callable(['UpdraftPlus_Options','get_updraft_option']),'updraft_native_version_and_api');
 if(!is_callable(['UpdraftPlus_Options','get_updraft_option']))throw new RuntimeException('Provider option API unavailable');
 foreach($names as $name)$old[$name]=get_option($name,false);
 $g=Cowboy_MCP_Auth::generate_key('Disposable backup status QA',['mode'=>'read_only']);$key=$g['key'];$keyId=$g['id'];
 $r=toolcall($key,'wp_backup_get_inventory');check($r['ok']&&($r['data']['providers']['updraftplus']??false)===true,'updraft_inventory_http');
 // Only synthetic metadata, no actual archives or cloud credentials. Native
 // provider option reads and actual authenticated HTTP tool calls are tested.
 $now=time()-3600;
 update_option('updraft_backup_history',[
  $now=>['db'=>'PRIVATE_ARCHIVE.gz','themes'=>['PRIVATE_THEME.zip'],'nonce'=>'abcdef123456','label'=>'PRIVATE_LABEL','service'=>'SECRET_LOCATION'],
  $now+1=>['plugins'=>['PRIVATE_PLUGIN.zip'],'db'=>false]
 ],false);
 update_option('updraft_interval','manual',false);update_option('updraft_retain',3,false);
 update_option('updraft_interval_database','manual',false);update_option('updraft_retain_db',4,false);
 $before=[];foreach($names as $name)$before[$name]=read_fixture_option($name);
 check(is_array(UpdraftPlus_Options::get_updraft_option('updraft_backup_history',[]))&&count(UpdraftPlus_Options::get_updraft_option('updraft_backup_history',[]))===2,'native_provider_fixture_read');
 $r=toolcall($key,'wp_updraft_list_backups',['limit'=>1]);
 check($r['ok']&&($r['data']['total']??0)===2&&($r['data']['records'][0]['recorded_at']??0)===$now+1&&($r['data']['next_offset']??null)===1,'native_history_order_and_page');
 $r=toolcall($key,'wp_updraft_list_backups',['limit'=>1,'offset'=>1]);
 $e=$r['data']['records'][0]['entities_recorded']??[];
 check($r['ok']&&($e['db']??false)&&($e['themes']??false)&&!($e['uploads']??true),'native_history_components');
 check(($r['data']['verification']??null)==='history_metadata_only'&&!preg_match('/PRIVATE_|SECRET_LOCATION|abcdef123456/',json_encode($r)),'native_no_archive_or_nonce');
 check(!toolcall($key,'wp_updraft_list_backups',['limit'=>101])['ok'],'native_limit_denied');
 $r=toolcall($key,'wp_updraft_get_schedule');
 check($r['ok']&&($r['data']['files']['interval']??null)==='manual'&&($r['data']['files']['retention_count_configured']??null)===3&&($r['data']['database']['retention_count_configured']??null)===4,'native_schedule_read');
 $after=[];foreach($names as $name)$after[$name]=read_fixture_option($name);
 check($before===$after,'native_no_option_mutation');
} catch(Throwable $e){$fail[]='exception:'.get_class($e).':'.$e->getMessage();}
finally{
 if($keyId!==null)Cowboy_MCP_Auth::revoke_key($keyId);
 foreach($old as $name=>$value){if($value===false)delete_option($name);else update_option($name,$value,false);}
}
$restored=true;foreach($old as $name=>$value)if(get_option($name,false)!==$value)$restored=false;
check(count($old)===count($names)&&$restored,'updraft_fixture_cleanup');
echo json_encode(['suite'=>'native-updraft','checks_passed'=>count($pass),'passed'=>$pass,'failed'=>$fail,'actual_backup_restore'=>'NOT_RUN'],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
