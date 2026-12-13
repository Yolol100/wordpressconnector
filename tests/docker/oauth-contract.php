<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(1);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid')exit(3);
wp_set_current_user(1);
$checks=[];$failed=[];$codes=[];$client='';
function check($v,string $label):void{global $checks,$failed;if($v)$checks[]=$label;else $failed[]=$label;}
function request(string $route,?array $body=null,?string $bearer=null):array{
 $headers=['Host: qa.invalid','Accept: application/json, text/event-stream','Content-Type: application/json'];
 if($bearer!==null)$headers[]='Authorization: Bearer '.$bearer;
 $responseHeaders=[];
 $ch=curl_init('http://127.0.0.1/?rest_route=/cowboy-mcp/v1/'.$route);
 curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,
 CURLOPT_HEADERFUNCTION=>function($c,$line)use(&$responseHeaders){if(str_contains($line,':')){[$k,$v]=explode(':',$line,2);$responseHeaders[strtolower(trim($k))]=trim($v);}return strlen($line);}]);
 if($body!==null)curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR)]);
 $raw=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 if(!is_string($raw))throw new RuntimeException('Local HTTP transport failure');
 $data=json_decode($raw,true);
 if(!is_array($data))foreach(explode("\n",$raw)as $line){if(str_starts_with($line,'data: ')){$data=json_decode(substr($line,6),true);if(is_array($data)&&isset($data['id']))break;}}
 return ['http'=>$http,'data'=>is_array($data)?$data:[],'headers'=>$responseHeaders];
}
function exchange(array $args):array{return request('oauth/token',$args);}
function rpc(string $token,string $method,array $params=[]):array{return request('endpoint',['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>(object)$params],$token);}
function okToken(array $r):bool{return $r['http']===200&&is_string($r['data']['access_token']??null)&&is_string($r['data']['refresh_token']??null);}
function issue(string $client,string $verifier,string $redirect,?string $aud=null):string{
 global $codes;
 $c=Cowboy_MCP_OAuth::issue_authorization_code(['client_id'=>$client,'redirect_uri'=>$redirect,'user_id'=>1,
 'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),
 'code_challenge_method'=>'S256','aud'=>$aud??Cowboy_MCP_OAuth::resource_url(),'scope'=>'mcp mcp:settings']);
 $codes[]=$c;return $c;
}
function oauth_store_digest():string{
 global $wpdb;
 $values=[];
 foreach([Cowboy_MCP_OAuth::CLIENTS_OPTION,Cowboy_MCP_OAuth::TOKENS_OPTION,Cowboy_MCP_OAuth::REFRESH_OPTION] as $option){
  $values[$option]=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$option));
 }
 return hash('sha256',serialize($values));
}
function exchange_under_store_contention(array $args,string $label):array{
 global $wpdb;
 $name='|'.$wpdb->options.'|cowboy_mcp_oauth';
 $held=$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(SHA1(CONCAT(DATABASE(),%s)),0)',$name));
 if((string)$held!=='1')throw new RuntimeException('Could not hold OAuth store lock in controller');
 $before=oauth_store_digest();
 try{
  $r=exchange($args);
  check($r['http']===503&&($r['data']['error']??'')==='temporarily_unavailable',$label.'_busy');
  check(hash_equals($before,oauth_store_digest()),$label.'_store_unchanged');
  return $r;
 }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(SHA1(CONCAT(DATABASE(),%s)))',$name));}
}
global $wpdb;
$original=get_option('cowboy_mcp_settings',[]);
$redirect='http://127.0.0.1:17891/callback';
$v=bin2hex(random_bytes(32));
try{
 check(request('oauth/protected-resource')['http']===404,'oauth_off_by_default');
 $settings=$original;$settings['oauth_enabled']=true;update_option('cowboy_mcp_settings',$settings);Cowboy_MCP_Tools::forget_settings();
 $r=request('oauth/protected-resource');
 check($r['http']===200&&($r['data']['resource']??'')===Cowboy_MCP_OAuth::resource_url()&&str_contains($r['headers']['cache-control']??'','no-store'),'protected_resource_discovery');
 $registration=['client_name'=>'Disposable OAuth QA','redirect_uris'=>[$redirect]];
 Cowboy_MCP_OAuth::close_registration_window();
 check(request('oauth/register',$registration)['http']===403,'registration_closed');
 Cowboy_MCP_OAuth::open_registration_window();
 $r=request('oauth/register',['client_name'=>'Invalid fixture','redirect_uris'=>['https://untrusted.invalid/callback']]);
 check($r['http']===400,'unknown_redirect_denied');
 $r=request('oauth/register',$registration);
 $client=$r['data']['client_id']??'';
 check($r['http']===201&&is_string($client)&&$client!=='','local_registration');
 if($client==='')throw new RuntimeException('Registration dependency failed');
 Cowboy_MCP_OAuth::close_registration_window();
 // Synthetic approval only: no browser consent or real external client is asserted.
 check(Cowboy_MCP_OAuth::update_connection_scope($client,['mode'=>'read_only']),'read_only_grant_fixture');
 $args=['grant_type'=>'authorization_code','client_id'=>$client,'redirect_uri'=>$redirect,'code_verifier'=>$v];
 $args['code']=issue($client,$v,$redirect);
 $bad=$args;$bad['code_verifier']=str_repeat('x',64);
 check(exchange($bad)['http']===400,'pkce_mismatch_refused');
 $args['code']=issue($client,$v,$redirect);
 $bad=$args;$bad['redirect_uri']='http://127.0.0.1:17892/callback';
 check(exchange($bad)['http']===400,'redirect_mismatch_refused');

 // Reproduce the race deterministically: hold the exact grant lock from a
 // separate DB session while the HTTP worker tries to consume the same code.
 $args['code']=issue($client,$v,$redirect);
 $lock=hash('sha256','cowboy-oauth-code-v1:'.$wpdb->options.':'.$args['code']);
 $held=$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock));
 if((string)$held!=='1')throw new RuntimeException('Controller DB lock unavailable');
 try{
  $r=exchange($args);
  check($r['http']===503&&($r['data']['error']??'')==='temporarily_unavailable','locked_code_cannot_be_redeemed');
 }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
 $r=exchange($args);
 check(okToken($r),'code_preserved_after_contention');
 if(!okToken($r)){$args['code']=issue($client,$v,$redirect);$r=exchange($args);}
 if(!okToken($r))throw new RuntimeException('Token dependency failed');
 $at=$r['data']['access_token'];$rt=$r['data']['refresh_token'];
 check(($r['data']['scope']??null)==='mcp'&&str_contains($r['headers']['cache-control']??'','no-store'),'scope_clamped_and_no_store');
 check(exchange($args)['http']===400,'authorization_code_single_use');
 // A busy common store must leave a new code and all durable token rows unchanged.
 $args['code']=issue($client,$v,$redirect);
 $locked=exchange_under_store_contention($args,'authorization_store_contention');
 $retry=exchange($args);
 check(okToken($retry),'authorization_store_retry');
 if(okToken($retry)){$at=$retry['data']['access_token'];$rt=$retry['data']['refresh_token'];}
 elseif(okToken($locked)){$at=$locked['data']['access_token'];$rt=$locked['data']['refresh_token'];}
 $r=rpc($at,'initialize',['protocolVersion'=>'2025-11-25','capabilities'=>(object)[],'clientInfo'=>['name'=>'OAuth QA','version'=>'1']]);
 check($r['http']===200&&isset($r['data']['result']),'oauth_mcp_initialize');
 $r=rpc($at,'tools/list');
 $gateway=array_column($r['data']['result']['tools']??[],'name');
 check(in_array('cowboy_discover',$gateway,true)&&in_array('cowboy_run',$gateway,true),'oauth_gateway_registry');
 $r=rpc($at,'tools/call',['name'=>'cowboy_discover','arguments'=>['category'=>'files']]);
 $catalog=json_decode($r['data']['result']['content'][0]['text']??'',true);
 $names=array_column($catalog['tools']??[],'name');
 check(in_array('wp_read_file',$names,true)&&!in_array('wp_write_file',$names,true)&&!in_array('wp_delete_file',$names,true),'oauth_readonly_registry');
 $r=rpc($at,'tools/call',['name'=>'wp_write_file','arguments'=>['path'=>'themes/qa.css','content'=>'synthetic','confirm'=>true]]);
 check($r['http']!==200||isset($r['data']['error'])||!empty($r['data']['result']['isError']),'oauth_write_denied');
 // Verify the resource binding directly on a deliberately wrong-audience fixture.
 $foreign=Cowboy_MCP_OAuth::issue_tokens(1,$client,'https://other.invalid/mcp','mcp');
 check(is_wp_error(Cowboy_MCP_OAuth::validate_access_token($foreign['access_token'])),'foreign_audience_refused');
 $refreshArgs=['grant_type'=>'refresh_token','client_id'=>$client,'refresh_token'=>$rt];
 $locked=exchange_under_store_contention($refreshArgs,'refresh_store_contention');
 $r=exchange($refreshArgs);
 check(okToken($r),'refresh_rotation');

 $new=$r['data']['access_token']??'';
 check(rpc($at,'tools/list')['http']===401,'old_access_revoked_on_refresh');
 check($new!==''&&rpc($new,'tools/list')['http']===200,'rotated_access_works');
 check(Cowboy_MCP_OAuth::revoke_connection($client),'local_revoke');
 check($new!==''&&rpc($new,'tools/list')['http']===401,'revoked_oauth_access_denied');
} catch(Throwable $e){$failed[]='exception:'.get_class($e).':'.$e->getMessage();}
finally{
 if(is_string($client)&&$client!=='')Cowboy_MCP_OAuth::revoke_connection($client);
 foreach($codes as $c)delete_transient(Cowboy_MCP_OAuth::CODE_PREFIX.$c);
 Cowboy_MCP_OAuth::close_registration_window();
 Cowboy_MCP_OAuth::clear_blocked_attempts();
 update_option('cowboy_mcp_settings',$original);Cowboy_MCP_Tools::forget_settings();
}
check(!Cowboy_MCP_OAuth::is_enabled()&&!Cowboy_MCP_OAuth::registration_open(),'oauth_fixture_cleanup');
echo json_encode(['suite'=>'native-local-oauth','checks_passed'=>count($checks),'passed'=>$checks,'failed'=>$failed,'external_consent'=>'NOT_RUN'],JSON_THROW_ON_ERROR).PHP_EOL;
exit($failed?1:0);
