<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(1);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['HTTPS']='on';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||home_url()!=='https://qa.invalid'||DB_NAME!=='waqa'||is_multisite())exit(3);
$variant=$argv[1]??'';
if(!in_array($variant,['old','new'],true))exit(4);
$old=$variant==='old';
$expected=$old?'1.20.26':'1.7.11-dev.2';
$plugin=$old?'wordpressconnector/wordpressconnector.php':'webactueel-mcp/cowboy-mcp.php';
$info=get_plugin_data(WP_PLUGIN_DIR.'/'.$plugin,false,false);
if(!is_plugin_active($plugin)||($info['Version']??null)!==$expected||count(get_option('active_plugins'))!==1)exit(5);
wp_set_current_user(1);
$ids=[];$keyId=null;$appId=null;$header=null;$rpcId=0;$session=null;$lastRequestStart=null;
const COMPARISON_MIN_REQUEST_GAP_NS=600000000;
$targetRoute=$old?'/webactueel-wordpress-connector/v1/mcp':'/cowboy-mcp/v1/endpoint';
function need($v,string $name):void{if(!$v)throw new RuntimeException($name);}
function rpc(string $method,array $params=[],bool $auth=true):array{
 global $header,$rpcId,$session,$targetRoute,$lastRequestStart;
 $id=++$rpcId;$message=['jsonrpc'=>'2.0','id'=>$id,'method'=>$method,'params'=>(object)$params];
 $h=['Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-11-25'];
 if($auth)$h[]=$header;
 if($auth&&$session!==null&&$method!=='initialize')$h[]='Mcp-Session-Id: '.$session;
 $rh=[];$ch=curl_init('https://qa.invalid/?rest_route='.rawurlencode($targetRoute));
 curl_setopt_array($ch,[CURLOPT_RESOLVE=>['qa.invalid:443:127.0.0.1'],CURLOPT_CAINFO=>'/etc/ssl/certs/wa-qa.crt',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROXY=>'',CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($message,JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>15,CURLOPT_HEADERFUNCTION=>static function($c,$s)use(&$rh){if(str_contains($s,':')){[$k,$v]=explode(':',$s,2);$rh[strtolower(trim($k))]=trim($v);}return strlen($s);}]);
 // Pace both variants identically below the normal 120 requests/minute
 // limit (maximum about 100/minute). Do not include pacing in curl timing.
 if($lastRequestStart!==null){
  while(($remaining=COMPARISON_MIN_REQUEST_GAP_NS-(hrtime(true)-$lastRequestStart))>0){
   usleep((int)ceil($remaining/1000));
  }
 }
 $lastRequestStart=hrtime(true);
 $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$time=curl_getinfo($ch,CURLINFO_TOTAL_TIME);$verify=curl_getinfo($ch,CURLINFO_SSL_VERIFYRESULT);curl_close($ch);
 need(is_string($raw)&&$verify===0,'TLS/HTTP request failed');
 $j=json_decode($raw,true);
 if(!is_array($j))foreach(explode("\n",$raw)as $line){if(str_starts_with($line,'data: ')){$j=json_decode(substr($line,6),true);if(is_array($j)&&($j['id']??null)===$id)break;}}
 return ['http'=>$status,'json'=>$j,'bytes'=>strlen($raw),'ms'=>$time*1000,'session'=>$rh['mcp-session-id']??null];
}
function result_data(array $r):array{
 $j=$r['json'];
 need($r['http']===200&&is_array($j)&&empty($j['error'])&&is_array($j['result']??null)&&empty($j['result']['isError']),'MCP call rejected HTTP '.$r['http']);
 return $j['result'];
}
function call_tool(string $name,array $args=[]):array{
 $r=rpc('tools/call',['name'=>$name,'arguments'=>(object)$args]);
 $result=result_data($r);
 $data=json_decode($result['content'][0]['text']??'',true);
 need(is_array($data),'Tool returned no parseable data');
 return [$r,$data];
}
function fixture_fingerprint(array $ids):string{
 $records=[];
 foreach($ids as $id){clean_post_cache($id);$p=get_post($id);need($p instanceof WP_Post,'Missing fixture');$records[]=[$p->post_title,$p->post_content,$p->post_status,$p->post_type,$p->post_date,$p->post_date_gmt];}
 return hash('sha256',wp_json_encode($records));
}
function operation(string $name):array{
 global $old,$ids,$session;
 if($name==='initialize'){
  $r=rpc('initialize',['protocolVersion'=>'2025-11-25','capabilities'=>(object)[],'clientInfo'=>['name'=>'WA matched local benchmark','version'=>'1']]);
  $data=result_data($r);need(($data['protocolVersion']??null)==='2025-11-25','Protocol mismatch');
  if(!$old){need(is_string($r['session'])&&$r['session']!=='','Session missing');$session=$r['session'];}
  return [$r,0];
 }
 if($name==='catalog'){
  if($old){[$r,$d]=call_tool('wordpress_connector_actions');$items=$d['actions']??null;}
  else{$r=rpc('tools/list');$d=result_data($r);$items=$d['tools']??null;}
  need(is_array($items)&&count($items)>0,'Empty action catalog');
  return [$r,count($items)];
 }
 $target=$ids[19];
 $filter=['post_type'=>'page','status'=>'publish','search'=>'WAQACOMPARISON','per_page'=>10,'page'=>1,'orderby'=>'date','order'=>'DESC'];
 if($name==='get_page'){
  if($old){[$r,$d]=call_tool('wordpress_connector_execute',['action'=>'post.get','payload'=>['id'=>$target],'dry_run'=>true,'confirm'=>false]);need(($d['ok']??false)===true,'Legacy read failed');$p=$d['data']['post']??[];}
  else{[$r,$p]=call_tool('wp_get_post',['post_id'=>$target]);}
  need(($p[$old?'id':'ID']??null)===$target&&($p['title']??null)==='WAQACOMPARISON 20'&&($p['content']??null)==='<p>'.str_repeat('Fixture content 20. ',64).'</p>','Wrong page readback');
  return [$r,0];
 }
 if($name==='list_pages'){
  if($old){[$r,$d]=call_tool('wordpress_connector_execute',['action'=>'post.list','payload'=>$filter,'dry_run'=>true,'confirm'=>false]);need(($d['ok']??false)===true,'Legacy list failed');$d=$d['data']??[];$items=$d['items']??[];}
  else{[$r,$d]=call_tool('wp_list_posts',$filter);$items=$d['posts']??[];}
  need(($d['total']??null)===20&&array_column($items,$old?'id':'ID')===array_slice($ids,0,10),'Wrong date-ordered page list');
  return [$r,0];
 }
 throw new RuntimeException('Unknown benchmark operation');
}
function pct(array $v,float $p):float{sort($v,SORT_NUMERIC);return round($v[max(0,(int)ceil(count($v)*$p)-1)],3);}
try{
 add_filter('pre_wp_mail','__return_true');
 for($i=1;$i<=20;$i++){
  $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'WAQACOMPARISON '.$i,'post_name'=>'waqa-comparison-'.$i,'post_content'=>'<p>'.str_repeat('Fixture content '.$i.'. ',64).'</p>','post_date'=>sprintf('2025-01-%02d 12:00:00',21-$i),'post_date_gmt'=>sprintf('2025-01-%02d 12:00:00',21-$i)],true);
  need(is_int($id)&&$id>0,'Fixture creation failed');$ids[]=$id;
 }
 $hash=fixture_fingerprint($ids);
 if($old){
  $app=WP_Application_Passwords::create_new_application_password(1,['name'=>'Disposable matched benchmark']);
  need(is_array($app)&&isset($app[0],$app[1]['uuid']),'Native application password creation failed');
  $appId=$app[1]['uuid'];$header='Authorization: Basic '.base64_encode(get_userdata(1)->user_login.':'.$app[0]);
  unset($app);
 }else{
  $key=Cowboy_MCP_Auth::generate_key('Disposable matched benchmark');
  need(is_array($key)&&isset($key['id'],$key['key']),'Native bearer creation failed');
  $keyId=$key['id'];$header='Authorization: Bearer '.$key['key'];unset($key);
 }
 $negative=rpc('tools/list',[],false);
 need(in_array($negative['http'],[401,403],true),'Anonymous request was not refused');
 $cases=['initialize','catalog','get_page','list_pages'];
 operation('initialize');
 // Independent ID ordering regression: deliberately reverse the relationship
 // between insertion IDs and unique dates, so date fallback cannot pass.
 // The exact archived baseline is diagnostic only; candidate must pass.
 $idSort=[];
 foreach(['ASC','DESC'] as $direction){
  $idFilter=['post_type'=>'page','status'=>'publish','search'=>'WAQACOMPARISON','per_page'=>10,'page'=>1,'orderby'=>'ID','order'=>$direction];
  if($old){[$r,$d]=call_tool('wordpress_connector_execute',['action'=>'post.list','payload'=>$idFilter,'dry_run'=>true,'confirm'=>false]);need(($d['ok']??false)===true,'Legacy ID list failed');$d=$d['data']??[];$items=$d['items']??[];}
  else{[$r,$d]=call_tool('wp_list_posts',$idFilter);$items=$d['posts']??[];}
  need(($d['total']??null)===20&&count($items)===10,'ID regression fixture mismatch');
  $expectedIds=array_slice($direction==='ASC'?$ids:array_reverse($ids),0,10);
  $idSort[$direction]=array_column($items,$old?'id':'ID')===$expectedIds;
  if(!$old)need($idSort[$direction],'Candidate ID sort failed '.$direction);
 }
 echo 'COMPARISON_ID_SORT '.json_encode(['variant'=>$variant,'directions'=>$idSort],JSON_THROW_ON_ERROR).PHP_EOL;
 // Five warm-ups per operation, excluded. Thirty interleaved sequential samples
 // per operation, fresh curl handle and trusted local TLS on each request.
 for($i=0;$i<5;$i++)foreach($cases as $case)operation($case);
 $samples=[];$sizes=[];$count=null;
 for($i=0;$i<30;$i++){
  // Rotate deterministic operation order to reduce order effects.
  $order=array_merge(array_slice($cases,$i%4),array_slice($cases,0,$i%4));
  foreach($order as $case){
   [$r,$n]=operation($case);$samples[$case][]=$r['ms'];$sizes[$case][]=$r['bytes'];
   if($case==='catalog'){if($count===null)$count=$n;else need($count===$n,'Catalog changed during measurement');}
  }
 }
 $metrics=[];
 foreach($cases as $case){
  $v=$samples[$case];$b=$sizes[$case];
  $metrics[$case]=['success'=>count($v),'p50_ms'=>pct($v,.5),'p95_ms'=>pct($v,.95),'median_response_bytes'=>(int)pct($b,.5)];
 }
 global $wpdb;
 $unchanged=fixture_fingerprint($ids)===$hash;
 need($unchanged,'Read benchmark modified fixture');
 echo 'COMPARISON_RESULT '.json_encode(['variant'=>$variant,'plugin_version'=>$expected,'runtime'=>[get_bloginfo('version'),PHP_VERSION,$wpdb->db_version()],'fixture_sha256'=>$hash,'sample_count'=>30,'min_request_gap_ms'=>600,'anonymous_denied'=>true,'fixture_unchanged'=>$unchanged,'catalog_count'=>$count,'id_sort'=>$idSort,'metrics'=>$metrics],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'COMPARISON_FAILURE '.$variant.' '.$e->getMessage().PHP_EOL);exit(1);}
finally{
 if($appId!==null)WP_Application_Passwords::delete_application_password(1,$appId);
 if($keyId!==null)Cowboy_MCP_Auth::revoke_key($keyId);
 foreach($ids as $id)wp_delete_post($id,true);
}
echo "COMPARISON_VARIANT_PASS\n";
