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

if(!defined('DB_NAME')||DB_NAME!=='waqa')exit(3);
if(!defined('W3TC_VERSION')||W3TC_VERSION!=='2.11.1'||!function_exists('w3tc_config'))exit(4);
$mode=$argv[1]??'';
if($mode==='configure'){
 $config=w3tc_config();
 foreach([
  'pgcache.enabled'=>true,'pgcache.engine'=>'file','pgcache.purge.post'=>true,
  'pgcache.purge.home'=>false,'pgcache.purge.front_page'=>false,
  'pgcache.purge.comments'=>false,'pgcache.purge.author'=>false,'pgcache.purge.terms'=>false,
  'pgcache.purge.archive.daily'=>false,'pgcache.purge.archive.monthly'=>false,'pgcache.purge.archive.yearly'=>false,
  'pgcache.purge.feed.blog'=>false,'pgcache.purge.feed.comments'=>false,'pgcache.purge.feed.author'=>false,
  'pgcache.purge.feed.terms'=>false,'pgcache.purge.pages'=>[],'pgcache.purge.sitemap_regex'=>'',
  'pgcache.prime.enabled'=>false,'dbcache.enabled'=>false,'objectcache.enabled'=>false,
  'minify.enabled'=>false,'browsercache.enabled'=>false,'cdn.enabled'=>false,
  'mobile.enabled'=>false,'referrer.enabled'=>false,'pgcache.cookiegroups.enabled'=>false,
 ]as $k=>$v)$config->set($k,$v);
 $config->save();
 echo "W3TC_DISPOSABLE_CONFIG_SAVED\n";exit(0);
}
if($mode!=='verify')exit(3);
$ids=[];$keys=[];$cache=null;$cacheKeys=[];$oldPermalink=get_option('permalink_structure');
function require_qa($v,string $n):void{check($v,$n);if(!$v)throw new RuntimeException($n);}
function key_for(string $label,array $scope=[]):string{global $keys;$g=Cowboy_MCP_Auth::generate_key($label,$scope);$keys[]=$g['id'];return $g['key'];}
function fresh_cache($cache,string $key,string $value):bool{
 $r=$cache->get_with_old($key,'');
 return is_array($r)&&($r[0]??null)===$value&&($r[1]??true)===false;
}
function expired_cache($cache,string $key):bool{
 $r=$cache->get_with_old($key,'');
 // W3TC disk basic may retain a stale record for refresh; it must no longer be fresh.
 return is_array($r)&&(($r[0]??null)===null||($r[1]??false)===true);
}
try{
 $config=w3tc_config();
 require_qa($config->get_boolean('pgcache.enabled')&&$config->get_string('pgcache.engine')==='file','w3tc_native_disk_basic_config');
 require_qa(has_action('w3tc_flush_post')!==false&&has_action('w3tc_flush_url')!==false&&has_action('w3tc_flush_all')!==false,'w3tc_real_purge_listeners');
 $owner=key_for('Disposable W3TC owner');$ro=key_for('Disposable W3TC reader',['mode'=>'read_only']);
 $r=toolcall($ro,'wp_cache_get_provider');
 check($r['ok']&&($r['data']['provider']??'')==='w3tc'&&($r['data']['version']??'')==='2.11.1','w3tc_native_provider_detected');
 $r=toolcall($ro,'wp_cache_get_settings');
 $s=$r['data']['settings']??[];
 check($r['ok']&&($s['pgcache.enabled']??null)===true&&($s['objectcache.enabled']??null)===false&&($s['dbcache.enabled']??null)===false&&count(array_filter($s,'is_bool'))===count($s),'w3tc_native_settings_projection');
 // Create exact synthetic URL fixtures before populating the native on-disk cache.
 global $wp_rewrite;
 $wp_rewrite->set_permalink_structure('/%postname%/');
 $wp_rewrite->flush_rules(false);
 foreach(['wa-cache-target-'.bin2hex(random_bytes(4)),'wa-cache-unrelated-'.bin2hex(random_bytes(4))]as $slug){
  $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>$slug,'post_name'=>$slug,'post_content'=>'Disposable cache fixture'],true);
  if(is_wp_error($id)||!$id)throw new RuntimeException('Page fixture failed');
  $ids[]=(int)$id;
 }
 // Complete native invalidations from fixture creation before seeding.
 \W3TC\Dispatcher::component('CacheFlush')->execute_delayed_operations();
 $grabber=\W3TC\Dispatcher::component('PgCache_ContentGrabber');
 $cache=$grabber->_get_cache('*');
 require_qa($cache instanceof \W3TC\Cache_File,'w3tc_real_disk_backend');
 $extension=['useragent'=>'','referrer'=>'','cookie'=>'','encryption'=>'','compression'=>'','group'=>''];
 $urls=[get_permalink($ids[0]),get_permalink($ids[1]),home_url('/')];
 foreach($urls as $url){
  if(!is_string($url)||wp_parse_url($url,PHP_URL_HOST)!=='qa.invalid')throw new RuntimeException('Unexpected cache fixture URL');
  $cacheKeys[]=$grabber->_get_page_key($extension,$url);
 }
 require_qa(count(array_unique($cacheKeys))===3&&!in_array('',$cacheKeys,true),'w3tc_exact_native_cache_keys');
 [$a,$b,$home]=$cacheKeys;$va='WAQA_TARGET_CONTENT';$vb='WAQA_UNRELATED_CONTENT';$vh='WAQA_HOME_CONTENT';
 require_qa($cache->set($a,$va,600,'')&&$cache->set($b,$vb,600,'')&&$cache->set($home,$vh,600,'')&&fresh_cache($cache,$a,$va)&&fresh_cache($cache,$b,$vb)&&fresh_cache($cache,$home,$vh),'w3tc_real_cache_entries_written');
 $r=toolcall($ro,'wp_cache_flush',['scope'=>'all','confirm'=>true,'dry_run'=>false]);
 check(!$r['ok']&&fresh_cache($cache,$a,$va)&&fresh_cache($cache,$b,$vb),'w3tc_readonly_purge_denied');
 $r=toolcall($owner,'wp_cache_flush',['scope'=>'post','post_id'=>$ids[0],'confirm'=>true,'dry_run'=>false]);
 check($r['ok']&&($r['data']['purge_dispatched']??false)===true&&($r['data']['verification']??'')==='not_verified','w3tc_post_mcp_dispatched');
 check(expired_cache($cache,$a)&&fresh_cache($cache,$b,$vb)&&fresh_cache($cache,$home,$vh),'w3tc_native_post_invalidates_only_target_fixture');
 require_qa($cache->set($a,$va,600,'')&&fresh_cache($cache,$a,$va),'w3tc_native_target_repopulated');
 $r=toolcall($owner,'wp_cache_flush',['scope'=>'home','confirm'=>true,'dry_run'=>false]);
 check($r['ok']&&($r['data']['purge_dispatched']??false)===true&&expired_cache($cache,$home)&&fresh_cache($cache,$a,$va)&&fresh_cache($cache,$b,$vb),'w3tc_native_home_only');
 require_qa($cache->set($home,$vh,600,''),'w3tc_native_home_repopulated');
 $r=toolcall($owner,'wp_cache_flush',['scope'=>'all','confirm'=>true,'dry_run'=>false]);
 check($r['ok']&&($r['data']['purge_dispatched']??false)===true&&expired_cache($cache,$a)&&expired_cache($cache,$b)&&expired_cache($cache,$home),'w3tc_native_all_invalidates_fixtures');
}catch(Throwable $e){$fail[]='exception:'.get_class($e).':'.$e->getMessage();}
finally{
 if($cache instanceof \W3TC\Cache_File)foreach($cacheKeys as $k)$cache->hard_delete($k,'');
 foreach($keys as $kid)Cowboy_MCP_Auth::revoke_key($kid);
 foreach($ids as $id)wp_delete_post($id,true);
 if(isset($wp_rewrite)&&is_object($wp_rewrite)){$wp_rewrite->set_permalink_structure((string)$oldPermalink);$wp_rewrite->flush_rules(false);}
}
$clean=true;foreach($ids as $id)$clean=$clean&&!get_post($id);
if($cache instanceof \W3TC\Cache_File)foreach($cacheKeys as $k){$r=$cache->get_with_old($k,'');$clean=$clean&&($r[0]??null)===null;}
check($clean,'w3tc_native_fixture_cleanup');
echo json_encode(['suite'=>'native-w3tc-acceptance','checks_passed'=>count($pass),'passed'=>$pass,'failed'=>$fail,'storage'=>'real_provider_disk_basic','frontend_cache_hit'=>'NOT_RUN','litespeed_server'=>'NOT_RUN','wp_rocket'=>'NOT_RUN'],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
