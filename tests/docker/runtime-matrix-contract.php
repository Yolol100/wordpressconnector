<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(2);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
require_once ABSPATH.'wp-admin/includes/user.php';
if(is_multisite())require_once ABSPATH.'wp-admin/includes/ms.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||untrailingslashit(home_url())!=='http://qa.invalid'||DB_NAME!=='waqa'||!is_plugin_active('webactueel-mcp/cowboy-mcp.php'))exit(3);
$passed=[];$failed=[];$keys=[];$users=[];$posts=[];
function check(bool $condition,string $name):void{global $passed,$failed;if($condition)$passed[]=$name;else $failed[]=$name;}
function need(bool $condition,string $name):void{check($condition,$name);if(!$condition)throw new RuntimeException($name);}
function rpc(?string $key,string $method,array $params=[],string $path='/'):array{
  if(!in_array($path,['/','/qa-child/'],true))throw new RuntimeException('Unexpected test route');
  $h=['Host: qa.invalid','Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-11-25'];
  if($key!==null)$h[]='Authorization: Bearer '.$key;
  $ch=curl_init('http://127.0.0.1'.$path.'?rest_route=/cowboy-mcp/v1/endpoint');
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>wp_json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>(object)$params]),CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false]);
  $body=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
  if(!is_string($body))throw new RuntimeException('HTTP failed');
  $j=json_decode($body,true);
  if(!is_array($j))foreach(explode("\n",$body) as $l)if(str_starts_with($l,'data: ')){$j=json_decode(substr($l,6),true);if(is_array($j)&&isset($j['id']))break;}
  $r=$j['result']??[];$d=json_decode($r['content'][0]['text']??'',true);
  return ['http'=>$http,'ok'=>$http===200&&isset($j['result'])&&empty($r['isError']),'data'=>is_array($d)?$d:[],'json'=>$j];
}
function tool(string $key,string $name,array $args=[],string $path='/'):array{return rpc($key,'tools/call',['name'=>$name,'arguments'=>(object)$args],$path);}
function make_key(string $label,?array $scope=null):string{global $keys;$r=Cowboy_MCP_Auth::generate_key($label,$scope);$keys[]=[get_current_blog_id(),$r['id']];return $r['key'];}
function user_fixture(string $role):int{global $users;$slug='waqa_'.bin2hex(random_bytes(6));$u=wp_insert_user(['user_login'=>$slug,'user_pass'=>wp_generate_password(32,true,true),'user_email'=>$slug.'@example.invalid','role'=>$role]);if(is_wp_error($u))throw new RuntimeException('Role fixture failed');$users[]=(int)$u;return (int)$u;}
function post_fixture(string $marker):int{global $posts;$id=wp_insert_post(['post_title'=>$marker,'post_status'=>'publish','post_type'=>'page','post_content'=>$marker],true);if(is_wp_error($id)||!$id)throw new RuntimeException('Post fixture failed');$posts[]=[get_current_blog_id(),(int)$id];return (int)$id;}
function fresh_title(int $site,int $post):string{
 $switch=get_current_blog_id()!==$site;if($switch)switch_to_blog($site);
 try{clean_post_cache($post);return (string)get_post($post)->post_title;}finally{if($switch)restore_current_blog();}
}
function identity(string $key,string $path,string $name,int $site):bool{
 $r=tool($key,'wp_site_identity_inspect',[],$path);
 return $r['ok']&&($r['data']['fields']['blogname']??null)===$name&&($r['data']['site_id']??null)===$site;
}
try{
 wp_set_current_user(1);
 need(is_multisite()===(getenv('WA_MATRIX_CASE')==='multisite'),'expected_install_type');
 $owner=make_key('Matrix owner');$ro=make_key('Matrix readonly',['mode'=>'read_only']);
 check(rpc(null,'tools/list')['http']===401,'anonymous_denied');
 $r=rpc($owner,'initialize',['protocolVersion'=>'2025-11-25','capabilities'=>(object)[],'clientInfo'=>['name'=>'Matrix fixture','version'=>'1']]);
 check($r['ok'],'native_mcp_initialize');
 need(identity($owner,'/','Webactueel Docker QA',1),'site_identity_owner');
 check(identity($ro,'/','Webactueel Docker QA',1),'site_identity_readonly');
 $id=post_fixture('WA_MATRIX_ROOT');
 $r=tool($ro,'wp_get_post',['post_id'=>$id]);
 check($r['ok']&&($r['data']['content']??null)==='WA_MATRIX_ROOT','native_exact_page_read');
 $r=tool($ro,'wp_update_post',['post_id'=>$id,'title'=>'blocked','dry_run'=>false,'confirm'=>true]);
 clean_post_cache($id);check(!$r['ok']&&get_post($id)->post_title==='WA_MATRIX_ROOT','readonly_write_refused');
 $custom=make_key('Matrix custom',['mode'=>'custom','allowed_tools'=>['wp_site_identity_inspect']]);
 check(identity($custom,'/','Webactueel Docker QA',1)&&!tool($custom,'wp_get_post',['post_id'=>$id])['ok'],'custom_scope_enforced');
 foreach(['editor','subscriber'] as $role){
   $uid=user_fixture($role);wp_set_current_user($uid);
   $invalid=make_key('Invalid role fixture');
   wp_set_current_user(1);
   check(rpc($invalid,'tools/list')['http']===401,'owner_role_denied_'.$role);
 }
 $uid=user_fixture('administrator');wp_set_current_user($uid);$second=make_key('Secondary admin fixture');
 wp_set_current_user(1);
 if(!is_multisite()){
   check(identity($second,'/','Webactueel Docker QA',1),'second_administrator_accepted');
   (new WP_User($uid))->set_role('subscriber');
   check(rpc($second,'tools/list')['http']===401,'demoted_administrator_key_revoked_by_policy');
   $r=tool($owner,'wp_update_post',['post_id'=>$id,'title'=>'WA_MATRIX_CHANGED','confirm'=>true,'dry_run'=>false]);
   clean_post_cache($id);$cid=(int)($r['data']['change_id']??0);
   need($r['ok']&&$cid>0&&get_post($id)->post_title==='WA_MATRIX_CHANGED','native_page_write_journal');
   $r=tool($owner,'wp_undo_change',['change_id'=>$cid,'confirm'=>true,'dry_run'=>false]);
   clean_post_cache($id);check($r['ok']&&get_post($id)->post_title==='WA_MATRIX_ROOT','native_page_undo');
 }else{
   check(rpc($second,'tools/list')['http']===401,'ordinary_site_admin_denied_network');
   $child=get_site_by_path('qa.invalid','/qa-child/');
   need($child!==null&&$child->path==='/qa-child/','native_child_site_exists');
   $childId=(int)$child->blog_id;
   switch_to_blog($childId);Cowboy_MCP_Tools::forget_settings();
   try{
     wp_set_current_user(1);
     need(is_plugin_active('webactueel-mcp/cowboy-mcp.php')&&get_bloginfo('name')==='Webactueel Docker QA child','native_child_plugin_active');
     $childKey=make_key('Child matrix owner');$childPost=post_fixture('WA_MATRIX_CHILD');
   }finally{restore_current_blog();Cowboy_MCP_Tools::forget_settings();}
   check(identity($childKey,'/qa-child/','Webactueel Docker QA child',$childId),'child_key_exact_site_identity');
   check(identity($owner,'/','Webactueel Docker QA',1),'root_identity_unchanged');
   check(rpc($owner,'tools/list',[],'/qa-child/')['http']===401,'root_key_denied_on_child');
   check(rpc($childKey,'tools/list',[],'/')['http']===401,'child_key_denied_on_root');
   $r=tool($childKey,'wp_get_post',['post_id'=>$childPost],'/qa-child/');
   check($r['ok']&&($r['data']['content']??null)==='WA_MATRIX_CHILD','child_post_local_read');
   $r=tool($owner,'wp_get_post',['post_id'=>$id]);
   check($r['ok']&&($r['data']['content']??null)==='WA_MATRIX_ROOT','root_post_local_read');
   $r=tool($childKey,'wp_update_post',['post_id'=>$childPost,'title'=>'WA_MATRIX_CHILD_EDIT','confirm'=>true,'dry_run'=>false],'/qa-child/');
   $cid=(int)($r['data']['change_id']??0);
   need($r['ok']&&$cid>0&&fresh_title($childId,$childPost)==='WA_MATRIX_CHILD_EDIT'&&fresh_title(1,$id)==='WA_MATRIX_ROOT','child_write_root_unchanged');
   $r=tool($childKey,'wp_undo_change',['change_id'=>$cid,'confirm'=>true,'dry_run'=>false],'/qa-child/');
   check($r['ok']&&fresh_title($childId,$childPost)==='WA_MATRIX_CHILD','child_scoped_undo');
 }
} catch(Throwable $e){$failed[]='exception:'.get_class($e).':'.$e->getMessage();}
finally{
 wp_set_current_user(1);
 foreach($keys as [$site,$keyId]){
   $switch=get_current_blog_id()!==$site;if($switch)switch_to_blog($site);
   try{Cowboy_MCP_Auth::revoke_key($keyId);}finally{if($switch)restore_current_blog();}
 }
 foreach($posts as [$site,$post]){
   $switch=get_current_blog_id()!==$site;if($switch)switch_to_blog($site);
   try{wp_delete_post($post,true);}finally{if($switch)restore_current_blog();}
 }
 foreach($users as $uid){if(is_multisite())wpmu_delete_user($uid);else wp_delete_user($uid);}
}
global $wpdb;
echo 'RUNTIME_MATRIX_RESULT '.wp_json_encode(['profile'=>getenv('WA_MATRIX_CASE'),'wordpress'=>get_bloginfo('version'),'php'=>PHP_VERSION,'database'=>$wpdb->db_version(),'multisite'=>is_multisite(),'passed'=>count($passed),'checks'=>$passed,'failed'=>$failed],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
exit($failed?1:0);
