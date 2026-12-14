<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(1);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
$checks=[];$fail=[];
function expect($condition,string $name): bool {global $checks,$fail;if($condition){$checks[]=$name;return true;}$fail[]=$name;return false;}
function rpc(?string $key,string $method,array $params=[],?string $session=null,?string $origin=null): array {
  $payload=['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>(object)$params];
  $h=['Host: qa.invalid','Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-11-25'];
  if($key!==null)$h[]='Authorization: Bearer '.$key;
  if($session!==null)$h[]='Mcp-Session-Id: '.$session;
  if($origin!==null)$h[]='Origin: '.$origin;
  $hdr=[];$ch=curl_init('http://127.0.0.1/?rest_route=/cowboy-mcp/v1/endpoint');
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload),CURLOPT_HTTPHEADER=>$h,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_HEADERFUNCTION=>function($c,$l)use(&$hdr){if(str_contains($l,':')){[$k,$v]=explode(':',$l,2);$hdr[strtolower(trim($k))]=trim($v);}return strlen($l);}]);
  $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$err=curl_error($ch);curl_close($ch);
  if($body===false)throw new RuntimeException('HTTP transport failed: '.$err);
  $json=json_decode($body,true);
  if(!is_array($json)){foreach(explode("\n",$body)as $line){if(str_starts_with($line,'data: ')){$json=json_decode(substr($line,6),true);if(is_array($json)&&isset($json['id']))break;}}}
  return ['http'=>$status,'json'=>$json,'session'=>$hdr['mcp-session-id']??null,'cache'=>$hdr['cache-control']??''];
}
function calltool(string $key,string $name,array $args=[],?string $session=null): array {
 $r=rpc($key,'tools/call',['name'=>$name,'arguments'=>(object)$args],$session);
 $result=$r['json']['result']??[];
 $data=json_decode($result['content'][0]['text']??'',true);
 return ['ok'=>$r['http']===200&&!isset($r['json']['error'])&&isset($r['json']['result'])&&empty($result['isError']),'data'=>is_array($data)?$data:[],'error'=>$r['json']['error']['message']??($result['isError']??false),'http'=>$r['http']];
}
if(getenv('WEBACTUEEL_DOCKER_QA')!=='1'||get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid')exit(3);
wp_set_current_user(1);
// An independent PHP worker deliberately exits without the journal finalizer.
// The Docker/site guards above also apply to this branch.
if (($argv[1]??'')==='--journal-interrupt'){
  $mode=$argv[2]??'';
  if(!in_array($mode,['before','after','conflict'],true))exit(4);
  Cowboy_MCP_Tools::boot_domains();
  $rel='themes/wa-qa-fixture/style.css';$path=WP_CONTENT_DIR.'/'.$rel;
  $lock=cowboy_mcp_webactueel_acquire_file_lock($rel);
  if(is_wp_error($lock))exit(5);
  $args=['path'=>$rel,'content'=>'/* interrupted candidate */','expected_sha256'=>hash_file('sha256',$path),'confirm'=>true,'_wa_file_lock'=>$lock];
  $cap=Cowboy_MCP_Rollback::begin('wp_write_file',$args,['readOnlyHint'=>false]);
  if(!is_array($cap))exit(6);
  $rid=Cowboy_MCP_Rollback::reserve_file($cap,$args,$lock);
  if(is_wp_error($rid))exit(7);
  if($mode==='after'||$mode==='conflict'){
    $registry=new ReflectionClass(Cowboy_MCP_Tools::class);
    $handler=$registry->getProperty('handlers')->getValue()['wp_write_file'];
    $r=$handler($args);
    if(!is_array($r)||empty($r['readback_verified']))exit(8);
  }
  echo json_encode(['id'=>$rid],JSON_THROW_ON_ERROR).PHP_EOL;
  exit(77);
}
expect(is_plugin_active('webactueel-mcp/cowboy-mcp.php')&&class_exists('Cowboy_MCP_Tools'),'plugin_loaded');
global $wpdb;
expect((int)$wpdb->get_var('SELECT 1')===1,'mariadb_connection');
expect(Cowboy_MCP_Installer::is_self('webactueel-mcp/cowboy-mcp.php')&&Cowboy_MCP_Installer::is_self('cowboy-mcp'),'native_package_self_aliases');
expect(Cowboy_MCP_Security::wp_cli_gate('plugin update webactueel-mcp',true,true,true)['code']==='self_target','native_self_update_cli_denied');
expect(Cowboy_MCP_Security::wp_cli_gate('plugin deactivate --all --exclude=cowboy-mcp',true,true,true)['code']==='self_target','native_bulk_self_deactivate_denied');
$opts=get_option('cowboy_mcp_settings');
expect(!empty($opts['safe_mode'])&&!empty($opts['undo_enabled'])&&empty($opts['oauth_enabled'])&&empty($opts['hub_connections']),'secure_defaults');
$full=Cowboy_MCP_Auth::generate_key('Docker QA owner');$ro=Cowboy_MCP_Auth::generate_key('Docker QA readonly',['mode'=>'read_only']);
$key=$full['key'];$read=$ro['key'];
$dir=WP_CONTENT_DIR.'/themes/wa-qa-fixture';$rel='themes/wa-qa-fixture/style.css';$path=WP_CONTENT_DIR.'/'.$rel;
try {
  $r=rpc(null,'tools/list');expect($r['http']===401,'anonymous_denied');
  $r=rpc($key,'tools/list',[],null,'https://untrusted.invalid');expect($r['http']===403,'foreign_origin_denied');
  $r=rpc('mcp_'.str_repeat('0',64),'tools/list');expect($r['http']===401,'invalid_key_denied');
  $r=rpc($key,'initialize',['protocolVersion'=>'2025-11-25','capabilities'=>(object)[],'clientInfo'=>['name'=>'Webactueel Docker QA','version'=>'1']]);
  $session=$r['session'];
  expect($r['http']===200&&!empty($session)&&($r['json']['result']['protocolVersion']??'')==='2025-11-25','mcp_initialize_http');
  $r=rpc($key,'tools/list',[],$session);
  expect($r['http']===200&&is_array($r['json']['result']['tools']??null),'mcp_list_http');
  expect(str_contains($r['cache'],'no-store'),'mcp_response_no_store');
  $c=calltool($key,'wp_cache_get_inventory',[],$session);
  expect($c['ok']&&count($c['data']['providers']??[])===9,'royal_cache_inventory_native');
  $c=calltool($read,'wp_cache_get_inventory');expect($c['ok'],'readonly_inventory');
  // A true read-only batch preserves the old connector's useful narrow workflow,
  // without giving a read-only credential access to the mutating general batch.
  $readPosts=[];$batchScope=null;
  try{
    foreach([['publish',''],['publish','fixture-password'],['draft','']] as $i=>$state){
      $id=wp_insert_post(['post_type'=>'page','post_status'=>$state[0],'post_password'=>$state[1],
        'post_title'=>'WABatchFixture '.$i,'post_content'=>'WABatchContent '.$i],true);
      if(is_wp_error($id)||!is_int($id)||$id<1)throw new RuntimeException('Read batch fixture failed');
      $readPosts[]=$id;
    }
    update_post_meta($readPosts[0],'wa_batch_private_fixture','must not be returned');
    $get=['name'=>'wp_get_post','arguments'=>['post_id'=>$readPosts[0]]];
    $list=['name'=>'wp_list_posts','arguments'=>['post_type'=>'page','status'=>'publish','search'=>'WABatchFixture','orderby'=>'ID','order'=>'ASC','per_page'=>10]];
    $b=calltool($read,'wp_read_batch',['calls'=>[$get,$list]]);
    $items=$b['data']['results']??[];
    expect($b['ok']&&($b['data']['all_succeeded']??false)&&count($items)===2&&($items[0]['index']??null)===0&&($items[1]['index']??null)===1&&
      ($items[0]['data']['ID']??null)===$readPosts[0]&&($items[0]['data']['content']??null)==='WABatchContent 0'&&
      !array_key_exists('meta',$items[0]['data'])&&!array_key_exists('author',$items[0]['data'])&&!array_key_exists('author_id',$items[0]['data'])&&array_column($items[1]['data']['posts']??[],'ID')===[$readPosts[0]]&&
      ($items[1]['data']['filtered']??null)===1,'read_batch_native_readonly_exact_order_and_projection');
    $cases=[
      'mutation'=>['name'=>'wp_update_post','arguments'=>['post_id'=>$readPosts[0],'title'=>'not allowed']],
      'nested'=>['name'=>'cowboy_run','arguments'=>['tool'=>'wp_get_post','arguments'=>['post_id'=>$readPosts[0]]]],
      'wrong_id'=>['name'=>'wp_get_post','arguments'=>['post_id'=>(string)$readPosts[0]]],
      'password'=>['name'=>'wp_get_post','arguments'=>['post_id'=>$readPosts[1]]],
      'draft'=>['name'=>'wp_get_post','arguments'=>['post_id'=>$readPosts[2]]],
      'bad_list'=>['name'=>'wp_list_posts','arguments'=>['status'=>'draft']],
      'limit'=>['name'=>'wp_list_posts','arguments'=>['per_page'=>51]],
    ];
    foreach($cases as $label=>$bad){
      $b=calltool($read,'wp_read_batch',['calls'=>[$get,$bad]]);
      expect(!$b['ok'],'read_batch_refuses_'.$label);
    }
    $b=calltool($read,'wp_read_batch',['calls'=>array_fill(0,26,$get)]);expect(!$b['ok'],'read_batch_count_bound');
    $batchScope=Cowboy_MCP_Auth::generate_key('Disposable batch-only scope',['mode'=>'custom','allowed_tools'=>['wp_read_batch']]);
    $b=calltool($batchScope['key'],'wp_read_batch',['calls'=>[$get]]);
    expect(!$b['ok'],'read_batch_cannot_widen_custom_scope');
    Cowboy_MCP_Tools::boot_domains();
    $seen=0;$hook=static function($allowed,$name)use(&$seen){if($name==='wp_get_post')$seen++;return $allowed;};
    add_filter('cowboy_mcp_tool_allowed',$hook,10,2);
    try{
      $r=Cowboy_MCP_Tools::call_tool(['name'=>'wp_read_batch','arguments'=>['calls'=>[$get,$cases['mutation']]]]);
      expect($seen===0&&(is_wp_error($r)||!empty($r['isError'])),'read_batch_all_leaves_preflight_before_dispatch');
    }finally{remove_filter('cowboy_mcp_tool_allowed',$hook,10);}
    expect(get_post($readPosts[0])->post_title==='WABatchFixture 0'&&get_post_meta($readPosts[0],'wa_batch_private_fixture',true)==='must not be returned','read_batch_fixtures_unchanged');
  }finally{
    if(is_array($batchScope))Cowboy_MCP_Auth::revoke_key($batchScope['id']);
    foreach($readPosts as $id)wp_delete_post($id,true);
  }
  Cowboy_MCP_Tools::boot_domains();
  expect(cowboy_mcp_cache_get_provider()===null,'cache_native_no_page_provider');
  $c=calltool($key,'wp_cache_flush',['confirm'=>true,'dry_run'=>false],$session);
  expect(!$c['ok'],'cache_native_explicit_scope');
  $c=calltool($key,'wp_cache_flush',['scope'=>'home','confirm'=>true,'dry_run'=>false],$session);
  expect(!$c['ok'],'cache_native_home_no_global_fallback');
  $c=calltool($key,'wp_cache_flush',['scope'=>'all','confirm'=>'true','dry_run'=>false],$session);
  expect(!$c['ok'],'cache_native_strict_all_confirmation');
  $c=calltool($read,'wp_cache_flush',['scope'=>'all','confirm'=>true,'dry_run'=>false]);
  expect(!$c['ok'],'cache_native_readonly_refused');
  $cachePost=wp_insert_post(['post_type'=>'page','post_status'=>'draft','post_title'=>'Disposable cache scope QA'],true);
  if(is_wp_error($cachePost)||!$cachePost)throw new RuntimeException('cache post fixture');
  try{
    $c=calltool($key,'wp_cache_flush',['scope'=>'post','post_id'=>$cachePost,'confirm'=>true,'dry_run'=>false],$session);
    expect($c['ok']&&($c['data']['purge_dispatched']??false)===true&&($c['data']['cache_type']??'')==='wordpress_object_cache'&&($c['data']['verification']??'')==='not_verified','cache_native_post_http');
    $registry=new ReflectionClass(Cowboy_MCP_Tools::class);
    $handler=$registry->getProperty('handlers')->getValue()['wp_cache_flush'];
    $sentinel='wa-cache-scope-'.wp_generate_uuid4();
    wp_cache_set($sentinel,'untouched','wa-qa');
    get_post($cachePost);
    $r=$handler(['scope'=>'home','confirm'=>true]);
    expect(is_wp_error($r)&&wp_cache_get($sentinel,'wa-qa')==='untouched','cache_native_home_preserves_unrelated_object');
    $r=$handler(['scope'=>'post','post_id'=>$cachePost,'confirm'=>true]);
    $found=null;wp_cache_get($cachePost,'posts',false,$found);
    expect(is_array($r)&&!empty($r['purge_dispatched'])&&$found===false&&wp_cache_get($sentinel,'wa-qa')==='untouched','cache_native_post_exact_object_invalidation');
    // Actual global invalidation is tested only inside this disposable process.
    $r=$handler(['scope'=>'all','confirm'=>true]);
    expect(is_array($r)&&!empty($r['purge_dispatched'])&&wp_cache_get($sentinel,'wa-qa')===false,'cache_native_explicit_nonpersistent_all');
    wp_cache_delete($sentinel,'wa-qa');
  }finally{wp_delete_post($cachePost,true);}
  expect(get_post($cachePost)===null,'cache_native_fixture_cleanup');
  if(!is_dir($dir)&&!mkdir($dir,0755))throw new RuntimeException('fixture directory');
  file_put_contents($path,'/* original */');
  $sha=hash_file('sha256',$path);
  $c=calltool($key,'wp_read_file',['path'=>$rel],$session);
  expect($c['ok']&&($c['data']['sha256']??'')===$sha&&($c['data']['content_complete']??false),'file_read_exact');
  $c=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'/* new */','confirm'=>true],$session);
  expect(!$c['ok']&&hash_file('sha256',$path)===$sha,'blind_write_rejected');
  $c=calltool($read,'wp_write_file',['path'=>$rel,'content'=>'/* new */','expected_sha256'=>$sha,'confirm'=>true]);
  expect(!$c['ok']&&hash_file('sha256',$path)===$sha,'readonly_write_rejected');
  $c=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'/* new */','expected_sha256'=>$sha],$session);
  expect(!$c['ok']&&hash_file('sha256',$path)===$sha,'confirmation_required');
  $c=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'/* new */','expected_sha256'=>$sha,'dry_run'=>true],$session);
  expect($c['ok']&&!empty($c['data']['dry_run'])&&hash_file('sha256',$path)===$sha,'dry_run_no_mutation');
  $c=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'/* new */','expected_sha256'=>$sha,'confirm'=>true],$session);
  $changed=hash('sha256','/* new */');
  $writeId=(int)($c['data']['change_id']??0);
  $written=expect($c['ok']&&!empty($c['data']['readback_verified'])&&$writeId>0&&hash_file('sha256',$path)===$changed,'real_file_write_and_journal');
  if($written){
    $c=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'stale','expected_sha256'=>$sha,'confirm'=>true],$session);
    expect(!$c['ok']&&hash_file('sha256',$path)===$changed,'stale_write_rejected');
    $c=calltool($key,'wp_undo_change',['change_id'=>$writeId,'confirm'=>true],$session);
    expect($c['ok']&&hash_file('sha256',$path)===$sha,'real_journal_undo_write');
  }else $fail[]='real_journal_undo_write:dependency';
  $sha=hash_file('sha256',$path);
  $c=calltool($key,'wp_delete_file',['path'=>$rel,'expected_sha256'=>$sha,'confirm'=>true],$session);
  $deleteId=(int)($c['data']['change_id']??0);
  $deleted=expect($c['ok']&&!empty($c['data']['readback_verified'])&&$deleteId>0&&!file_exists($path),'real_file_delete_and_journal');
  if($deleted){
    $c=calltool($key,'wp_undo_change',['change_id'=>$deleteId,'confirm'=>true],$session);
    expect($c['ok']&&is_file($path)&&hash_file('sha256',$path)===$sha,'real_journal_undo_delete');
  }else $fail[]='real_journal_undo_delete:dependency';
  // Reconcile interruptions before and after actual handler placement.
  foreach(['before','after','conflict'] as $mode){
    clearstatcache(true,$path);
    $older=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'/* interruption baseline */','expected_sha256'=>hash_file('sha256',$path),'confirm'=>true],$session);
    $olderId=(int)($older['data']['change_id']??0);
    if(!$older['ok']||$olderId<1){$fail[]='older_record_dependency_'.$mode;continue;}
    $proc=proc_open([PHP_BINARY,__FILE__,'--journal-interrupt',$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc)){$fail[]='journal_worker_start_'.$mode;continue;}
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    $exit=proc_close($proc);$j=json_decode($out,true);$pendingId=(int)($j['id']??0);
    $row=$pendingId?Cowboy_MCP_Rollback::get_row($pendingId):null;
    $ready=expect($exit===77&&$row&&$row['status']==='pending'&&base64_decode($row['before_state']['content_b64'],true)==='/* interruption baseline */','durable_interrupted_'.$mode);
    if(!$ready)continue;
    clearstatcache(true,$path);
    $expected=$mode==='before'?'/* interruption baseline */':'/* interrupted candidate */';
    expect(file_get_contents($path)===$expected,'interrupted_bytes_'.$mode);
    $blocked=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'must not land','expected_sha256'=>hash_file('sha256',$path),'confirm'=>true],$session);
    expect(!$blocked['ok']&&file_get_contents($path)===$expected,'pending_blocks_new_write_'.$mode);
    $u=calltool($key,'wp_undo_change',['change_id'=>$olderId,'force'=>true,'confirm'=>true],$session);
    expect(!$u['ok']&&file_get_contents($path)===$expected,'pending_blocks_older_undo_'.$mode);
    if($mode==='before'){
      // A stale pending recovery must not be pruned automatically.
      $table=$wpdb->prefix.'cowboy_mcp_undo_journal';
      $wpdb->update($table,['timestamp'=>'2000-01-01 00:00:00'],['id'=>$pendingId]);
      Cowboy_MCP_Rollback::prune(1);
      expect(Cowboy_MCP_Rollback::get_row($pendingId)['status']==='pending','pending_survives_retention');
      $wpdb->update($table,['timestamp'=>gmdate('Y-m-d H:i:s')],['id'=>$pendingId]);
    }
    if($mode==='conflict'){
      file_put_contents($path,'/* independent later change */');clearstatcache(true,$path);
      $u=calltool($key,'wp_undo_change',['change_id'=>$pendingId,'force'=>true,'confirm'=>true],$session);
      expect(!$u['ok']&&file_get_contents($path)==='/* independent later change */'&&Cowboy_MCP_Rollback::get_row($pendingId)['status']==='pending','pending_force_conflict_preserved');
      file_put_contents($path,$expected);clearstatcache(true,$path);
    }
    $u=calltool($key,'wp_undo_change',['change_id'=>$pendingId,'confirm'=>true],$session);
    clearstatcache(true,$path);
    $status=Cowboy_MCP_Rollback::get_row($pendingId)['status']??null;
    expect($u['ok']&&file_get_contents($path)==='/* interruption baseline */'&&$status===($mode==='before'?'not_undoable':'undone'),'reconcile_interrupted_'.$mode);
  }
  // A corrupt non-null journal blob must never be mistaken for a missing file.
  clearstatcache(true,$path);
  $c=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'/* corruption guard */','expected_sha256'=>hash_file('sha256',$path),'confirm'=>true],$session);
  $cid=(int)($c['data']['change_id']??0);
  if($c['ok']&&$cid>0){
    $table=$wpdb->prefix.'cowboy_mcp_undo_journal';
    $wpdb->update($table,['before_state'=>'invalid synthetic compressed data'],['id'=>$cid]);
    $u=calltool($key,'wp_undo_change',['change_id'=>$cid,'force'=>true,'confirm'=>true],$session);
    expect(!$u['ok']&&file_get_contents($path)==='/* corruption guard */','corrupt_journal_cannot_delete_file');
  }else $fail[]='corruption_guard_dependency';
  $c=calltool($key,'wp_create_post',['title'=>'QA synthetic page','content'=>'Initial fixture','status'=>'draft','post_type'=>'page'],$session);
  $post=(int)($c['data']['id']??$c['data']['ID']??0);
  if($post===0){$p=get_page_by_title('QA synthetic page',OBJECT,'page');$post=$p?(int)$p->ID:0;}
  $postCreated=expect($c['ok']&&$post>0&&get_post_status($post)==='draft','real_create_draft_page');
  if($postCreated){
    $c=calltool($key,'wp_update_post',['post_id'=>$post,'content'=>'Updated fixture'],$session);
    clean_post_cache($post);
    $postChange=(int)($c['data']['change_id']??0);
    $ok=expect($c['ok']&&$postChange>0&&get_post($post)->post_content==='Updated fixture','real_update_page_journal');
    if($ok){$c=calltool($key,'wp_undo_change',['change_id'=>$postChange,'confirm'=>true],$session);clean_post_cache($post);expect($c['ok']&&get_post($post)->post_content==='Initial fixture','real_undo_page');}
    wp_delete_post($post,true);
  }
  // Exact native Additional CSS inspection. Only this disposable site's CSS
  // fixture is changed through the Core API; the new Connector tool is read-only.
  $stylesheet=get_stylesheet();$originalCss=wp_get_custom_css_post($stylesheet);
  $originalRaw=$originalCss instanceof WP_Post?(string)$originalCss->post_content:'';
  $originalPre=$originalCss instanceof WP_Post?(string)$originalCss->post_content_filtered:'';
  if($originalCss===null){
    remove_theme_mod('custom_css_post_id');
    $beforeMods=get_theme_mods();
    $r=calltool($read,'wp_custom_css_inspect',['stylesheet'=>$stylesheet]);
    clean_post_cache(0);
    expect($r['ok']&&array_key_exists('post_id',$r['data'])&&$r['data']['post_id']===null&&get_theme_mods()===$beforeMods,'custom_css_missing_read_has_no_theme_mod_write');
  }
  $cssFixture='/* WA native Additional CSS */ .wa-qa-native { color: #123456; }';
  $cssPost=wp_update_custom_css_post($cssFixture,['stylesheet'=>$stylesheet]);
  $cssId=$cssPost instanceof WP_Post?(int)$cssPost->ID:0;
  try{
    expect($cssId>0,'custom_css_native_fixture_saved');
    $r=calltool($read,'wp_custom_css_inspect',['stylesheet'=>$stylesheet]);
    expect($r['ok']&&($r['data']['stylesheet']??null)===$stylesheet&&($r['data']['post_id']??null)===$cssId&&($r['data']['css']??null)===$cssFixture&&($r['data']['sha256']??null)===hash('sha256',$cssFixture)&&($r['data']['content_complete']??null)===true,'custom_css_native_exact_read');
    $r=calltool($read,'wp_custom_css_inspect',['stylesheet'=>'wa-nonexistent-theme']);
    expect(!$r['ok'],'custom_css_invalid_theme_denied');
    $secretCss='/* mcp_0123456789abcdef */ .wa-qa-native { color: #123456; }';
    $result=wp_update_custom_css_post($secretCss,['stylesheet'=>$stylesheet]);clean_post_cache($cssId);
    $r=calltool($read,'wp_custom_css_inspect',[]);
    expect($result instanceof WP_Post&&$r['ok']&&($r['data']['content_complete']??null)===false&&array_key_exists('sha256',$r['data'])&&$r['data']['sha256']===null&&str_contains($r['data']['css']??'','[REDACTED]')&&!str_contains($r['data']['css']??'','mcp_0123456789abcdef'),'custom_css_known_secret_redacted');
    clean_post_cache($cssId);expect(get_post($cssId)->post_content===$secretCss,'custom_css_read_does_not_change_bytes');
  }finally{
    if($originalCss instanceof WP_Post){wp_update_custom_css_post($originalRaw,['stylesheet'=>$stylesheet,'preprocessed'=>$originalPre]);}
    elseif($cssId>0){wp_delete_post($cssId,true);remove_theme_mod('custom_css_post_id');}
  }
  // Additional CSS writes reuse the existing native undo journal, with exact
  // target identity and before-state reserved before Core save.
  $stylesheet=get_stylesheet();$origCss=wp_get_custom_css_post($stylesheet);
  $origRaw=$origCss instanceof WP_Post?(string)$origCss->post_content:'';
  $origPre=$origCss instanceof WP_Post?(string)$origCss->post_content_filtered:'';
  $cssA="/* preserve alpha */\n.wa-a { color: #123456; }\n";
  $cssB="/* preserve beta */\n.wa-b { color: #abcdef; }\n";
  $seed=wp_update_custom_css_post($cssA,['stylesheet'=>$stylesheet]);$cssId=$seed instanceof WP_Post?(int)$seed->ID:0;
  $cssargs=static fn(string $css)=>['stylesheet'=>$stylesheet,'expected_post_id'=>$cssId,'expected_sha256'=>hash('sha256',$css),'confirm'=>true,'dry_run'=>false];
  $liveCss=static function()use($cssId){clean_post_cache($cssId);return get_post($cssId)->post_content;};
  $cssCall=static fn(string $name,array $a)=>calltool($key,$name,$a);
  try{
    if(!expect($cssId>0,'custom_css_write_fixture'))throw new RuntimeException('CSS fixture missing');
    $r=$cssCall('wp_custom_css_update',array_merge($cssargs($cssA),['css'=>$cssB,'dry_run'=>true]));
    expect($r['ok']&&($r['data']['plan']['after_sha256']??null)===hash('sha256',$cssB)&&$liveCss()===$cssA,'custom_css_exact_dry_run');
    $r=calltool($read,'wp_custom_css_update',$cssargs($cssA)+['css'=>$cssB]);
    expect(!$r['ok']&&$liveCss()===$cssA,'custom_css_readonly_denied');
    foreach([
      'stale_hash'=>array_merge($cssargs($cssA),['expected_sha256'=>str_repeat('0',64),'css'=>$cssB]),
      'wrong_id'=>array_merge($cssargs($cssA),['expected_post_id'=>$cssId+1,'css'=>$cssB]),
      'closing_tag'=>$cssargs($cssA)+['css'=>'</style><script>bad</script>'],
      'closing_prefix'=>$cssargs($cssA)+['css'=>'a{color:red} </sty'],
      'unsafe_control'=>$cssargs($cssA)+['css'=>"a\0b"],
      'confirmation'=>array_merge($cssargs($cssA),['confirm'=>false,'css'=>$cssB]),
    ] as $label=>$args){
      $r=$cssCall('wp_custom_css_update',$args);expect(!$r['ok']&&$liveCss()===$cssA,'custom_css_refuses_'.$label);
    }
    $r=$cssCall('wp_custom_css_update',$cssargs($cssA)+['css'=>$cssB]);$cid=(int)($r['data']['change_id']??0);
    if(!expect($r['ok']&&$cid>0&&($r['data']['readback_verified']??false)&&$liveCss()===$cssB,'custom_css_exact_native_write'))throw new RuntimeException('CSS write not verified');
    $row=Cowboy_MCP_Rollback::get_row($cid);
    expect(($row['status']??null)==='active'&&($row['object_type']??null)==='custom_css'&&($row['before_state']['css']??null)===$cssA,'custom_css_durable_journal');
    $audit= Cowboy_MCP_Audit_Log::redact_sensitive(['css'=>$cssB,'calls'=>[['arguments'=>['css'=>$cssA]]]]);
    expect(!str_contains(wp_json_encode($audit),'preserve alpha')&&!str_contains(wp_json_encode($audit),'preserve beta'),'custom_css_audit_body_not_exposed');
    $r=$cssCall('wp_undo_change',['change_id'=>$cid,'confirm'=>true]);$redo=(int)($r['data']['redo_change_id']??0);
    expect($r['ok']&&($r['data']['verified']??false)&&$redo>0&&$liveCss()===$cssA,'custom_css_exact_undo');
    $r=$cssCall('wp_undo_change',['change_id'=>$redo,'confirm'=>true]);$latest=(int)($r['data']['redo_change_id']??0);
    expect($r['ok']&&($r['data']['verified']??false)&&$liveCss()===$cssB,'custom_css_exact_redo');
    wp_update_custom_css_post($cssA,['stylesheet'=>$stylesheet]);
    $r=$cssCall('wp_undo_change',['change_id'=>$latest,'confirm'=>true,'force'=>true]);
    expect(!$r['ok']&&$liveCss()===$cssA,'custom_css_force_cannot_clobber');
    $r=$cssCall('wp_custom_css_patch',$cssargs($cssA)+['patch_id'=>'wa-test','operation'=>'upsert','css'=>'.wa-p {color: red;}']);
    $withPatch=$liveCss();$patchId=(int)($r['data']['change_id']??0);
    expect($r['ok']&&$patchId>0&&str_starts_with($withPatch,$cssA)&&str_contains($withPatch,'/* wpconnector:wa-test */')&&str_contains($withPatch,'.wa-p {color: red;}'),'custom_css_managed_patch_preserves_original');
    $r=$cssCall('wp_custom_css_patch',$cssargs($withPatch)+['patch_id'=>'wa-test','operation'=>'upsert','css'=>'.wa-p {color: blue;}']);
    $replaced=$liveCss();expect($r['ok']&&substr_count($replaced,'/* wpconnector:wa-test */')===1&&str_starts_with($replaced,$cssA)&&!str_contains($replaced,'color: red;')&&str_contains($replaced,'color: blue;'),'custom_css_managed_patch_replaces_one_block');
    $r=$cssCall('wp_custom_css_patch',$cssargs($replaced)+['patch_id'=>'wa-test','operation'=>'remove']);$removed=$liveCss();$removeId=(int)($r['data']['change_id']??0);
    expect($r['ok']&&$removeId>0&&!str_contains($removed,'wpconnector:')&&str_starts_with($removed,$cssA),'custom_css_managed_remove');
    $r=$cssCall('wp_undo_change',['change_id'=>$removeId,'confirm'=>true]);expect($r['ok']&&($r['data']['verified']??false)&&$liveCss()===$replaced,'custom_css_managed_undo');
    $r=$cssCall('wp_custom_css_patch',$cssargs($replaced)+['patch_id'=>'wa-test','operation'=>'upsert','css'=>'.wa-p {color: blue;}']);
    expect($r['ok']&&($r['data']['changed']??null)===false&&!isset($r['data']['change_id'])&&$liveCss()===$replaced,'custom_css_noop_no_journal');
    $bad=$cssA."/* wpconnector:wa-test */\n";
    wp_update_custom_css_post($bad,['stylesheet'=>$stylesheet]);
    $r=$cssCall('wp_custom_css_patch',$cssargs($bad)+['patch_id'=>'wa-test','operation'=>'remove']);
    expect(!$r['ok']&&$liveCss()===$bad,'custom_css_incomplete_marker_denied');
    wp_update_custom_css_post($cssA,['stylesheet'=>$stylesheet,'preprocessed'=>'$color: red;']);
    $r=$cssCall('wp_custom_css_update',$cssargs($cssA)+['css'=>$cssB]);
    expect(!$r['ok']&&$liveCss()===$cssA,'custom_css_preprocessor_refused');
    wp_update_custom_css_post($cssA,['stylesheet'=>$stylesheet,'preprocessed'=>'']);
    // Simulate a worker interruption by reserving state but not settling it.
    Cowboy_MCP_Tools::boot_domains();
    $before=cowboy_mcp_custom_css_state($stylesheet);$after=$before;$after['css']=$cssB;
    $lock=cowboy_mcp_custom_css_lock($stylesheet);
    if(is_wp_error($lock))throw new RuntimeException('CSS lock not available');
    try{$pending=Cowboy_MCP_Rollback::reserve_css('wp_custom_css_update',$before,$after,$lock);}finally{cowboy_mcp_webactueel_release_file_lock($lock);}
    if(is_wp_error($pending))throw new RuntimeException('CSS reserve failed');
    $r=$cssCall('wp_custom_css_update',$cssargs($cssA)+['css'=>$cssB]);
    expect(!$r['ok']&&$liveCss()===$cssA,'custom_css_pending_blocks_write');
    $r=$cssCall('wp_undo_change',['change_id'=>$pending,'confirm'=>true]);
    expect($r['ok']&&($r['data']['reconciled']??false)&&$liveCss()===$cssA,'custom_css_reconcile_before_write');
    $lock=cowboy_mcp_custom_css_lock($stylesheet);
    if(is_wp_error($lock))throw new RuntimeException('CSS lock not available');
    try{
      $pending=Cowboy_MCP_Rollback::reserve_css('wp_custom_css_update',$before,$after,$lock);
      if(is_wp_error($pending))throw new RuntimeException('CSS reserve failed');
      $ok=cowboy_mcp_custom_css_apply($stylesheet,$before,$after,$lock);
      if(is_wp_error($ok))throw new RuntimeException('CSS interrupted save failed');
    }finally{cowboy_mcp_webactueel_release_file_lock($lock);}
    $r=$cssCall('wp_undo_change',['change_id'=>$pending,'confirm'=>true]);
    expect($r['ok']&&($r['data']['verified']??false)&&$liveCss()===$cssA,'custom_css_reconcile_after_write');
  }finally{
    if($origCss instanceof WP_Post){wp_update_custom_css_post($origRaw,['stylesheet'=>$stylesheet,'preprocessed'=>$origPre]);}
    elseif($cssId>0){wp_delete_post($cssId,true);remove_theme_mod('custom_css_post_id');}
  }
  // Exact read routes, real HTTP; independent fixtures and negative targets.
  $post=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'WA Exact Reads','post_content'=>'WA fixture'],true);
  if(is_wp_error($post)||!$post)throw new RuntimeException('Read fixture failed');
  $term=wp_insert_term('WA Exact '.bin2hex(random_bytes(3)),'category');
  $termId=is_wp_error($term)?0:(int)$term['term_id'];
  $comment=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'WA fixture','comment_author_email'=>'private@example.invalid','comment_author_IP'=>'192.0.2.20','comment_content'=>'WA ordinary comment','comment_approved'=>1,'comment_type'=>'comment']);
  $attachment=wp_insert_attachment(['post_title'=>'WA image','post_mime_type'=>'image/png','post_status'=>'inherit','post_parent'=>$post],false,$post,true);
  $menu=wp_create_nav_menu('WA exact menu '.bin2hex(random_bytes(3)));
  $menuItem=is_wp_error($menu)?0:wp_update_nav_menu_item($menu,0,['menu-item-title'=>'WA custom','menu-item-url'=>'https://qa.invalid/fixture','menu-item-type'=>'custom','menu-item-status'=>'publish']);
  $cronHook='wa_qa_exact_read';$cronAt=time()+7200;$cronArgs=['private@example.invalid'];
  wp_schedule_single_event($cronAt,$cronHook,$cronArgs);
  try{
    if(!$termId||!$comment||is_wp_error($attachment)||!$attachment||is_wp_error($menu)||is_wp_error($menuItem)||!$menuItem)throw new RuntimeException('Exact read fixture incomplete');
    $r=calltool($read,'wp_get_term',['term_id'=>$termId,'taxonomy'=>'category']);
    expect($r['ok']&&($r['data']['term_id']??null)===$termId&&($r['data']['taxonomy']??null)==='category','exact_term_read');
    expect(!calltool($read,'wp_get_term',['term_id'=>$termId,'taxonomy'=>'post_tag'])['ok'],'exact_term_wrong_taxonomy_denied');
    $r=calltool($read,'wp_get_comment',['comment_id'=>(int)$comment]);
    expect($r['ok']&&($r['data']['comment_id']??null)===(int)$comment&&($r['data']['content']??null)==='WA ordinary comment'&&!array_key_exists('author_email',$r['data'])&&!str_contains(wp_json_encode($r['data']),'192.0.2.20'),'exact_comment_safe_read');
    $r=calltool($read,'wp_get_media',['attachment_id'=>(int)$attachment]);
    expect($r['ok']&&($r['data']['attachment_id']??null)===(int)$attachment&&($r['data']['title']??null)==='WA image'&&!array_key_exists('file',$r['data']),'exact_media_read');
    expect(!calltool($read,'wp_get_media',['attachment_id'=>(int)$post])['ok'],'exact_media_wrong_type_denied');
    $r=calltool($read,'wp_get_menu',['menu_id'=>(int)$menu]);
    expect($r['ok']&&($r['data']['menu_id']??null)===(int)$menu&&array_column($r['data']['items']??[],'db_id')===[(int)$menuItem],'exact_menu_read_preserves_ids');
    $r=calltool($read,'wp_get_option',['option_name'=>'blogname']);
    expect($r['ok']&&($r['data']['value']??null)===get_option('blogname'),'allowlisted_option_read');
    foreach(['cowboy_mcp_api_keys','admin_email','active_plugins'] as $opt)expect(!calltool($read,'wp_get_option',['option_name'=>$opt])['ok'],'protected_option_denied_'.$opt);
    $r=calltool($read,'wp_site_identity_inspect');
    expect($r['ok']&&array_keys($r['data']['fields']??[])===['blogname','blogdescription','timezone_string','WPLANG']&&($r['data']['fields']['blogname']??null)===get_option('blogname')&&strlen($r['data']['fingerprint']??'')===64,'exact_site_identity_read');
    $r=calltool($read,'wp_get_theme_mod',['name'=>'nav_menu_locations']);
    expect($r['ok']&&($r['data']['stylesheet']??null)===get_stylesheet()&&array_key_exists('value',$r['data']),'allowlisted_theme_mod_read');
    expect(!calltool($read,'wp_get_theme_mod',['name'=>'arbitrary_secret'])['ok'],'arbitrary_theme_mod_denied');
    $r=calltool($read,'wp_list_roles');
    $roles=array_column($r['data']['roles']??[],'capabilities','role');
    expect($r['ok']&&in_array('manage_options',$roles['administrator']??[],true)&&!in_array('manage_options',$roles['subscriber']??[],true),'native_roles_read');
    $r=calltool($read,'wp_list_cron',['per_page'=>100]);
    $events=$r['data']['events']??[];
    expect($r['ok']&&in_array($cronHook,array_column($events,'hook'),true)&&!str_contains(wp_json_encode($r['data']),'private@example.invalid'),'native_cron_arguments_omitted');
    expect(!calltool($read,'wp_list_cron',['per_page'=>101])['ok'],'native_cron_bound');
    expect((int)wp_get_nav_menu_items($menu)[0]->db_id===(int)$menuItem&&get_comment($comment)->comment_author_email==='private@example.invalid','exact_reads_fixture_unchanged');
  }finally{
    wp_unschedule_event($cronAt,$cronHook,$cronArgs);
    if(!is_wp_error($menu)&&$menu)wp_delete_nav_menu($menu);
    if(!is_wp_error($attachment)&&$attachment)wp_delete_attachment($attachment,true);
    if($comment)wp_delete_comment($comment,true);
    if($termId)wp_delete_term($termId,'category');
    wp_delete_post($post,true);
  }
  // Guarded native text: verified before-state, exact save and narrow restore.
  $identityOriginal=(string)get_option('blogdescription');
  $identityArgs=['field'=>'blogdescription','value'=>'WA guarded identity fixture'];
  try{
    $preview=calltool($key,'wp_site_identity_update',$identityArgs+['dry_run'=>true]);
    $finger=$preview['data']['plan']['before_fingerprint']??'';
    $start=calltool($read,'wp_site_identity_inspect');
    expect($preview['ok']&&strlen($finger)===64&&$finger===($start['data']['fingerprint']??null)&&get_option('blogdescription')===$identityOriginal,'guarded_identity_exact_preview_no_write');
    expect(!calltool($read,'wp_site_identity_update',$identityArgs+['expected_fingerprint'=>$finger,'confirm'=>true])['ok'],'guarded_identity_readonly_denied');
    expect(!calltool($key,'wp_site_identity_update',$identityArgs+['expected_fingerprint'=>str_repeat('0',64),'confirm'=>true])['ok'],'guarded_identity_stale_refused');
    expect(!calltool($key,'wp_site_identity_update',['field'=>'home','value'=>'https://example.invalid','confirm'=>true])['ok'],'guarded_identity_other_option_refused');
    expect(!calltool($key,'wp_site_identity_update',$identityArgs+['expected_fingerprint'=>$finger])['ok'],'guarded_identity_confirmation_required');
    $r=calltool($key,'wp_site_identity_update',$identityArgs+['expected_fingerprint'=>$finger,'confirm'=>true]);
    $change=(int)($r['data']['change_id']??0);
    $fresh=calltool($read,'wp_site_identity_inspect');$expected=$start['data']['fields']??[];$expected['blogdescription']=$identityArgs['value'];
    expect($r['ok']&&$change>0&&!empty($r['data']['readback_verified'])&&($fresh['data']['fields']??null)===$expected,'guarded_identity_native_exact_readback');
    $row=$change?Cowboy_MCP_Rollback::get_row($change):null;
    expect(($row['status']??null)==='active'&&($row['object_type']??null)==='guarded_text'&&($row['before_state']['fields']['blogdescription']??null)===$identityOriginal,'guarded_identity_persisted_before_image');
    if($change){
      $undo=calltool($key,'wp_undo_change',['change_id'=>$change,'confirm'=>true]);$redo=(int)($undo['data']['redo_change_id']??0);
      $fresh=calltool($read,'wp_site_identity_inspect');
      expect($undo['ok']&&($undo['data']['verified']??false)&&($fresh['data']['fields']??null)===($start['data']['fields']??null)&&$redo>0,'guarded_identity_exact_undo');
      if($redo){
        $again=calltool($key,'wp_undo_change',['change_id'=>$redo,'confirm'=>true]);$fresh=calltool($read,'wp_site_identity_inspect');
        expect($again['ok']&&($again['data']['verified']??false)&&($fresh['data']['fields']??null)===$expected,'guarded_identity_exact_redo');
        $id2=(int)($again['data']['redo_change_id']??0);
        if($id2)calltool($key,'wp_undo_change',['change_id'=>$id2,'confirm'=>true]);
      }
    }
  }finally{update_option('blogdescription',$identityOriginal);}
  $original='<p>WA Old phrase and WA Old phrase.</p>';
  $new='<p>WA New phrase and WA New phrase.</p>';
  $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'WA guarded page','post_content'=>$original],true);
  $sibling=wp_insert_post(['post_type'=>'page','post_status'=>'draft','post_title'=>'WA guarded sibling','post_content'=>$original],true);
  if(is_wp_error($page)||!$page||is_wp_error($sibling)||!$sibling)throw new RuntimeException('Guarded page fixtures failed');
  $page=(int)$page;$sibling=(int)$sibling;
  update_post_meta($page,'wa_qa_unrelated_meta','preserve');
  $pageArgs=['post_id'=>$page,'find'=>'Old phrase','replace'=>'New phrase'];
  $getText=static function($id){clean_post_cache($id);return get_post($id)->post_content;};
  try{
    $preview=calltool($key,'wp_post_literal_replace',$pageArgs+['dry_run'=>true]);
    $plan=$preview['data']['plan']??[];$finger=$plan['before_fingerprint']??'';
    expect($preview['ok']&&($plan['match_count']??null)===2&&($plan['before_content_sha256']??null)===hash('sha256',$original)&&($plan['after_content_sha256']??null)===hash('sha256',$new)&&strlen($finger)===64&&$getText($page)===$original,'guarded_page_exact_preview_no_write');
    expect(!calltool($read,'wp_post_literal_replace',$pageArgs+['expected_matches'=>2,'expected_fingerprint'=>$finger,'confirm'=>true])['ok'],'guarded_page_readonly_refused');
    expect(!calltool($key,'wp_post_literal_replace',$pageArgs+['expected_matches'=>1,'expected_fingerprint'=>$finger,'confirm'=>true])['ok'],'guarded_page_wrong_match_count');
    expect(!calltool($key,'wp_post_literal_replace',$pageArgs+['expected_matches'=>2,'expected_fingerprint'=>str_repeat('0',64),'confirm'=>true])['ok'],'guarded_page_stale_refused');
    expect(!calltool($key,'wp_post_literal_replace',$pageArgs+['confirm'=>true])['ok'],'guarded_page_requires_preview_guard');
    expect(!calltool($key,'wp_post_literal_replace',['post_id'=>$page,'find'=>'Old phrase','replace'=>'<script>bad</script>','dry_run'=>true])['ok'],'guarded_page_unsafe_phrase_refused');
    $r=calltool($key,'wp_post_literal_replace',$pageArgs+['expected_matches'=>2,'expected_fingerprint'=>$finger,'confirm'=>true]);
    $cid=(int)($r['data']['change_id']??0);
    expect($r['ok']&&$cid>0&&($r['data']['readback_verified']??false)&&$getText($page)===$new&&$getText($sibling)===$original&&get_post_meta($page,'wa_qa_unrelated_meta',true)==='preserve','guarded_page_exact_native_write_only_target');
    $row=$cid?Cowboy_MCP_Rollback::get_row($cid):null;
    expect(($row['status']??null)==='active'&&($row['before_state']['text']??null)===$original&&($row['object_id']??null)==='page:'.$page,'guarded_page_persisted_before_image');
    if($cid){
      wp_update_post(['ID'=>$page,'post_title'=>'WA unrelated later title']);
      $undo=calltool($key,'wp_undo_change',['change_id'=>$cid,'confirm'=>true]);$redo=(int)($undo['data']['redo_change_id']??0);
      expect($undo['ok']&&($undo['data']['verified']??false)&&$getText($page)===$original&&get_post($page)->post_title==='WA unrelated later title'&&$redo>0,'guarded_page_undo_preserves_later_title');
      if($redo){
        $again=calltool($key,'wp_undo_change',['change_id'=>$redo,'confirm'=>true]);
        expect($again['ok']&&($again['data']['verified']??false)&&$getText($page)===$new,'guarded_page_exact_redo');
        $id2=(int)($again['data']['redo_change_id']??0);
        wp_update_post(['ID'=>$page,'post_content'=>'<p>WA later external text.</p>']);
        expect($id2>0&&!calltool($key,'wp_undo_change',['change_id'=>$id2,'confirm'=>true])['ok']&&!calltool($key,'wp_undo_change',['change_id'=>$id2,'confirm'=>true,'force'=>true])['ok']&&$getText($page)==='<p>WA later external text.</p>','guarded_page_later_content_conflict_preserved');
      }
    }
    // Simulated interruption before/after the native save, using real persistent rows.
    wp_update_post(['ID'=>$page,'post_content'=>$original]);
    Cowboy_MCP_Tools::boot_domains();wp_set_current_user(1);
    $target='page:'.$page;$before=cowboy_mcp_guarded_text_state($target);
    if(is_wp_error($before))throw new RuntimeException('Guarded page state unavailable');
    $after=$before;$after['text']=$new;
    foreach([false,true] as $applied){
      $lock=cowboy_mcp_guarded_text_lock($target);if(is_wp_error($lock))throw new RuntimeException('Guarded page lock unavailable');
      try{
        $pending=Cowboy_MCP_Rollback::reserve_guarded_text('wp_post_literal_replace',$target,$before,$after,$lock);
        if(is_wp_error($pending))throw new RuntimeException('Guarded page reserve failed');
        if($applied){$saved=cowboy_mcp_guarded_text_apply($target,$before,$after,$lock);if(is_wp_error($saved))throw new RuntimeException('Guarded pending save failed');}
      }finally{cowboy_mcp_webactueel_release_file_lock($lock);}
      if(!$applied)expect(!calltool($key,'wp_post_literal_replace',$pageArgs+['expected_matches'=>2,'expected_fingerprint'=>cowboy_mcp_guarded_text_fingerprint($target,$before),'confirm'=>true])['ok'],'guarded_page_pending_blocks_write');
      $r=calltool($key,'wp_undo_change',['change_id'=>$pending,'confirm'=>true]);
      expect($r['ok']&&($r['data']['verified']??false)&&$getText($page)===$original&&($applied?($r['data']['undone']??false):($r['data']['reconciled']??false)),$applied?'guarded_page_reconcile_after_save':'guarded_page_reconcile_before_save');
    }
  }finally{wp_delete_post($page,true);wp_delete_post($sibling,true);}
  // Native recovery policy: a new write is blocked by current policy; undo must obey it too.
  if(!is_file($path))file_put_contents($path,'/* original */');
  $sha=hash_file('sha256',$path);
  $c=calltool($key,'wp_write_file',['path'=>$rel,'content'=>'/* recovery test */','expected_sha256'=>$sha,'confirm'=>true],$session);
  $rid=(int)($c['data']['change_id']??0);
  if($c['ok']&&$rid>0){
    Cowboy_MCP_Tools::boot_domains();wp_set_current_user(1);
    add_filter('file_mod_allowed','__return_false');
    $before=hash_file('sha256',$path);
    $undo=Cowboy_MCP_Rollback::undo($rid,false,'mcp');
    clearstatcache(true,$path);
    expect(is_wp_error($undo)&&hash_file('sha256',$path)===$before,'undo_obeys_native_file_policy');
    remove_filter('file_mod_allowed','__return_false');
  }else $fail[]='undo_obeys_native_file_policy:dependency';
  $rev=Cowboy_MCP_Auth::revoke_key($ro['id']);$r=rpc($read,'tools/list');
  expect($rev&&$r['http']===401,'revoked_key_denied');
} catch(Throwable $e){$fail[]='exception:'.get_class($e).':'.$e->getMessage();}
finally{
  Cowboy_MCP_Auth::revoke_key($full['id']);Cowboy_MCP_Auth::revoke_key($ro['id']);
  if(is_file($path))unlink($path);if(is_dir($dir))rmdir($dir);
}
echo json_encode(['wordpress'=>get_bloginfo('version'),'php'=>PHP_VERSION,'database'=>$wpdb->db_version(),'checks_passed'=>count($checks),'passed'=>$checks,'failed'=>$fail],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
