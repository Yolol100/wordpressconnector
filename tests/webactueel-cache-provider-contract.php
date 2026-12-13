<?php
// Offline exact-provider dispatch contract. Does not claim a live cache server.
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
define('ABSPATH',__DIR__);
class WP_Error {public function __construct(public string $code,public string $message) {}}
class Cowboy_MCP_Tools {public static function tool(...$args):array{return ['name'=>$args[0],'annotations'=>$args[3]??[]];}}
class Cowboy_MCP_Security {public static function admin_capability():string{return 'manage_options';}}
function is_wp_error($v):bool{return $v instanceof WP_Error;}
function current_user_can($cap):bool{return true;}
function get_post($id){return 17===$id?(object)['ID'=>17]:null;}
function home_url($path='/'):string{return 'https://qa.invalid'.$path;}
function get_option($name,$default=false){return $GLOBALS['qa_options'][$name]??$default;}
function has_action($hook){return !empty($GLOBALS['qa_hooks'][$hook])?1:false;}
function do_action($hook,...$args):void{$GLOBALS['qa_calls'][]=['hook'=>$hook,'args'=>$args];}
function qa_check($condition,string $name):void{if(!$condition)throw new RuntimeException($name);$GLOBALS['qa_passed']++;}
$mode=$argv[1]??'';
$GLOBALS['qa_calls']=[];$GLOBALS['qa_hooks']=[];$GLOBALS['qa_options']=[];$GLOBALS['qa_passed']=0;
if($mode==='wp-rocket'){
 define('WP_ROCKET_VERSION','fixture-1');
 function rocket_clean_domain(){ $GLOBALS['qa_calls'][]=['rocket_clean_domain',[]]; return true; }
 function rocket_clean_post($id){ $GLOBALS['qa_calls'][]=['rocket_clean_post',[$id]]; return empty($GLOBALS['qa_fail_post']); }
 function rocket_clean_home(){ $GLOBALS['qa_calls'][]=['rocket_clean_home',[]]; return true; }
 function run_rocket_bot(){ $GLOBALS['qa_calls'][]=['run_rocket_bot',[]]; return true; }
 function rocket_preload_cache(){ $GLOBALS['qa_calls'][]=['rocket_preload_cache',[]]; return true; }
 $GLOBALS['qa_options']['wp_rocket_settings']=['cache_mobile'=>1,'lazyload'=>0,'secret'=>'never-return'];
}elseif($mode==='litespeed'){
 define('LSCWP_V','fixture-7');
 class LiteSpeed_Cache_API {
  public static function purge_all(){ $GLOBALS['qa_calls'][]=['LiteSpeed_Cache_API::purge_all',[]]; return true; }
  public static function purge_post($id){ $GLOBALS['qa_calls'][]=['LiteSpeed_Cache_API::purge_post',[$id]]; return empty($GLOBALS['qa_fail_post']); }
 }
 $GLOBALS['qa_hooks']=['litespeed_purge_url'=>true,'litespeed_crawl_trigger'=>true];
 $GLOBALS['qa_options']['litespeed.conf.cache']='1';
 $GLOBALS['qa_options']['litespeed.conf.cache-mobile']='0';
 $GLOBALS['qa_options']['litespeed.conf.secret']='never-return';
}else{exit(2);}
$d=require dirname(__DIR__).'/includes/tools/cache/tools-cache.php';
$provider=$d['handlers']['wp_cache_get_provider']([]);
qa_check(($provider['provider']??'')===$mode&&($provider['version']??'')===($mode==='wp-rocket'?'fixture-1':'fixture-7'),$mode.'_provider_detect');
$all=$d['handlers']['wp_cache_flush'](['scope'=>'all','confirm'=>true]);
qa_check(!is_wp_error($all)&&($all['purge_dispatched']??false)===true,$mode.'_all_dispatch');
$post=$d['handlers']['wp_cache_flush'](['scope'=>'post','post_id'=>17,'confirm'=>true]);
qa_check(!is_wp_error($post)&&($post['scope']??'')==='post'&&($post['post_id']??0)===17,$mode.'_post_dispatch');
$home=$d['handlers']['wp_cache_flush'](['scope'=>'home']);
qa_check(!is_wp_error($home)&&($home['scope']??'')==='home',$mode.'_home_dispatch');
$before=count($GLOBALS['qa_calls']);$GLOBALS['qa_fail_post']=true;
$failed=$d['handlers']['wp_cache_flush'](['scope'=>'post','post_id'=>17,'confirm'=>true]);
qa_check(is_wp_error($failed)&&$failed->code==='provider_response',$mode.'_provider_failure_reported');
qa_check(count($GLOBALS['qa_calls'])===$before+1,$mode.'_no_broader_fallback');
unset($GLOBALS['qa_fail_post']);
$preload=$d['handlers']['wp_cache_preload']([]);
qa_check(!is_wp_error($preload)&&($preload['preload_triggered']??false)===true,$mode.'_preload_dispatch');
$settings=$d['handlers']['wp_cache_get_settings']([]);
qa_check(($settings['provider']??'')===$mode&&isset($settings['settings']),$mode.'_allowlisted_settings');
qa_check(!array_key_exists('secret',$settings['settings']??[]),$mode.'_secret_omitted');
if($mode==='litespeed'){
 // Keep the legacy stored-option fallback test above, then expose the actual
 // provider-shaped configuration reader with contrary stored values.
 class FixtureNativeLiteSpeedConf {
  public static function get_instance(): self {return new self();}
  public function conf(string $key,bool $original=false) {
   if(!$original)throw new RuntimeException('Expected native configured value');
   return ['cache'=>true,'cache-priv'=>false,'cache-mobile'=>true][$key]??null;
  }
 }
 class_alias(FixtureNativeLiteSpeedConf::class,'LiteSpeed\Conf');
 $GLOBALS['qa_options']['litespeed.conf.cache']='0';
 $GLOBALS['qa_options']['litespeed.conf.cache-priv']='';
 $settings=$d['handlers']['wp_cache_get_settings']([]);
 qa_check(($settings['settings']['cache']??null)===true&&($settings['settings']['cache-priv']??null)===false&&($settings['settings']['cache-mobile']??null)===true,'litespeed_native_typed_configuration');
 qa_check(count($settings['settings'])===3&&!array_key_exists('secret',$settings['settings']),'litespeed_native_fixed_allowlist');
 $GLOBALS['qa_hooks']['litespeed_purge_url']=false;
 $unsupported=$d['handlers']['wp_cache_flush'](['scope'=>'home']);
 qa_check(is_wp_error($unsupported)&&$unsupported->code==='unsupported','litespeed_missing_hook_refused');
}
echo strtoupper(str_replace('-','_',$mode)).'_CACHE_PROVIDER_CONTRACT_PASS '.$GLOBALS['qa_passed'].'/'.($mode==='litespeed'?12:9).PHP_EOL;
