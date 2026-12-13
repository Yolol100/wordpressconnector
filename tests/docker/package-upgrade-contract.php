<?php
// Native package transition QA. Local disposable WordPress only.
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(1);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
// Exercise the core upgrade path in its cron context, without enabling any real feed.
if(($argv[1]??'')==='upgrade')define('DOING_CRON',true);
require '/var/www/html/wp-load.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid')exit(3);
wp_set_current_user(1);
require_once ABSPATH.'wp-admin/includes/admin.php';
require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
define('FS_METHOD','direct');
const FIXTURE='wa_package_upgrade_fixture';
const PLUGIN='webactueel-mcp/cowboy-mcp.php';
const LOCAL_ZIP='/tmp/wa-package-update.zip';
function assertion($ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PACKAGE_CHECK_PASS ".$label.PHP_EOL;}
function installed_version():string{return (string)(get_plugin_data(WP_PLUGIN_DIR.'/'.PLUGIN,false,false)['Version']??'');}
function count_journal():int{global $wpdb;return (int)$wpdb->get_var('SELECT COUNT(*) FROM '.($wpdb->prefix.'cowboy_mcp_undo_journal'));}
function digest_option(string $key):string{return hash('sha256',serialize(get_option($key)));}
$mode=$argv[1]??'';
try{
 if($mode==='seed'){
  assertion(is_plugin_active(PLUGIN)&&COWBOY_MCP_VERSION==='1.7.11-dev.2','candidate_active_before_transition');
  if(get_option(FIXTURE,false)!==false)throw new RuntimeException('Unexpected previous fixture');
  $post=wp_insert_post(['post_title'=>'Disposable package QA','post_content'=>'package transition fixture','post_status'=>'draft','post_type'=>'page'],true);
  if(is_wp_error($post)||!$post)throw new RuntimeException('Fixture post failed');
  $generated=Cowboy_MCP_Auth::generate_key('Disposable package QA',['mode'=>'read_only']);
  if(!is_array($generated)||empty($generated['id']))throw new RuntimeException('Fixture credential failed');
  $state=['post_id'=>$post,'key_id'=>$generated['id'],'keys_hash'=>digest_option('cowboy_mcp_api_keys'),
      'settings_hash'=>digest_option('cowboy_mcp_settings'),'journal_count'=>count_journal()];
  unset($generated);
  assertion(add_option(FIXTURE,$state,'',false),'fixture_seeded');
 }elseif($mode==='rollback'||$mode==='upgrade'){
  $target=$argv[2]??'';
  $digest=getenv('WA_PACKAGE_SHA256');
  assertion(in_array($target,['1.7.11-dev.1','1.7.11-dev.2'],true)&&is_string($digest)&&preg_match('/^[a-f0-9]{64}$/D',$digest)&&
     is_file(LOCAL_ZIP)&&!is_link(LOCAL_ZIP)&&hash_equals($digest,hash_file('sha256',LOCAL_ZIP)),'local_package_integrity_'.$mode);
  $from=installed_version();
  assertion(is_plugin_active(PLUGIN)&&($mode==='upgrade'?version_compare($target,$from,'>'):version_compare($target,$from,'<')),'version_direction_'.$mode);
  $skin=new Automatic_Upgrader_Skin();
  $upgrader=new Plugin_Upgrader($skin);
  if($mode==='upgrade'){
   // Feed fixture is process-local to this disposable site; no external update URL.
   $item=(object)['id'=>'https://github.com/Yolol100/wordpressconnector','slug'=>'webactueel-mcp','plugin'=>PLUGIN,
     'new_version'=>$target,'url'=>'https://github.com/Yolol100/wordpressconnector','package'=>LOCAL_ZIP,'requires_php'=>'8.0','requires'=>'6.2'];
   set_site_transient('update_plugins',(object)['last_checked'=>time(),'checked'=>[PLUGIN=>$from],'response'=>[PLUGIN=>$item],'no_update'=>[]]);
   $result=$upgrader->upgrade(PLUGIN,['clear_update_cache'=>false]);
   delete_site_transient('update_plugins');
  }else{
   // Explicit rollback is restricted to this disposable worker, never a production endpoint.
   $result=$upgrader->install(LOCAL_ZIP,['overwrite_package'=>true,'clear_update_cache'=>false]);
  }
  if(is_wp_error($result))throw new RuntimeException('Core package swap failed: '.$result->get_error_code());
  if($result!==true)throw new RuntimeException('Core package swap did not report success');
  assertion(installed_version()===$target,'core_package_swap_'.$mode);
 }elseif($mode==='verify'){
  $version=$argv[2]??'';
  $state=get_option(FIXTURE);
  assertion(is_array($state)&&COWBOY_MCP_VERSION===$version&&installed_version()===$version&&is_plugin_active(PLUGIN),'fresh_boot_'.$version);
  assertion(get_option('cowboy_mcp_db_version')===$version,'schema_version_'.$version);
  assertion(hash_equals($state['keys_hash'],digest_option('cowboy_mcp_api_keys'))&&hash_equals($state['settings_hash'],digest_option('cowboy_mcp_settings')),'credentials_and_settings_preserved_'.$version);
  $post=get_post((int)$state['post_id']);
  assertion($post&&$post->post_status==='draft'&&$post->post_content==='package transition fixture'&&count_journal()===$state['journal_count'],'post_and_journal_preserved_'.$version);
 }elseif($mode==='cleanup'){
  $state=get_option(FIXTURE);
  if(!is_array($state))throw new RuntimeException('Missing package QA fixture');
  Cowboy_MCP_Auth::revoke_key($state['key_id']);
  wp_delete_post((int)$state['post_id'],true);
  delete_option(FIXTURE);
  delete_site_transient('update_plugins');
  assertion(get_option(FIXTURE,false)===false&&!get_post((int)$state['post_id']),'package_fixture_cleanup');
 }else throw new RuntimeException('Unknown QA mode');
}catch(Throwable $e){fwrite(STDERR,'PACKAGE_CHECK_FAIL '.$e->getMessage().PHP_EOL);exit(1);}
