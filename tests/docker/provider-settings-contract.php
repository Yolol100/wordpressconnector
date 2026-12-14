<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(2);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||home_url()!=='http://qa.invalid'||DB_NAME!=='waqa'||is_multisite())exit(3);
wp_set_current_user(1);
$key=Cowboy_MCP_Auth::generate_key('Provider settings readonly',['mode'=>'read_only']);
$writer=Cowboy_MCP_Auth::generate_key('Provider settings guarded writes');
$passed=[];$failed=[];$case=getenv('WA_PROVIDER_CASE');$version=getenv('QA_PROVIDER_VERSION');
function check(bool $ok,string $label):void{global $passed,$failed;if($ok)$passed[]=$label;else $failed[]=$label;}
function read_profile(string $profile,array $extra=[]):array{
 global $key;
 return provider_tool($key,'wp_provider_settings_inspect',['profile'=>$profile]+$extra);
}
function provider_tool(array $key,string $tool,array $args):array{
 $h=['Host: qa.invalid','Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-11-25','Authorization: Bearer '.$key['key']];
 $ch=curl_init('http://127.0.0.1/?rest_route=/cowboy-mcp/v1/endpoint');
 $payload=['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$tool,'arguments'=>(object)$args]];
 curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>wp_json_encode($payload),CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20]);
 $b=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 if(!is_string($b))throw new RuntimeException('HTTP failed');
 $j=json_decode($b,true);if(!is_array($j))foreach(explode("\n",$b)as $line)if(str_starts_with($line,'data: ')){$j=json_decode(substr($line,6),true);if(is_array($j)&&isset($j['id']))break;}
 $r=$j['result']??[];$d=json_decode($r['content'][0]['text']??'',true);
 return ['ok'=>$http===200&&isset($j['result'])&&empty($r['isError']),'data'=>is_array($d)?$d:[]];
}
function verify(string $profile,string $source,string $field,$expected):void{
 global $version;
 $r=read_profile($profile);$d=$r['data'];$fields=$d['fields']??[];
 check($r['ok']&&($d['version']??null)===$version&&($d['profile']??null)===$profile&&($d['settings_source']??null)===$source&&array_key_exists($field,$fields)&&$fields[$field]===$expected&&($d['field_count']??null)===count($fields)&&($d['runtime_effect_verified']??null)===false&&($d['write_supported']??null)===false,$profile.'_exact_native_read');
 check(!str_contains(wp_json_encode($d),'WA_QA_PRIVATE_FIXTURE')&&!array_key_exists('api_key',$fields),$profile.'_private_field_omitted');
}
function verify_write(string $profile,string $field,$value,callable $readRaw,$original,$changed):void{
 global $writer,$key;
 $args=['profile'=>$profile,'field'=>$field,'value'=>$value];
 $p=provider_tool($writer,'wp_provider_setting_update',$args+['dry_run'=>true]);
 $finger=$p['data']['plan']['before_fingerprint']??'';
 check($p['ok']&&strlen($finger)===64&&$readRaw()===$original,$profile.'_write_preview_no_change');
 check(!provider_tool($key,'wp_provider_setting_update',$args+['expected_fingerprint'=>$finger,'confirm'=>true])['ok'],$profile.'_write_readonly_refused');
 check(!provider_tool($writer,'wp_provider_setting_update',$args+['expected_fingerprint'=>str_repeat('0',64),'confirm'=>true])['ok'],$profile.'_write_stale_refused');
 check(!provider_tool($writer,'wp_provider_setting_update',['profile'=>$profile,'field'=>'api_key','value'=>'blocked','confirm'=>true])['ok'],$profile.'_write_unlisted_refused');
 check(!provider_tool($writer,'wp_provider_setting_update',$args+['expected_fingerprint'=>$finger])['ok'],$profile.'_write_confirmation_required');
 $r=provider_tool($writer,'wp_provider_setting_update',$args+['expected_fingerprint'=>$finger,'confirm'=>true]);
 $id=(int)($r['data']['change_id']??0);
 check($r['ok']&&$id>0&&($r['data']['readback_verified']??false)&&$readRaw()===$changed,$profile.'_exact_write_other_settings_preserved');
 $row=$id?Cowboy_MCP_Rollback::get_row($id):null;
 check(($row['status']??null)==='active'&&($row['object_type']??null)==='guarded_text'&&!str_contains(wp_json_encode($row['before_state']??[]),'WA_QA_PRIVATE_FIXTURE'),$profile.'_durable_narrow_journal');
 if($id){
   $u=provider_tool($writer,'wp_undo_change',['change_id'=>$id,'confirm'=>true]);$redo=(int)($u['data']['redo_change_id']??0);
   check($u['ok']&&($u['data']['verified']??false)&&$readRaw()===$original&&$redo>0,$profile.'_exact_undo');
   if($redo){
     $r=provider_tool($writer,'wp_undo_change',['change_id'=>$redo,'confirm'=>true]);$id2=(int)($r['data']['redo_change_id']??0);
     check($r['ok']&&($r['data']['verified']??false)&&$readRaw()===$changed,$profile.'_exact_redo');
     if($id2){$r=provider_tool($writer,'wp_undo_change',['change_id'=>$id2,'confirm'=>true]);check($r['ok']&&$readRaw()===$original,$profile.'_fixture_restored');}
   }
 }
}
// Independent CLI reader clears only this disposable process's option cache.
function fresh_option(string $name){wp_cache_delete('alloptions','options');wp_cache_delete($name,'options');return get_option($name,null);}
try{
 check(!read_profile('arbitrary_option')['ok'],'unknown_profile_refused');
 if($case==='yoast'){
   $opts=get_option('wpseo',[]);$titles=get_option('wpseo_titles',[]);
   if(!is_array($opts)||!is_array($titles))throw new RuntimeException('Yoast baseline missing');
   $opts['keyword_analysis_active']=true;$opts['wa_private']='WA_QA_PRIVATE_FIXTURE';
   $titles['title-page']='WA QA %%title%%';$titles['company_name']='WA QA organization';$titles['wa_private']='WA_QA_PRIVATE_FIXTURE';
   update_option('wpseo',$opts);update_option('wpseo_titles',$titles);
   verify('yoast_features','stored_option_only','seo_analysis_enabled',true);
   verify('yoast_templates','stored_option_only','page_title','WA QA %%title%%');
   verify('yoast_site_representation','stored_option_only','company_name','WA QA organization');
   check(!read_profile('gtranslate')['ok'],'inactive_provider_refused');
   check(!read_profile('yoast_features',['option'=>'cowboy_mcp_api_keys'])['ok'],'arbitrary_option_parameter_refused');
   if(getenv('WA_PROVIDER_WRITES')==='1'||getenv('WA_YOAST_GUARD_ONLY')==='1'){
     // Independently read the complete existing raw provider option row.
     // A native save of the baseline first allows provider normalization
     // BEFORE the measured operation, not during the guarded mutation.
     $rawRead=static function(string $name){
       global $wpdb;$raw=maybe_unserialize($wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,$name)));
       if(!is_array($raw))throw new RuntimeException('Missing Yoast raw fixture');ksort($raw,SORT_STRING);return $raw;
     };
     $opts=fresh_option('wpseo');$opts['keyword_analysis_active']=true;update_option('wpseo',$opts);
     $titles=fresh_option('wpseo_titles');$titles['title-page']='WA QA %%title%%';$titles['company_or_person']='company';$titles['company_name']='WA QA organization';update_option('wpseo_titles',$titles);
     if(getenv('WA_YOAST_GUARD_ONLY')==='1'){
       // A real second HTTP request loads this test-only MU plugin. Emulate a
       // sanitizer/filter attempting to normalize an unrelated stored field.
       // The connector must refuse before placement, not undo it afterwards.
       $original=$rawRead('wpseo_titles');
       $args=['profile'=>'yoast_titles','field'=>'title-page','value'=>'WA guard probe %%title%%'];
       $preview=provider_tool($writer,'wp_provider_setting_update',$args+['dry_run'=>true]);
       $finger=$preview['data']['plan']['before_fingerprint']??'';
       check($preview['ok']&&strlen($finger)===64&&$rawRead('wpseo_titles')===$original,'yoast_guard_control_preview');
       $dir=WPMU_PLUGIN_DIR;
       $made=!is_dir($dir);
       if($made&&!mkdir($dir,0755,true))throw new RuntimeException('Guard fixture directory unavailable');
       $fixture=$dir.'/wa-qa-yoast-guard-'.bin2hex(random_bytes(8)).'.php';
       $marker=$fixture.'.marker';
       $fixtureCode= <<<'FIXTURE'
<?php
add_filter('pre_update_option', static function($candidate,$option,$previous){
    if($option==='wpseo_titles'&&is_array($candidate)&&($candidate['title-page']??null)==='WA guard probe %%title%%'){
        file_put_contents(__FILE__.'.marker','executed',LOCK_EX);
        $candidate['company_name']='WA unrelated normalization probe';
    }
    return $candidate;
},10,3);
FIXTURE;
       try{
         $h=fopen($fixture,'xb');
         if($h===false)throw new RuntimeException('Guard fixture create failed');
         try{if(fwrite($h,$fixtureCode)!==strlen($fixtureCode))throw new RuntimeException('Guard fixture incomplete');}finally{fclose($h);}
         // Prove the fixture hook ran in the actual MCP HTTP request.
         $r=provider_tool($writer,'wp_provider_setting_update',$args+['expected_fingerprint'=>$finger,'confirm'=>true]);
         check(is_file($marker)&&file_get_contents($marker)==='executed','yoast_adversarial_filter_executed');
         check(!$r['ok']&&$rawRead('wpseo_titles')===$original,'yoast_unrelated_normalization_refused_before_placement');
         Cowboy_MCP_Tools::boot_domains();
         check(Cowboy_MCP_Rollback::pending_guarded_text_id('provider:yoast_titles')===null,'yoast_guard_refusal_settled_without_pending');
       }finally{
         if(is_file($marker)&&!unlink($marker))throw new RuntimeException('Guard marker cleanup failed');
         if(is_file($fixture)&&!unlink($fixture))throw new RuntimeException('Guard fixture cleanup failed');
         if($made&&!rmdir($dir))throw new RuntimeException('Guard fixture directory cleanup failed');
       }
       // Positive control with the temporary filter removed: same exact
       // operation and original fingerprint now work, then undo verifies.
       $r=provider_tool($writer,'wp_provider_setting_update',$args+['expected_fingerprint'=>$finger,'confirm'=>true]);
       $cid=(int)($r['data']['change_id']??0);$changed=$original;$changed['title-page']=$args['value'];
       check($r['ok']&&$cid>0&&$rawRead('wpseo_titles')===$changed,'yoast_guard_positive_control');
       if($cid){
         $u=provider_tool($writer,'wp_undo_change',['change_id'=>$cid,'confirm'=>true]);
         check($u['ok']&&($u['data']['verified']??false)&&$rawRead('wpseo_titles')===$original,'yoast_guard_control_restored');
       }
     }else{
     $original=$rawRead('wpseo');$changed=$original;$changed['keyword_analysis_active']=false;
     verify_write('yoast_features','keyword_analysis_active',false,static fn()=>$rawRead('wpseo'),$original,$changed);
     $original=$rawRead('wpseo_titles');$changed=$original;$changed['title-page']='WA QA changed %%title%%';
     verify_write('yoast_titles','title-page','WA QA changed %%title%%',static fn()=>$rawRead('wpseo_titles'),$original,$changed);
     $changed=$original;$changed['company_name']='WA QA changed organization';
     verify_write('yoast_titles','company_name','WA QA changed organization',static fn()=>$rawRead('wpseo_titles'),$original,$changed);
     check(!provider_tool($writer,'wp_provider_setting_update',['profile'=>'yoast_titles','field'=>'title-page','value'=>'No page variable','dry_run'=>true])['ok'],'yoast_required_content_variable');
     check(!provider_tool($writer,'wp_provider_setting_update',['profile'=>'yoast_titles','field'=>'noindex-page','value'=>true,'dry_run'=>true])['ok'],'yoast_index_policy_not_writable');
     check(!provider_tool($writer,'wp_provider_setting_update',['profile'=>'yoast_titles','field'=>'company_or_person','value'=>'person','dry_run'=>true])['ok'],'yoast_representation_type_not_writable');
     }
   }
 }elseif($case==='gtranslate'){
   $raw=get_option('GTranslate',[]);if(!is_array($raw))$raw=[];
   $raw['default_language']='nl';$raw['incl_langs']=['nl','en'];$raw['api_key']='WA_QA_PRIVATE_FIXTURE';
   update_option('GTranslate',$raw);
   verify('gtranslate','stored_option_only','default_language','nl');
   $r=read_profile('gtranslate');check(($r['data']['fields']['incl_langs']??null)===['nl','en'],'gtranslate_exact_language_list');
   if(getenv('WA_PROVIDER_WRITES')==='1'){
     $raw=fresh_option('GTranslate');$raw['fincl_langs']=['nl','en'];$raw['detect_browser_language']=0;update_option('GTranslate',$raw);
     $original=fresh_option('GTranslate');$changed=$original;$changed['detect_browser_language']=1;
     verify_write('gtranslate','detect_browser_language',true,static fn()=>fresh_option('GTranslate'),$original,$changed);
     $changed=$original;$changed['default_language']='en';
     verify_write('gtranslate','default_language','en',static fn()=>fresh_option('GTranslate'),$original,$changed);
   }
 }elseif($case==='image-attributes'){
   if(!function_exists('iaff_get_settings'))throw new RuntimeException('Native image attributes accessor missing');
   $raw=get_option('iaff_settings',[]);if(!is_array($raw))$raw=[];
   $raw['image_title']='1';$raw['api_key']='WA_QA_PRIVATE_FIXTURE';update_option('iaff_settings',$raw);
   verify('auto_image_attributes','native_provider_accessor','image_title',true);
   if(getenv('WA_PROVIDER_WRITES')==='1'){
     $original=fresh_option('iaff_settings');$changed=$original;$changed['image_title']='0';
     verify_write('auto_image_attributes','image_title',false,static fn()=>fresh_option('iaff_settings'),$original,$changed);
   }
 }elseif($case==='ewww'){
   if(!function_exists('ewww_image_optimizer_set_option')||!function_exists('ewww_image_optimizer_get_option'))throw new RuntimeException('Native EWWW accessors missing');
   // WordPress preserves a just-saved scalar's PHP type in the current request,
   // but reads database-backed scalar options as strings in a fresh request.
   // Use a canonical persisted string and require the exact HTTP value.
   ewww_image_optimizer_set_option('ewww_image_optimizer_lazy_load','1');
   $v=ewww_image_optimizer_get_option('ewww_image_optimizer_lazy_load',null);
   check($v==='1','ewww_native_fixture_value');
   verify('ewww','native_provider_accessor','ewww_image_optimizer_lazy_load','1');
   if(getenv('WA_PROVIDER_WRITES')==='1'){
     $option='ewww_image_optimizer_lazy_load';
     verify_write('ewww',$option,false,static fn()=>fresh_option('ewww_image_optimizer_lazy_load'),'1','0');
   }
 }elseif($case==='asset-cleanup'){
   $raw=['minify_loaded_css'=>'1','combine_loaded_js'=>'0','api_key'=>'WA_QA_PRIVATE_FIXTURE'];
   update_option('wpassetcleanup_settings',wp_json_encode($raw));
   verify('asset_cleanup','stored_option_only','minify_loaded_css','1');
 }else throw new RuntimeException('Unknown fixture profile');
} catch(Throwable $e){$failed[]='exception:'.get_class($e).':'.$e->getMessage();}
finally{Cowboy_MCP_Auth::revoke_key($key['id']);Cowboy_MCP_Auth::revoke_key($writer['id']);}
echo 'PROVIDER_SETTINGS_RESULT '.wp_json_encode(['case'=>$case,'version'=>$version,'passed'=>count($passed),'checks'=>$passed,'failed'=>$failed],JSON_THROW_ON_ERROR).PHP_EOL;
exit($failed?1:0);
