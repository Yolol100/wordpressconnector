<?php
/** Real disposable WordPress native setup and signed management bridge. No external I/O. */
declare(strict_types=1);
$root = realpath((string)getenv('WPC_PRIVATE_WP_ROOT'));
if (getenv('GITHUB_ACTIONS') !== 'true' || false === $root || $root !== realpath(getenv('RUNNER_TEMP') . '/wordpress') || !is_file($root . '/wp-load.php')) throw new RuntimeException('Disposable CI WordPress fixture required.');
if (PHP_SAPI === 'cli-server') {
    if (($_SERVER['HTTP_HOST'] ?? '') !== 'wordpress.test' || ($_SERVER['REQUEST_URI'] ?? '') !== '/') { http_response_code(403); exit; }
    define('DISABLE_WP_CRON',true);define('WP_HTTP_BLOCK_EXTERNAL',true);
    require $root . '/wp-load.php';
    global $wpdb;
    if (home_url() !== 'http://wordpress.test' || get_bloginfo('version') !== '7.2' || (string)$wpdb->get_var('SELECT 1') !== '1' || !defined('WPCONNECTOR_VERSION')) { http_response_code(503); exit; }
    header('X-WP-Private-Fixture: native-wordpress-7.2');
    require $root . '/index.php';exit;
}
if (PHP_SAPI !== 'cli' || getenv('WPC_PRIVATE_NATIVE_BRIDGE') !== '1') throw new RuntimeException('Private CI bridge required.');
$origin = 'https://test.vroomrijscholen.nl'; // Synthetic identity only; exact requests traverse private pipe.
$_SERVER['HTTPS']='on';$_SERVER['HTTP_HOST']='test.vroomrijscholen.nl';$_SERVER['SERVER_PORT']='443';$_SERVER['REQUEST_METHOD']='POST';$_SERVER['DOCUMENT_ROOT']=$root;
define('WP_HOME',$origin);define('WP_SITEURL',$origin);define('WP_ADMIN',true);define('DISABLE_WP_CRON',true);define('FS_METHOD','direct');
// Native CLI, not an emulated WP-CLI process. Report fixture failures without WordPress fatal HTML.
define('WP_DISABLE_FATAL_ERROR_HANDLER',true);ini_set('display_errors','stderr');
$GLOBALS['wp_filter']['wp_die_handler'][10][]=array('function'=>static function(){return static function($message){
    $text=is_object($message)&&method_exists($message,'get_error_message')?$message->get_error_message():(is_string($message)?$message:'WordPress denied the fixture request');
    throw new RuntimeException('WordPress fixture rejected: '.strip_tags($text));
};},'accepted_args'=>1);
ob_start();require $root . '/wp-load.php';require_once ABSPATH . 'wp-admin/includes/plugin.php';
use Webactueel\WordPressConnector\Security\OutboundReadClient as Client;
use Webactueel\WordPressConnector\Security\OutboundLocalAuthorization as ReadGrant;
use Webactueel\WordPressConnector\Security\OutboundReadEnrollment as Enrollment;
use Webactueel\WordPressConnector\Security\OutboundReadProtocol as Protocol;
use Webactueel\WordPressConnector\Security\OutboundManagementAuthorization as Grant;
use Webactueel\WordPressConnector\Security\OutboundManagementRead as Management;
function bridge_assert(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); }
function bridge_emit(array $packet): void { fwrite(STDOUT,json_encode($packet,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n");fflush(STDOUT); }
function bridge_input(): array { $line=fgets(STDIN);if(false===$line)throw new RuntimeException('Private bridge closed');return json_decode($line,true,512,JSON_THROW_ON_ERROR); }
$owner=get_user_by('login','admin');bridge_assert($owner instanceof WP_User,'Missing synthetic owner');wp_set_current_user((int)$owner->ID);
bridge_assert(ReadGrant::origin()===$origin&&is_admin()&&current_user_can('manage_options'),'Actual native HTTPS administrator unavailable');
$registryProperty=new ReflectionProperty(\Webactueel\WordPressConnector\Admin\OutboundReadAdmin::class,'registry');$registryProperty->setAccessible(true);$registry=$registryProperty->getValue();$runner=$registry->descriptor('connector.actions')['handler'][0];
bridge_assert(count($registry->catalog())===251,'Actual installed catalog mismatch');
// Exact same native admin bootstrap as the signed integration, before any
// enrollment or mutations. In CI prove the installed provider's override
// is rejected, then run positive integration in the isolated clean fixture.
if (getenv('WPC_PRIVATE_CRON_PROVIDER_PROBE') === '1') {
    $hooks=array();
    foreach(array('pre_schedule_event','schedule_event','pre_unschedule_event','pre_get_scheduled_event','pre_update_option_cron','pre_update_option') as $hook) {
        if (has_filter($hook)) $hooks[]=$hook;
    }
    bridge_assert((bool)$hooks,'Expected provider cron override not observed before isolation');
    $before=\Webactueel\WordPressConnector\Support\Fingerprint::make(_get_cron_array());
    try {
        $registry->execute('cron.schedule',array('hook'=>'webactueel_native_qa_cron','args'=>array('fixture'),'timestamp'=>time()+100),array('dry_run'=>true,'management_execution'=>true));
        throw new LogicException('Provider override falsely admitted');
    } catch (RuntimeException $error) {
        bridge_assert(str_contains($error->getMessage(),'overridden native scheduling or storage'),'Unexpected provider override denial: '.$error->getMessage());
    }
    bridge_assert($before===\Webactueel\WordPressConnector\Support\Fingerprint::make(_get_cron_array()),'Provider override denial mutated native cron map');
    ob_end_clean();
    echo 'NATIVE_CRON_PROVIDER_OVERRIDE '.json_encode($hooks,JSON_THROW_ON_ERROR).PHP_EOL;
    echo "PASS: actual provider cron override denied before native mutation\n";
    exit(0);
}

// Actual WordPress outbound requests, signed by the native site key, traverse
// a private pipe. Every other network request fails except exact loopback health.
add_filter('pre_http_request',static function($pre,array $args,string $url) use($origin) {
    if ($url==='http://127.0.0.1:18765/') return $pre;
    if ($url===$origin.'/') return wp_remote_get('http://127.0.0.1:18765/',array('headers'=>array('Host'=>'wordpress.test'),'timeout'=>5,'redirection'=>0));
    if (!preg_match('#^'.preg_quote(Protocol::audience(),'#').'/wordpress/outbound/(?:read/(?:poll|result|revoke)|management-read/(?:announce|connect|poll|result|revoke))$#D',$url)) return new WP_Error('fixture_no_external_http');
    bridge_emit(array('wire'=>array('url'=>$url,'headers'=>$args['headers'],'body'=>$args['body'])));
    $reply=bridge_input();if(!isset($reply['status'],$reply['headers'],$reply['body']))throw new RuntimeException('Malformed private wire response');
    return array('headers'=>$reply['headers'],'body'=>$reply['body'],'response'=>array('code'=>$reply['status'],'message'=>'Private fixture wire'),'cookies'=>array(),'filename'=>null);
},99,3);
add_filter('pre_wp_mail','__return_true');
$serverPublic=(string)getenv('WPC_PRIVATE_NATIVE_SERVER_PUBLIC');bridge_assert(Client::prepare_keys($serverPublic),'Actual native encrypted key preparation failed');
list($siteKey,$serverKey)=Client::configured_keys();bridge_assert(ReadGrant::approve($siteKey,$serverKey),'Actual native read consent failed');$localRead=ReadGrant::current($siteKey,$serverKey);
$public=sodium_bin2base64(sodium_crypto_sign_publickey_from_secretkey($siteKey),SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
bridge_emit(array('ready'=>true,'site_public'=>$public,'catalog'=>251));
$slug='wpconnector-private-chain-fixture';$file=$slug.'/fixture.php';$path=WP_PLUGIN_DIR.'/'.$slug;$zip=$root.'/../wpconnector-private-chain-fixture.zip';$package='https://native-ci-fixture.invalid/plugin-v2.zip';
bridge_assert(!file_exists($path)&&!file_exists($zip),'Refusing existing test fixture paths');
$state=static function()use($path,$file):array{
    wp_clean_plugins_cache(true);$plugins=get_plugins();$manifest=array();
    $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    foreach($entries as $entry){$name=str_replace(DIRECTORY_SEPARATOR,'/',substr($entry->getPathname(),strlen($path)+1));if($entry->isLink()||(!$entry->isFile()&&!$entry->isDir()))throw new RuntimeException('Unexpected fixture entry');$manifest[$name]=$entry->isDir()?'directory':hash_file('sha256',$entry->getPathname());}
    ksort($manifest);
    return array('version'=>$plugins[$file]['Version']??null,'active'=>is_plugin_active($file),'manifest'=>$manifest,'tree'=>hash('sha256',json_encode($manifest,JSON_THROW_ON_ERROR)));
};
$booted=false;$revoked=false;
try {
    while (($cmd=bridge_input())) {
        switch ($cmd['cmd']??'') {
            case 'proof':
                $proof=Enrollment::proof($cmd['challenge'],$localRead,$siteKey,$serverKey);bridge_assert(is_array($proof),'Actual native signed enrollment proof failed');bridge_emit(array('result'=>$proof));break;
            case 'bind':
                $binding=$cmd['binding'];bridge_assert(Client::remember_binding($localRead,$binding,$siteKey,$serverKey),'Actual native binding persistence failed');
                bridge_assert(Client::start($localRead,$binding,$siteKey,$serverKey),'Actual signed native connection start failed');
                $selected=array('connector.actions','connector.batch','site.identity.update','settings.update','settings.inspect','theme_mod.remove','filesystem.create_text','filesystem.write_text','filesystem.delete_text','role.create','role.update','role.delete','cron.schedule','cron.delete','plugin.list','plugin.update','recovery.issue','recovery.verify','recovery.restore');
                wp_set_current_user(0);bridge_assert(!Grant::approve($registry,$selected),'Anonymous native grant incorrectly accepted');wp_set_current_user((int)$owner->ID);
                bridge_assert(!Grant::catalog($registry)['settings.restore']['eligible']&&!in_array('settings.restore',Grant::bulk_selection($registry)['actions'],true)&&!Grant::approve($registry,array('settings.restore')),'Rollback-only settings.restore cannot be selected as standalone grant');
                bridge_assert(null===Grant::authorization($registry,'plugin.update')&&Grant::approve($registry,$selected),'Actual exact native owner grant failed');
                $epoch=Grant::revocation_epoch();bridge_assert(strlen($epoch)===64&&null===Grant::authorization($registry,'plugin.delete'),'Native grant scope invalid');
                bridge_assert(Management::synchronize($registry,false),'Signed native local grant announcement failed');
                bridge_assert(null===Grant::authorization($registry,'theme_mod.update'),'Logo restore should require exact remove source grant, not generic update permission');
                delete_option('WPLANG');
                try {
                    $registry->execute('settings.update',array('fields'=>array('WPLANG'=>'en_US')),array('dry_run'=>true,'management_execution'=>true));
                    throw new LogicException('Absent persisted setting was allowed');
                } catch (RuntimeException $error) {
                    bridge_assert(str_contains($error->getMessage(),'existing persisted row')||str_contains($error->getMessage(),'active option filters'),'Unexpected absent-field failure');
                }
                global $wpdb;bridge_assert(null===$wpdb->get_var($wpdb->prepare('SELECT option_id FROM %i WHERE option_name = %s',$wpdb->options,'WPLANG')),'Absent setting mutated during preview');
                set_theme_mod('custom_logo',0);
                bridge_assert(array_key_exists('custom_logo',get_theme_mods()),'Native fixture custom_logo before-state missing');
                bridge_assert(class_exists('ZipArchive')&&wp_mkdir_p($path),'Unable to create disposable plugin target');
                file_put_contents($path.'/fixture.php',"<?php\n/*\nPlugin Name: Private Chain Fixture\nVersion: 1.0.0\n*/\n");file_put_contents($path.'/proof.txt',"original fixture bytes\n");
                foreach(array(
                    array('filesystem.create_text',array('path'=>$slug.'/bad.txt','content'=>'x')),
                    array('filesystem.create_text',array('path'=>'wp-content/plugins/'.$slug.'/bad.php','content'=>'x')),
                    array('filesystem.write_text',array('path'=>'wp-content/plugins/'.$slug.'/proof.txt','content'=>'no','expected_sha256'=>str_repeat('0',64))),
                    array('filesystem.delete_text',array('path'=>'wp-content/plugins/'.$slug.'/proof.txt','expected_sha256'=>hash_file('sha256',$path.'/proof.txt'),'_file_restore'=>array())),
                )as$negative){
                    try{$registry->execute($negative[0],$negative[1],array('dry_run'=>true,'management_execution'=>true));throw new LogicException('Unsafe managed file preview was allowed');}
                    catch(RuntimeException $error){bridge_assert(strlen($error->getMessage())>0,'Missing managed failure');}
                }
                bridge_assert(hash_file('sha256',$path.'/proof.txt')===hash('sha256',"original fixture bytes\n")&&!file_exists($path.'/bad.php'),'Unsafe preview changed fixture');
                $archive=new ZipArchive();bridge_assert($archive->open($zip,ZipArchive::CREATE|ZipArchive::EXCL)===true,'Unable to create isolated update package');
                $archive->addFromString($file,"<?php\n/*\nPlugin Name: Private Chain Fixture\nVersion: 2.0.0\n*/\n");$archive->addFromString($slug.'/proof.txt',"updated fixture bytes\n");$archive->close();
                add_filter('pre_site_transient_update_plugins',static function()use($file,$slug,$package){return (object)array('response'=>array($file=>(object)array('plugin'=>$file,'slug'=>$slug,'new_version'=>'2.0.0','package'=>$package,'url'=>'https://native-ci-fixture.invalid/')),'last_checked'=>time(),'checked'=>array($file=>'1.0.0'));});
                add_filter('upgrader_pre_download',static function($reply,$url,$upgrader)use($package,$zip){
                    if ($url!==$package||!$upgrader instanceof Plugin_Upgrader)return new WP_Error('fixture_package_denied');
                    $copy=wp_tempnam('private-chain-fixture.zip');if(!$copy||!copy($zip,$copy))return new WP_Error('fixture_package_copy_failed');return $copy;
                },10,3);
                add_filter('wp_doing_cron','__return_true');$booted=true;bridge_emit(array('result'=>array('binding'=>Client::scheduled_binding($siteKey,$serverKey),'epoch'=>$epoch,'active'=>array_keys(Grant::approved_actions($registry)),'state'=>$state())));break;
            case 'tick':
                bridge_assert($booted&&!$revoked,'Fixture not connected');wp_set_current_user(0);Management::tick($registry,$runner);bridge_assert(get_current_user_id()===0,'Native owner identity leaked after lease');wp_set_current_user((int)$owner->ID);bridge_emit(array('result'=>$state()));break;
            case 'state':bridge_assert($booted,'Fixture not initialized');bridge_emit(array('result'=>$state()));break;
            case 'settings_state':
                bridge_assert($booted,'Fixture not initialized');
                $observed=$registry->execute('settings.inspect',array(),array('dry_run'=>true));
                bridge_assert(is_array($observed['fields']??null)&&is_string($observed['fingerprint']??null),'Native settings readback unavailable');
                global $wpdb;$presence=array();foreach(array_keys($observed['fields']) as $field){$presence[$field]=null!==$wpdb->get_var($wpdb->prepare('SELECT option_id FROM %i WHERE option_name = %s',$wpdb->options,$field));}
                bridge_emit(array('result'=>array('fingerprint'=>$observed['fingerprint'],'description_sha256'=>hash('sha256',(string)get_option('blogdescription','')),'presence_sha256'=>hash('sha256',json_encode($presence,JSON_THROW_ON_ERROR)),'posts_per_page'=>(string)get_option('posts_per_page'))));break;
            case 'effective_option_probe':
                bridge_assert($booted,'Fixture not initialized');$name='webactueel_native_qa_effective_scalar';$verifier=\Webactueel\WordPressConnector\Support\OptionStorage::class;
                bridge_assert(null===$verifier::effective_scalar_state($name),'Synthetic effective-option target already exists');
                bridge_assert(add_option($name,'fixture original','',false),'Synthetic effective-option seed failed');
                try {
                    $before=$verifier::effective_scalar_state($name);
                    bridge_assert($before===array('value'=>'fixture original','effective_autoload'=>false,'raw_token_verified'=>false,'exact_recovery_supported'=>false),'Initial native effective observation wrong');
                    bridge_assert(update_option($name,'fixture changed',true),'Native value+autoload mutation failed');
                    $updated=$verifier::effective_scalar_state($name);
                    bridge_assert($updated===array('value'=>'fixture changed','effective_autoload'=>true,'raw_token_verified'=>false,'exact_recovery_supported'=>false),'Updated native effective observation wrong');
                    bridge_assert(false===update_option($name,'fixture changed',false)&&$updated===$verifier::effective_scalar_state($name),'Unchanged-value native update must not claim autoload-only mutation');
                    bridge_assert(update_option($name,'fixture original',false),'Native value+autoload restore failed');
                    $restored=$verifier::effective_scalar_state($name);bridge_assert($before===$restored,'Native effective restore observation differs');
                } finally {
                    bridge_assert(delete_option($name),'Synthetic effective-option cleanup failed');
                }
                bridge_assert(null===$verifier::effective_scalar_state($name),'Synthetic effective-option absence not restored');
                bridge_emit(array('result'=>array('before'=>$before,'updated'=>$updated,'restored'=>$restored,'absent_after_cleanup'=>true)));break;
            case 'cron_state':
                bridge_assert($booted,'Fixture not initialized');$map=_get_cron_array();$times=array();
                foreach($map as $time=>$hooks)if(isset($hooks['webactueel_native_qa_cron'][md5(serialize(array('fixture')))]))$times[]=(int)$time;
                sort($times);bridge_emit(array('result'=>array('times'=>$times,'map_sha256'=>\Webactueel\WordPressConnector\Support\Fingerprint::make($map))));break;
            case 'cron_seed':
                bridge_assert($booted&&!wp_get_scheduled_event('webactueel_native_qa_cron',array('fixture')),'Synthetic cron fixture already exists');
                $when=time()+3*DAY_IN_SECONDS;bridge_assert(true===wp_schedule_single_event($when,'webactueel_native_qa_cron',array('fixture'),true),'Synthetic cron fixture creation failed');
                $beforeCron=\Webactueel\WordPressConnector\Support\Fingerprint::make(_get_cron_array());
                $override=static function($value){return $value;};
                add_filter('pre_update_option_cron',$override);
                try {
                    $registry->execute('cron.schedule',array('hook'=>'webactueel_native_qa_cron','args'=>array('fixture'),'timestamp'=>$when+3600),array('dry_run'=>true,'management_execution'=>true));
                    throw new LogicException('Overridden native cron storage falsely admitted');
                } catch(RuntimeException $error) {
                    bridge_assert(str_contains($error->getMessage(),'overridden native scheduling or storage'),'Unexpected override denial: '.$error->getMessage());
                } finally {
                    remove_filter('pre_update_option_cron',$override);
                }
                bridge_assert($beforeCron===\Webactueel\WordPressConnector\Support\Fingerprint::make(_get_cron_array()),'Override denial changed native cron state');
                try{$registry->execute('cron.schedule',array('hook'=>'webactueel_native_qa_cron','args'=>array('fixture'),'timestamp'=>time()+100),array('dry_run'=>true,'management_execution'=>true));throw new LogicException('Near-time cron falsely admitted');}
                catch(RuntimeException $error){bridge_assert(str_contains($error->getMessage(),'recovery window'),'Unexpected near-time cron denial: '.$error->getMessage());}
                bridge_emit(array('result'=>$when));break;
            case 'cron_cleanup':
                bridge_assert($booted&&1===wp_clear_scheduled_hook('webactueel_native_qa_cron',array('fixture'),true),'Synthetic cron fixture cleanup failed');bridge_emit(array('result'=>true));break;
            case 'role_state':
                bridge_assert($booted,'Fixture not initialized');$map=wp_roles()->roles;$entry=$map['webactueel_native_qa_role']??null;
                bridge_emit(array('result'=>array('entry'=>$entry,'map_sha256'=>\Webactueel\WordPressConnector\Support\Fingerprint::make($map),'administrator_present'=>isset($map['administrator']))));break;
            case 'role_seed':
                bridge_assert($booted&&add_role('webactueel_native_qa_role','Disposable role',array('read'=>true)) instanceof WP_Role,'Disposable role fixture already exists');
                try{$registry->execute('role.update',array('role'=>'administrator','remove'=>array('manage_options')),array('dry_run'=>true,'management_execution'=>true));throw new LogicException('Core administrator role falsely admitted');}
                catch(RuntimeException $error){bridge_assert(str_contains($error->getMessage(),'non-core role blueprint'),'Unexpected administrator role denial');}
                $holder=wp_insert_user(array('user_login'=>'webactueel-role-holder-fixture','user_pass'=>wp_generate_password(24,true,true),'user_email'=>'holder@example.invalid','role'=>'webactueel_native_qa_role'));
                bridge_assert(is_int($holder)&&$holder>0,'Synthetic role holder setup failed');
                try{$registry->execute('role.delete',array('role'=>'webactueel_native_qa_role'),array('dry_run'=>true,'management_execution'=>true));throw new LogicException('Assigned role falsely admitted');}
                catch(RuntimeException $error){bridge_assert(str_contains($error->getMessage(),'assigned users'),'Unexpected assigned role denial');}
                require_once ABSPATH.'wp-admin/includes/user.php';bridge_assert(wp_delete_user($holder),'Synthetic role holder cleanup failed');
                bridge_emit(array('result'=>true));break;
            case 'role_cleanup':
                bridge_assert($booted&&get_role('webactueel_native_qa_role') instanceof WP_Role,'Disposable role fixture missing');remove_role('webactueel_native_qa_role');bridge_emit(array('result'=>true));break;
            case 'file_state':
                bridge_assert($booted,'Fixture not initialized');$candidate=$path.'/managed.txt';clearstatcache(true,$candidate);
                $f=is_file($candidate)?stat($candidate):null;
                bridge_emit(array('result'=>is_array($f)?array('exists'=>true,'sha256'=>hash_file('sha256',$candidate),'mode'=>$f['mode']&07777,'uid'=>$f['uid'],'gid'=>$f['gid']):array('exists'=>false)));break;
            case 'file_seed':
                bridge_assert($booted&&!file_exists($path.'/managed.txt'),'Disposable file fixture already exists');
                file_put_contents($path.'/managed.txt',"native fixture original\n");chmod($path.'/managed.txt',defined('FS_CHMOD_FILE')?FS_CHMOD_FILE:0644);bridge_emit(array('result'=>true));break;
            case 'file_cleanup':
                bridge_assert($booted&&is_file($path.'/managed.txt'),'Disposable file fixture missing');
                unlink($path.'/managed.txt');bridge_emit(array('result'=>true));break;
            case 'theme_state':
                bridge_assert($booted,'Fixture not initialized');$mods=get_theme_mods();
                $current=array('theme'=>get_stylesheet(),'present'=>is_array($mods)&&array_key_exists('custom_logo',$mods),'value'=>$mods['custom_logo']??null);
                bridge_emit(array('result'=>$current));break;
            case 'revoke':wp_set_current_user((int)$owner->ID);bridge_assert(Management::revoke()==='revoked'&&null===Grant::authorization($registry,'plugin.update'),'Actual native signed revoke failed');$revoked=true;bridge_emit(array('result'=>$state()));break;
            case 'finish':bridge_emit(array('result'=>true));break 2;
            default:throw new RuntimeException('Unknown private fixture command');
        }
    }
} finally {
    // Only the test plugin and authored ZIP; the isolated DB is discarded by CI.
    if (is_dir($path)&&basename($path)===$slug) { foreach(array('fixture.php','proof.txt','managed.txt')as$n) if(is_file($path.'/'.$n))unlink($path.'/'.$n);@rmdir($path); }
    if(is_file($zip))unlink($zip);
    if(ob_get_level()>0)ob_end_clean();
}
