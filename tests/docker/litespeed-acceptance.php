<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_LITESPEED_QA')!=='1')exit(2);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/vhosts/localhost/html/wp-load.php';
if(get_bloginfo('name')!=='Webactueel LiteSpeed Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid'||DB_NAME!=='waqa'||is_multisite())exit(3);
wp_set_current_user(1);
if(!defined('LSCWP_V')||(string)LSCWP_V!=='7.9.5'||!defined('COWBOY_MCP_VERSION'))exit(4);
$passed=[];$keys=[];$ids=[];$failure=null;
function qa(bool $ok,string $name):void{
 global $passed;if(!$ok)throw new RuntimeException($name);$passed[]=$name;
}
function request(string $path,?string $key=null,?array $payload=null):array{
 $headers=[];$h=['Host: qa.invalid','Accept-Encoding: identity'];
 if($payload!==null)$h=array_merge($h,['Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-11-25','Authorization: Bearer '.$key]);
 else $h[]='Accept: text/html';
 $ch=curl_init('http://127.0.0.1'.$path);
 curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>20,CURLOPT_HEADERFUNCTION=>static function($c,$line)use(&$headers){if(str_contains($line,':')){[$k,$v]=explode(':',$line,2);$headers[strtolower(trim($k))]=trim($v);}return strlen($line);}]);
 if($payload!==null){curl_setopt($ch,CURLOPT_POST,true);curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload,JSON_THROW_ON_ERROR));}
 $body=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$ms=curl_getinfo($ch,CURLINFO_TOTAL_TIME)*1000;curl_close($ch);
 if(!is_string($body))throw new RuntimeException('HTTP transport failed');
 return ['http'=>$http,'body'=>$body,'cache'=>strtolower($headers['x-litespeed-cache']??''),'control'=>$headers['x-litespeed-cache-control']??'','ms'=>$ms,'bytes'=>strlen($body)];
}
function toolcall(string $key,string $name,array $args=[]):array{
 $r=request('/?rest_route=/cowboy-mcp/v1/endpoint',$key,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>(object)$args]]);
 $j=json_decode($r['body'],true);if(!is_array($j))foreach(explode("\n",$r['body'])as $line)if(str_starts_with($line,'data: ')){$j=json_decode(substr($line,6),true);if(is_array($j)&&isset($j['id']))break;}
 $result=$j['result']??[];$data=json_decode($result['content'][0]['text']??'',true);
 return ['ok'=>$r['http']===200&&isset($j['result'])&&empty($result['isError']),'data'=>is_array($data)?$data:[],'cached'=>$r['cache']==='hit'];
}
function key_for(string $label,array $scope=[]):string{global $keys;$g=Cowboy_MCP_Auth::generate_key($label,$scope);$keys[]=$g['id'];return $g['key'];}
function fixture(string $label):array{
 global $ids;$marker='WAQA_LS_'.strtoupper($label).'_'.bin2hex(random_bytes(6));
 $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'QA '.$label,'post_name'=>'wa-ls-'.strtolower($label).'-'.bin2hex(random_bytes(4)),'post_content'=>$marker],true);
 if(is_wp_error($id)||!$id)throw new RuntimeException('Fixture creation failed');$ids[]=(int)$id;
 return ['id'=>(int)$id,'path'=>wp_parse_url(get_permalink($id),PHP_URL_PATH),'old'=>$marker,'new'=>$marker.'_UPDATED'];
}
function content_is(array $r,string $marker):bool{return $r['http']===200&&str_contains($r['body'],$marker);}
function old_is(array $r,array $f):bool{return content_is($r,$f['old'])&&!str_contains($r['body'],$f['new']);}
function hit(array $r):bool{return $r['cache']==='hit';}
function warm(array $f,string $label):array{
 $first=request($f['path']);echo 'LITESPEED_WARM_DIAG '.json_encode(['label'=>$label,'http'=>$first['http'],'cache'=>$first['cache'],'control'=>$first['control'],'bytes'=>$first['bytes'],'old'=>old_is($first,$f)],JSON_THROW_ON_ERROR).PHP_EOL;
 qa(old_is($first,$f),$label.'_first_content');
 $second=request($f['path']);qa(hit($second)&&old_is($second,$f),$label.'_real_server_hit');return $second;
}
function mutate(array $f):void{global $wpdb;qa($wpdb->update($wpdb->posts,['post_content'=>$f['new']],['ID'=>$f['id']],['%s'],['%d'])===1,'fixture_database_update_'.$f['id']);}
try{
 $owner=key_for('Disposable LiteSpeed owner');$ro=key_for('Disposable LiteSpeed reader',['mode'=>'read_only']);
 $p=toolcall($ro,'wp_cache_get_provider');qa($p['ok']&&!$p['cached']&&($p['data']['provider']??'')==='litespeed'&&($p['data']['version']??'')==='7.9.5','native_provider_identity');
 $settings=toolcall($ro,'wp_cache_get_settings');$flags=$settings['data']['settings']??[];qa($settings['ok']&&!$settings['cached']&&is_array($flags)&&count(array_filter($flags,'is_bool'))===count($flags),'native_settings_safe_projection');
 echo 'LITESPEED_SETTINGS_FLAGS '.json_encode($flags,JSON_THROW_ON_ERROR).PHP_EOL;
 qa(($flags['cache']??null)===true&&($flags['cache-priv']??null)===false,'native_settings_exact_cache_flags');
 $conf=\LiteSpeed\Conf::get_instance();
 $policy=['all_pages'=>$conf->conf('purge-post_p',true),'recent_post_pages'=>$conf->conf('purge-post_pwrp',true)];
 echo 'LITESPEED_STRICT_POLICY '.json_encode($policy,JSON_THROW_ON_ERROR).PHP_EOL;
 qa(in_array($policy['all_pages'],[0,'0',false,''],true)&&in_array($policy['recent_post_pages'],[0,'0',false,''],true),'native_strict_scope_fixture_config');
 $a=fixture('target');$b=fixture('unrelated');$home=fixture('home');update_option('show_on_front','page');update_option('page_on_front',$home['id']);$home['path']='/';
 warm($a,'target');warm($b,'unrelated');warm($home,'home');
 foreach([$a,$b,$home] as $f)mutate($f);
 $denied=toolcall($ro,'wp_cache_flush',['scope'=>'all','confirm'=>true,'dry_run'=>false]);
 qa(!$denied['ok']&&hit(request($a['path']))&&old_is(request($a['path']),$a),'read_only_purge_denied');
 $samples=[];for($i=0;$i<10;$i++){$r=request($a['path']);qa(hit($r)&&old_is($r,$a),'real_hit_sample_'.$i);$samples[]=$r['ms'];}
 $p=toolcall($owner,'wp_cache_flush',['scope'=>'post','post_id'=>$a['id'],'confirm'=>true,'dry_run'=>false]);
 qa($p['ok']&&!$p['cached']&&($p['data']['purge_dispatched']??false)===true,'target_mcp_purge_dispatch');
 $r=request($a['path']);qa(!hit($r)&&content_is($r,$a['new']),'target_purge_fresh_database_content');
 $r=request($b['path']);echo 'LITESPEED_POST_SCOPE_DIAG '.json_encode(['http'=>$r['http'],'cache'=>$r['cache'],'old'=>old_is($r,$b),'new'=>content_is($r,$b['new'])],JSON_THROW_ON_ERROR).PHP_EOL;qa(hit($r)&&old_is($r,$b),'unrelated_cache_preserved');
 // Related-home invalidation can complete between the first two requests.
 // Establish a repeatable known cache hit before independently testing home
 // purge; never accept an unknown body or infer the marker from a cache miss.
 $variant=null;$previous=null;$observed=[];
 $deadline=microtime(true)+5.0;
 for($i=0;$i<30&&microtime(true)<$deadline;$i++){
   $r=request('/');
   $seen=content_is($r,$home['new'])?'updated':(old_is($r,$home)?'original':null);
   $observed[]=['http'=>$r['http'],'cache'=>$r['cache'],'variant'=>$seen,'control'=>$r['control']];
   if(hit($r)&&$seen!==null&&$previous===$seen){$variant=$seen;break;}
   $previous=hit($r)?$seen:null;
   usleep(100000);
 }
 echo 'LITESPEED_HOME_REWARM_DIAG '.json_encode($observed,JSON_THROW_ON_ERROR).PHP_EOL;
 qa($variant!==null,'home_cached_before_home_scope');
 // Keep the previous marker exact, including distinguishing its _UPDATED
 // suffix when the server still holds the original content.
 $previousHome=$home;
 $home['old']=$variant==='updated'?$home['new']:$home['old'];
 $home['new']='WAQA_LS_HOME2_'.bin2hex(random_bytes(6));
 mutate($home);
 $r=request('/');
 qa(hit($r)&&old_is($r,$home)&&($variant==='updated'||!content_is($r,$previousHome['new'])),'home_stale_hit_before_explicit_purge');
 $p=toolcall($owner,'wp_cache_flush',['scope'=>'home','confirm'=>true,'dry_run'=>false]);
 qa($p['ok']&&($p['data']['purge_dispatched']??false)===true,'home_mcp_purge_dispatch');
 $r=request('/');qa(!hit($r)&&content_is($r,$home['new']),'home_purge_fresh_database_content');
 $r=request($b['path']);qa(hit($r)&&old_is($r,$b),'home_purge_preserves_unrelated');
 $p=toolcall($owner,'wp_cache_flush',['scope'=>'all','confirm'=>true,'dry_run'=>false]);
 qa($p['ok']&&($p['data']['purge_dispatched']??false)===true,'all_mcp_purge_dispatch');
 $r=request($b['path']);qa(!hit($r)&&content_is($r,$b['new']),'all_purge_fresh_database_content');
 sort($samples,SORT_NUMERIC);
 echo 'LITESPEED_METRICS '.json_encode(['hits'=>count($samples),'hit_p50_ms'=>round(($samples[4]+$samples[5])/2,3),'hit_p95_ms'=>round($samples[9],3),'plugin'=>LSCWP_V,'php'=>PHP_VERSION,'wordpress'=>get_bloginfo('version'),'server_cache_header'=>'hit'],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){$failure=get_class($e).':'.$e->getMessage();}
finally{foreach($keys as $id)Cowboy_MCP_Auth::revoke_key($id);update_option('show_on_front','posts');update_option('page_on_front',0);foreach($ids as $id)wp_delete_post($id,true);}
echo 'LITESPEED_RESULT '.json_encode(['checks_passed'=>count($passed),'passed'=>$passed,'failure'=>$failure,'scope'=>'disposable OpenLiteSpeed server only'],JSON_THROW_ON_ERROR).PHP_EOL;
exit($failure===null?0:1);
