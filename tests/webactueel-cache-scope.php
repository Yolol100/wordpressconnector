<?php
// Execute real cache-domain handlers against isolated API call spies, never live providers.
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
if(!isset($argv[1])){
 $profiles=['none','rocket-missing','rocket-full','litespeed-missing','litespeed-hooks','w3tc-missing','w3tc-full'];
 $passed=0;$failed=[];
 foreach($profiles as $p){
  $lines=[];$status=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($p),$lines,$status);
  $result=json_decode(implode("\n",$lines),true);
  if(!is_array($result)||!isset($result['passed'],$result['failed'])){$failed[]=$p.':process_error';continue;}
  $passed+=$result['passed'];
  foreach($result['failed'] as $n)$failed[]=$p.':'.$n;
  if($status!==0&&!$result['failed'])$failed[]=$p.':unexpected_exit';
 }
 echo json_encode(['suite'=>'cache-scope-contract','passed'=>$passed,'failed'=>$failed],JSON_THROW_ON_ERROR).PHP_EOL;
 exit($failed?1:0);
}
define('ABSPATH',__DIR__);define('ARRAY_A','ARRAY_A');
class WP_Error {public function __construct(public string $code,public string $message){}}
class Cowboy_MCP_Tools {public static function tool($n,$d,$p,$a=[],$o=[]){return ['name'=>$n,'annotations'=>$a,'properties'=>$p];}}
class Cowboy_MCP_Security {
 public static function admin_capability(){return 'manage_options';}
 public static function redact_option_value($v){return $v;}
}
function current_user_can($cap){return $GLOBALS['admin']&&($cap==='manage_options'||$cap==='edit_post');}
function get_post($id){return $id===123?(object)['ID'=>123]:null;}
function home_url($path='/'){return 'https://qa.invalid'.$path;}
function clean_post_cache($id){$GLOBALS['calls'][]=['core_post',$id];}
function wp_cache_flush(){$GLOBALS['calls'][]=['core_all'];return true;}
function delete_expired_transients($force){$GLOBALS['calls'][]=['delete_transients'];}
function wp_using_ext_object_cache(){return $GLOBALS['external'];}
function is_multisite(){return $GLOBALS['multi'];}
function has_action($hook){return in_array($hook,$GLOBALS['hooks'],true)?10:false;}
function do_action($hook,...$args){$GLOBALS['calls'][]=array_merge([$hook],$args);}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function is_wp_error($v){return $v instanceof WP_Error;}
$GLOBALS['admin']=true;$GLOBALS['external']=false;$GLOBALS['multi']=false;$GLOBALS['_wp_suspend_cache_invalidation']=false;$GLOBALS['calls']=[];$GLOBALS['hooks']=[];$GLOBALS['options']=[];
$profile=$argv[1];
if(str_starts_with($profile,'rocket-')){
 define('WP_ROCKET_VERSION','fixture');
 function rocket_clean_domain(){$GLOBALS['calls'][]=['rocket_all'];}
 if($profile==='rocket-full'){
  function rocket_clean_post($id){$GLOBALS['calls'][]=['rocket_post',$id];}
  function rocket_clean_home(){$GLOBALS['calls'][]=['rocket_home'];}
  function run_rocket_bot(){$GLOBALS['calls'][]=['rocket_preload'];}
 }
}
if(str_starts_with($profile,'litespeed-')){
 define('LSCWP_V','fixture');
 if($profile==='litespeed-hooks')$GLOBALS['hooks']=['litespeed_purge_all','litespeed_purge_post','litespeed_purge_url','litespeed_crawl_trigger'];
}
if(str_starts_with($profile,'w3tc-')){
 define('W3TC_VERSION','fixture');
 function w3tc_flush_all(){$GLOBALS['calls'][]=['w3_all'];return true;}
 if($profile==='w3tc-full'){
  function w3tc_flush_post($id){$GLOBALS['calls'][]=['w3_post',$id];return true;}
  function w3tc_flush_url($url){$GLOBALS['calls'][]=['w3_url',$url];return $GLOBALS['provider_result'];}
 }
}
$GLOBALS['provider_result']=true;
$d=require dirname(__DIR__).'/includes/tools/cache/tools-cache.php';$h=$d['handlers'];$pass=0;$fail=[];
function check($v,$name){global $pass,$fail;if($v)++$pass;else $fail[]=$name;}
function call($name,$args=[]){global $h;$GLOBALS['calls']=[];$r=$h[$name]($args);return [$r,$GLOBALS['calls']];}
function refused($name,$args=[]){[$r,$c]=call($name,$args);return $r instanceof WP_Error&&$c===[];}
function dispatched($args,$calls){[$r,$c]=call('wp_cache_flush',$args);return is_array($r)&&($r['purge_dispatched']??false)===true&&($r['verification']??null)==='not_verified'&&$c===$calls;}
check(refused('wp_cache_flush',[]),'explicit_scope');
check(refused('wp_cache_flush',['scope'=>'all']),'explicit_all_confirmation');
check(refused('wp_cache_flush',['scope'=>'all','confirm'=>'true']),'strict_confirmation');
check(refused('wp_cache_flush',['scope'=>'home','post_id'=>123]),'mismatched_target');

check(refused('wp_cache_flush',['scope'=>'post','post_id'=>'123']),'strict_post_integer');
check(refused('wp_cache_flush',['scope'=>'post','post_id'=>999]),'missing_post');
check(refused('wp_cache_flush',['scope'=>'invalid']),'invalid_scope');
$GLOBALS['admin']=false;
check(refused('wp_cache_flush',['scope'=>'all','confirm'=>true]),'admin_flush');
check(refused('wp_cache_preload'),'admin_preload');
check(refused('wp_cache_get_settings'),'admin_settings');
$GLOBALS['admin']=true;
if($profile==='none'){
 check(refused('wp_cache_flush',['scope'=>'home']),'no_provider_home_not_global');
 check(dispatched(['scope'=>'post','post_id'=>123],[['core_post',123]]),'core_post_only');
 check(dispatched(['scope'=>'all','confirm'=>true],[['core_all']]),'explicit_core_all_no_transient_delete');
 $GLOBALS['external']=true;check(refused('wp_cache_flush',['scope'=>'all','confirm'=>true]),'external_cache_not_global');$GLOBALS['external']=false;
 $GLOBALS['multi']=true;check(refused('wp_cache_flush',['scope'=>'all','confirm'=>true]),'multisite_core_not_global');$GLOBALS['multi']=false;
 $GLOBALS['_wp_suspend_cache_invalidation']=true;check(refused('wp_cache_flush',['scope'=>'post','post_id'=>123]),'core_suspended_no_success');
}
if($profile==='rocket-missing'||$profile==='w3tc-missing'){
 check(refused('wp_cache_flush',['scope'=>'home']),'missing_home_not_global');
 check(refused('wp_cache_flush',['scope'=>'post','post_id'=>123]),'missing_post_no_success');
 check(dispatched(['scope'=>'all','confirm'=>true],[[$profile==='rocket-missing'?'rocket_all':'w3_all']]),'explicit_all_native_api');
}
if($profile==='rocket-full'){
 check(dispatched(['scope'=>'home'],[['rocket_home']]),'rocket_home_exact');
 check(dispatched(['scope'=>'post','post_id'=>123],[['rocket_post',123]]),'rocket_post_exact');
 [$r,$c]=call('wp_cache_preload');check(is_array($r)&&($r['preload_triggered']??false)&&$c===[['rocket_preload']],'rocket_preload');
 $GLOBALS['options']['wp_rocket_settings']=['cache_mobile'=>1,'minify_css'=>true,'minify_js'=>'0','cdn_cnames'=>['PRIVATE_ENDPOINT'],'customer_email'=>'PRIVATE_MAIL','secret'=>['private'],'minify_css_key'=>'PRIVATE_KEY','delay_js'=>'PRIVATE_IN_ALLOWLIST'];
 [$r,$c]=call('wp_cache_get_settings');$s=$r['settings']??[];
 check($s===['cache_mobile'=>true,'minify_css'=>true,'minify_js'=>false]&&!str_contains(json_encode($r),'PRIVATE_'),'strict_setting_projection');
}
if($profile==='litespeed-missing'){
 check(refused('wp_cache_flush',['scope'=>'all','confirm'=>true]),'unregistered_all_hook');
 check(refused('wp_cache_flush',['scope'=>'post','post_id'=>123]),'unregistered_post_hook');
 check(refused('wp_cache_flush',['scope'=>'home']),'unregistered_url_hook');
 check(refused('wp_cache_preload'),'unregistered_preload_hook');
 $GLOBALS['options']['litespeed.conf.cache']='1';$GLOBALS['options']['litespeed.conf.optm-css_min']='PRIVATE_CREDENTIAL';$GLOBALS['options']['litespeed.conf.cdn-secret']='PRIVATE_KEY';
 [$r,$c]=call('wp_cache_get_settings');check(($r['settings']??null)===['cache'=>true]&&!str_contains(json_encode($r),'PRIVATE_'),'litespeed_allowlisted_boolean_only');
}
if($profile==='litespeed-hooks'){
 check(dispatched(['scope'=>'home'],[['litespeed_purge_url','https://qa.invalid/']]),'litespeed_home_hook');
 check(dispatched(['scope'=>'post','post_id'=>123],[['litespeed_purge_post',123]]),'litespeed_post_hook');
 check(dispatched(['scope'=>'all','confirm'=>true],[['litespeed_purge_all']]),'litespeed_all_hook');
 [$r,$c]=call('wp_cache_preload');check(is_array($r)&&($r['preload_triggered']??false)&&$c===[['litespeed_crawl_trigger']],'litespeed_preload_hook');
}
if($profile==='w3tc-full'){
 check(dispatched(['scope'=>'post','post_id'=>123],[['w3_post',123]]),'w3_post_exact');
 check(dispatched(['scope'=>'home'],[['w3_url','https://qa.invalid/']]),'w3_url_exact');
 $GLOBALS['options']['w3tc_config']=['pgcache.enabled'=>true,'cdn.enabled'=>'0','cdn.key'=>'PRIVATE_KEY','objectcache.enabled'=>['PRIVATE_VALUE']];
 [$r,$c]=call('wp_cache_get_settings');check(($r['settings']??null)===['pgcache.enabled'=>true,'cdn.enabled'=>false]&&!str_contains(json_encode($r),'PRIVATE_'),'w3tc_allowlisted_boolean_only');
 $GLOBALS['provider_result']=false;[$r,$c]=call('wp_cache_flush',['scope'=>'home']);check($r instanceof WP_Error&&$c===[['w3_url','https://qa.invalid/']],'provider_false_not_success');
}
echo json_encode(['passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR).PHP_EOL;exit($fail?1:0);
