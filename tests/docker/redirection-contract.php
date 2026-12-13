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

$ids=[];$groupId=null;$before=null;
try{
 check(defined('REDIRECTION_VERSION')&&REDIRECTION_VERSION==='5.10.1'&&class_exists('Red_Item')&&class_exists('Red_Group'),'redirection_native_version');
 require_once ABSPATH.'wp-admin/includes/upgrade.php';
 // Use the official provider installer on the guarded disposable WordPress.
 $installer=\Redirection\Database\Database::get_latest_database();
 $installed=$installer->install();
 if(is_wp_error($installed)||$installed!==true)throw new RuntimeException('Provider schema installation failed');
 check($installer->get_missing_tables()===[],'native_provider_schema');
 $group=Red_Group::create('PRIVATE_GROUP_QA',1,true);
 if(!$group instanceof Red_Group)throw new RuntimeException('Native group fixture failed');
 $groupId=(int)$group->get_id();
 foreach([
  ['url'=>'/wa-redirection-qa-old/','action_code'=>301,'regex'=>false,'enabled'=>true],
  ['url'=>'/wa-redirection-qa-other/','action_code'=>302,'regex'=>false,'enabled'=>false],
  ['url'=>'^/wa-redirection-qa-pattern/(.*)$','action_code'=>307,'regex'=>true,'enabled'=>true],
 ]as $data){
  $item=Red_Item::create($data+['action_data'=>['url'=>'/PRIVATE_TARGET_QA/'],'action_type'=>'url','match_type'=>'url','group_id'=>$groupId,'title'=>'PRIVATE_TITLE_QA']);
  if(!$item instanceof Red_Item)throw new RuntimeException('Native redirect fixture failed');
  $ids[]=(int)$item->get_id();
 }
 sort($ids);
 check(count($ids)===3&&count(array_unique($ids))===3,'native_provider_created_three_rules');
 global $wpdb;
 $snapshot=static function()use($wpdb,$groupId){
  return [
   $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE group_id=%d ORDER BY id",$wpdb->prefix.'redirection_items',$groupId),ARRAY_A),
   $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$wpdb->prefix.'redirection_groups',$groupId),ARRAY_A)
  ];
 };
 $before=$snapshot();
 $g=Cowboy_MCP_Auth::generate_key('Disposable Redirection QA',['mode'=>'read_only']);$key=$g['key'];$keyId=$g['id'];
 $r=toolcall($key,'wp_redirection_list_groups',['after_id'=>$groupId-1,'limit'=>1]);
 check($r['ok']&&($r['data']['records'][0]['id']??0)===$groupId&&($r['data']['records'][0]['module_id']??0)===1&&!str_contains(json_encode($r),'PRIVATE_GROUP'),'native_groups_http');
 $r=toolcall($key,'wp_redirection_list_rules',['group_id'=>$groupId,'limit'=>1]);
 check($r['ok']&&($r['data']['records'][0]['id']??0)===$ids[0]&&($r['data']['next_after_id']??0)===$ids[0],'native_first_page');
 $r=toolcall($key,'wp_redirection_list_rules',['group_id'=>$groupId,'after_id'=>$ids[0],'limit'=>2]);
 $rows=$r['data']['records']??[];
 check($r['ok']&&array_column($rows,'id')===array_slice($ids,1)&&($r['data']['next_after_id']??null)===null,'native_next_page');
 check(($rows[0]['status']??'')==='disabled'&&($rows[0]['http_code']??0)===302&&($rows[1]['regex']??false)&&($rows[1]['http_code']??0)===307,'native_disabled_regex_codes');
 $r=toolcall($key,'wp_redirection_list_rules',['source_path'=>'/wa-redirection-qa-old/','group_id'=>$groupId]);
 check($r['ok']&&array_column($r['data']['records']??[],'id')===[$ids[0]],'native_exact_source');
 check(!preg_match('/PRIVATE_|wa-redirection-qa-old/',json_encode($r)),'native_no_urls_labels');
 $r=toolcall($key,'wp_redirection_list_rules',['source_path'=>'/WA-REDIRECTION-QA-OLD/','group_id'=>$groupId]);
 check($r['ok']&&($r['data']['count']??-1)===0,'native_case_sensitive_exact');
 check(!toolcall($key,'wp_redirection_list_rules',['source_path'=>'/x?secret=hidden'])['ok'],'native_unsafe_input_refused');
 // Exercise provider permission denial using a scoped filter in this CLI process.
 Cowboy_MCP_Tools::boot_domains();
 $deny=static function($cap,$name){return $name==='redirection_cap_redirect_manage'?'do_not_allow':$cap;};
 add_filter('redirection_capability_check',$deny,10,2);
 try{check(is_wp_error(cowboy_mcp_redirection_read([],false)),'native_provider_permission_denied');}
 finally{remove_filter('redirection_capability_check',$deny,10);}
 check($snapshot()===$before,'native_rules_and_groups_unchanged');
} catch(Throwable $e){$fail[]='exception:'.get_class($e).':'.$e->getMessage();}
finally{
 if($keyId!==null)Cowboy_MCP_Auth::revoke_key($keyId);
 foreach($ids as $id){$item=Red_Item::get_by_id($id);if($item instanceof Red_Item)$item->delete();}
 if($groupId!==null){$group=Red_Group::get($groupId,true);if($group instanceof Red_Group)$group->delete();}
}
$removed=$groupId!==null&&Red_Group::get($groupId,true)===false;
foreach($ids as $id)if(Red_Item::get_by_id($id)!==false)$removed=false;
check(count($ids)===3&&$removed,'native_fixture_cleanup');
echo json_encode(['suite'=>'native-redirection','checks_passed'=>count($pass),'passed'=>$pass,'failed'=>$fail,'actual_redirect_following'=>'NOT_RUN'],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
