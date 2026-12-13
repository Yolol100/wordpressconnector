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
// Dedicated synthetic customer / atomic-document acceptance. Only the
// disposable internal Docker host is reachable; no external payments.
$ids=[];$orders=[];$products=[];$keys=[];$oldOptions=[];$mu=null;$muCreated=false;
function save_qa_option(string $name,$value):void{
 global $oldOptions;
 if(!array_key_exists($name,$oldOptions))$oldOptions[$name]=get_option($name,false);
 update_option($name,$value);
}
function qa_post(string $type,string $title,string $content=''):int{
 global $ids;
 $id=wp_insert_post(['post_type'=>$type,'post_status'=>'publish','post_title'=>$title,'post_content'=>$content],true);
 if(is_wp_error($id)||!$id)throw new RuntimeException('Synthetic post fixture creation failed');
 $ids[]=(int)$id;return (int)$id;
}
function qa_key(string $label,array $scope=[]):string{
 global $keys;
 $key=Cowboy_MCP_Auth::generate_key($label,$scope);$keys[]=$key['id'];return $key['key'];
}
function local_http(string $path,string $method='GET',?array $data=null,?string $cartToken=null):array{
 if(!str_starts_with($path,'/')||str_starts_with($path,'//'))throw new RuntimeException('Invalid local route');
 $headers=['Host: qa.invalid','Accept: application/json, text/html','Content-Type: application/json'];$responseHeaders=[];
 if($cartToken!==null)$headers[]='Cart-Token: '.$cartToken;
 $ch=curl_init('http://127.0.0.1'.$path);
 $opt=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>25,CURLOPT_HEADERFUNCTION=>static function($c,$l)use(&$responseHeaders){if(str_contains($l,':')){[$k,$v]=explode(':',$l,2);$responseHeaders[strtolower(trim($k))]=trim($v);}return strlen($l);}];
 if($data!==null)$opt[CURLOPT_POSTFIELDS]=json_encode($data,JSON_THROW_ON_ERROR);
 curl_setopt_array($ch,$opt);$raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 if(!is_string($raw))throw new RuntimeException('Local HTTP transport failed');
 return ['http'=>$status,'body'=>$raw,'json'=>json_decode($raw,true),'headers'=>$responseHeaders];
}
function store(string $route,string $method='GET',?array $data=null,?string $token=null):array{
 $r=local_http('/?rest_route=/wc/store/v1/'.$route,$method,$data,$token);
 if($r['http']!==200&&$r['http']!==201){
  // No addresses, cart tokens, body, order keys or credentials in CI logs.
  $code=$r['json']['code']??'unknown';
  throw new RuntimeException('Store API '.$route.' HTTP '.$r['http'].' '.(is_string($code)&&preg_match('/^[a-z0-9_-]{1,120}$/i',$code)?$code:'unknown'));
 }
 return $r;
}
function section(string $name,callable $fn):void{
 global $fail;
 try{$fn();}catch(Throwable $e){$fail[]=$name.':'.get_class($e).':'.$e->getMessage();}
}
try {
 if(is_multisite())throw new RuntimeException('Single-site QA only');
 // This file is test-only; the install package excludes all test harnesses.
 $mud=WP_CONTENT_DIR.'/mu-plugins';
 if(!is_dir($mud)){if(!mkdir($mud,0755))throw new RuntimeException('Cannot create QA fixture directory');$muCreated=true;}
 $mu=$mud.'/wa-workflow-acceptance-qa.php';
 $fixture=<<<'PHP'
<?php
add_action('muplugins_loaded',static function(){
 if(get_option('blogname')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid')return;
 add_filter('pre_wp_mail','__return_true',PHP_INT_MAX);
 add_shortcode('wa_qa_atomic_render',static function($atts){
  $id=absint($atts['id']??0);
  if(get_post_type($id)!=='elementor_library'||get_post_meta($id,'_wa_qa_render_fixture',true)!=='1')return '';
  return \Elementor\Plugin::$instance->frontend->get_builder_content_for_display($id,true);
 });
});
PHP;
 if(file_exists($mu)||file_put_contents($mu,$fixture,LOCK_EX)!==strlen($fixture))throw new RuntimeException('QA fixture setup failed');
 $key=qa_key('Disposable workflow owner');$ro=qa_key('Disposable workflow read only',['mode'=>'read_only']);
 section('atomic-v4',function()use($key,$ro){
  $provider=\Elementor\Plugin::$instance;
  $widget=$provider->widgets_manager->get_widget_types('e-heading');
  $flex=$provider->elements_manager->get_element_types('e-flexbox');
  if(!expect(is_object($widget)&&is_object($flex)&&$provider->experiments->is_feature_active('e_atomic_elements'),'atomic_native_registry'))throw new RuntimeException('Atomic registry unavailable');
  // Use the actual Elementor native property generators, not fabricated legacy settings.
  $head=static fn(string $id,string $title,string $tag)=>[
   'id'=>$id,'elType'=>'widget','widgetType'=>'e-heading','settings'=>[
    'title'=>\Elementor\Modules\AtomicWidgets\PropTypes\Escaped_Html_Prop_Type::generate($title),
    'tag'=>\Elementor\Modules\AtomicWidgets\PropTypes\Primitives\String_Prop_Type::generate($tag)
   ],'elements'=>[]
  ];
  $container=static fn(string $id,array $children)=>['id'=>$id,'elType'=>'e-flexbox','widgetType'=>'e-flexbox','settings'=>[],'elements'=>$children];
  $old=[$container('aa11111',[$head('bb22222','WAAtomicAlphaOld','h2')]),$container('cc33333',[$head('dd44444','WAAtomicRemoveMe','h2')])];
  $new=[$container('aa11111',[$head('ee55555','WAAtomicAdded','h2')]),$container('cc33333',[$head('bb22222','WAAtomicAlphaMoved','h3')])];
  $id=qa_post('elementor_library','Disposable Atomic V4 Template');
  update_post_meta($id,'_elementor_data',wp_slash(wp_json_encode($old)));
  update_post_meta($id,'_elementor_edit_mode','builder');
  update_post_meta($id,'_elementor_template_type','container');
  update_post_meta($id,'_elementor_version',ELEMENTOR_VERSION);
  update_post_meta($id,'_wa_qa_render_fixture','1');
  // The template is the Connector mutation target. Render the same V4 document
  // through a native wp-page document: Elementor's frontend document resolver
  // treats library "container" templates differently from ordinary page docs.
  // Keep those two acceptance targets separate instead of relying on a custom
  // shortcode to impersonate Elementor's own page rendering.
  Cowboy_MCP_Tools::boot_domains();
  $page=qa_post('page','Disposable V4 Rendering');
  update_post_meta($page,'_elementor_edit_mode','builder');
  update_post_meta($page,'_elementor_template_type','wp-page');
  update_post_meta($page,'_elementor_version',ELEMENTOR_VERSION);
  $pageDocument=$provider->documents->get($page);
  expect($pageDocument->save(['elements'=>$old])===true&&cowboy_mcp_elementor_get_content($page)===$old,'atomic_native_page_fixture_saved');
  $render=static function()use($page){clean_post_cache($page);return local_http('/?page_id='.$page);};
  $before=$render();
  echo 'ATOMIC_FRONTEND_BASELINE '.json_encode(['http'=>$before['http'],'bytes'=>strlen($before['body']),'old_heading'=>str_contains($before['body'],'WAAtomicAlphaOld'),'removed_heading'=>str_contains($before['body'],'WAAtomicRemoveMe')],JSON_THROW_ON_ERROR).PHP_EOL;
  if(!expect($before['http']===200&&str_contains($before['body'],'WAAtomicAlphaOld')&&str_contains($before['body'],'WAAtomicRemoveMe'),'atomic_baseline_frontend_http'))throw new RuntimeException('Native Elementor V4 page baseline did not render');
  $r=calltool($ro,'wp_elementor_get_template',['template_id'=>$id]);
  expect($r['ok']&&($r['data']['elements']??null)===$old,'atomic_read_exact');
  $args=['template_id'=>$id,'elements'=>$new,'confirm'=>true,'dry_run'=>false];
  $r=calltool($ro,'wp_elementor_update_template',$args);
  expect(!$r['ok'],'atomic_readonly_denied');
  $r=calltool($key,'wp_elementor_update_template',$args);$cid=(int)($r['data']['change_id']??0);
  if(!expect($r['ok']&&$cid>0,'atomic_add_edit_move_remove_journal'))throw new RuntimeException('Atomic connector mutation rejected');
  $r=calltool($key,'wp_elementor_get_template',['template_id'=>$id]);
  expect($r['ok']&&($r['data']['elements']??null)===$new,'atomic_document_roundtrip');
  clean_post_cache($id);
  $wholeBefore=Cowboy_MCP_Rollback::snapshot('post',(string)$id);
  $row=Cowboy_MCP_Rollback::get_row($cid);
  $docBefore=Cowboy_MCP_Rollback::snapshot('elementor_template',(string)$id);
  expect(($row['object_type']??'')==='elementor_template'&&($row['after_hash']??'')===Cowboy_MCP_Rollback::state_hash($docBefore),'atomic_scoped_journal');
  expect($pageDocument->save(['elements'=>$new])===true&&cowboy_mcp_elementor_get_content($page)===$new,'atomic_native_page_updated');
  $after=$render();$html=$after['body'];
  clean_post_cache($id);
  $wholeAfter=Cowboy_MCP_Rollback::snapshot('post',(string)$id);
  $docAfter=Cowboy_MCP_Rollback::snapshot('elementor_template',(string)$id);
  $changedMeta=[];
  foreach(array_unique(array_merge(array_keys($wholeBefore['meta']??[]),array_keys($wholeAfter['meta']??[])))as $k){
   if(($wholeBefore['meta'][$k]??null)!==($wholeAfter['meta'][$k]??null))$changedMeta[]=$k;
  }
  sort($changedMeta);
  echo 'ATOMIC_RENDER_DIAGNOSTIC '.json_encode(['changed_meta_keys'=>$changedMeta,'whole_post_hash_changed'=>Cowboy_MCP_Rollback::state_hash($wholeBefore)!==Cowboy_MCP_Rollback::state_hash($wholeAfter),'document_hash_unchanged'=>Cowboy_MCP_Rollback::state_hash($docBefore)===Cowboy_MCP_Rollback::state_hash($docAfter)],JSON_THROW_ON_ERROR).PHP_EOL;
  expect(Cowboy_MCP_Rollback::state_hash($docBefore)===Cowboy_MCP_Rollback::state_hash($docAfter),'atomic_render_not_document_conflict');
  $dom=new DOMDocument();$errors=libxml_use_internal_errors(true);
  try{$loaded=$html!==''&&$dom->loadHTML($html,LIBXML_NONET);$xp=new DOMXPath($dom);
   $h2=$xp->query('//h2[contains(normalize-space(.),"WAAtomicAdded")]');
   $h3=$xp->query('//h3[contains(normalize-space(.),"WAAtomicAlphaMoved")]');
   expect($after['http']===200&&$loaded&&$h2->length===1&&$h3->length===1&&!str_contains($html,'WAAtomicRemoveMe')&&!str_contains($html,'WAAtomicAlphaOld'),'atomic_native_html_added_changed_removed');
   expect(strpos($html,'WAAtomicAdded')!==false&&strpos($html,'WAAtomicAlphaMoved')!==false&&strpos($html,'WAAtomicAdded')<strpos($html,'WAAtomicAlphaMoved'),'atomic_native_render_order');
  }finally{libxml_clear_errors();libxml_use_internal_errors($errors);}
  // A later real document edit must remain protected; unrelated metadata must not be
  // overwritten. Restore only our synthetic competing edit before the valid undo.
  $afterRaw=get_post_meta($id,'_elementor_data',true);
  $foreign=$new;$foreign[1]['elements'][0]['settings']['title']=\Elementor\Modules\AtomicWidgets\PropTypes\Escaped_Html_Prop_Type::generate('WAAtomicIndependentEdit');
  $foreignRaw=wp_json_encode($foreign);
  update_post_meta($id,'_elementor_data',wp_slash($foreignRaw));
  update_post_meta($id,'_wa_qa_independent_meta','keep-later-change');
  $conflict=calltool($key,'wp_undo_change',['change_id'=>$cid,'confirm'=>true,'dry_run'=>false]);
  clean_post_cache($id);
  expect(!$conflict['ok']&&get_post_meta($id,'_elementor_data',true)===$foreignRaw,'atomic_real_edit_conflict_preserved');
  update_post_meta($id,'_elementor_data',wp_slash($afterRaw));
  $r=calltool($key,'wp_undo_change',['change_id'=>$cid,'confirm'=>true,'dry_run'=>false]);
  $redo=(int)($r['data']['redo_change_id']??0);
  $read=calltool($key,'wp_elementor_get_template',['template_id'=>$id]);
  clean_post_cache($id);
  expect($r['ok']&&($r['data']['verified']??false)===true&&$read['ok']&&($read['data']['elements']??null)===$old&&get_post_meta($id,'_elementor_data',true)===wp_json_encode($old),'atomic_undo_exact');
  expect(get_post_meta($id,'_wa_qa_independent_meta',true)==='keep-later-change','atomic_unrelated_metadata_preserved');
  expect($pageDocument->save(['elements'=>$old])===true&&cowboy_mcp_elementor_get_content($page)===$old,'atomic_native_page_restored');
  $restored=$render();expect($restored['http']===200&&str_contains($restored['body'],'WAAtomicAlphaOld')&&str_contains($restored['body'],'WAAtomicRemoveMe')&&!str_contains($restored['body'],'WAAtomicAdded')&&!str_contains($restored['body'],'WAAtomicAlphaMoved'),'atomic_restored_frontend');
  if($redo>0){
   $r=calltool($key,'wp_undo_change',['change_id'=>$redo,'confirm'=>true,'dry_run'=>false]);
   $read=calltool($key,'wp_elementor_get_template',['template_id'=>$id]);
   expect($pageDocument->save(['elements'=>$new])===true&&cowboy_mcp_elementor_get_content($page)===$new,'atomic_native_page_redone');
   $rendered=$render();
   expect($r['ok']&&($r['data']['verified']??false)===true&&$read['ok']&&($read['data']['elements']??null)===$new&&str_contains($rendered['body'],'WAAtomicAlphaMoved')&&!str_contains($rendered['body'],'WAAtomicRemoveMe'),'atomic_redo_rendered');
   clean_post_cache($id);expect(get_post_meta($id,'_wa_qa_independent_meta',true)==='keep-later-change','atomic_redo_preserves_unrelated_metadata');
  }else{expect(false,'atomic_redo_rendered');expect(false,'atomic_redo_preserves_unrelated_metadata');}

 });
 section('checkout-hpos',function()use($key,$ro){
  global $products,$orders;
  foreach([
   'woocommerce_custom_orders_table_enabled'=>'yes','woocommerce_custom_orders_table_data_sync_enabled'=>'no',
   'woocommerce_currency'=>'USD','woocommerce_default_country'=>'US:CA',
   'woocommerce_allowed_countries'=>'all','woocommerce_calc_taxes'=>'no','woocommerce_manage_stock'=>'yes',
   'woocommerce_enable_guest_checkout'=>'yes','woocommerce_enable_signup_and_login_from_checkout'=>'no',
   'woocommerce_coming_soon'=>'no','woocommerce_bacs_settings'=>['enabled'=>'yes','title'=>'QA Offline Transfer','description'=>'Synthetic no transfer','instructions'=>''],
   'woocommerce_bacs_accounts'=>[],'woocommerce_cod_settings'=>['enabled'=>'no'],'woocommerce_cheque_settings'=>['enabled'=>'no']
  ]as $n=>$v)save_qa_option($n,$v);
  $checkout=qa_post('page','Disposable checkout','[woocommerce_checkout]');
  save_qa_option('woocommerce_checkout_page_id',$checkout);
  $product=new WC_Product_Simple();
  $product->set_name('WA QA synthetic virtual item');$product->set_status('publish');$product->set_regular_price('19.00');$product->set_price('19.00');$product->set_virtual(true);$product->set_manage_stock(true);$product->set_stock_quantity(7);$product->set_stock_status('instock');$pid=$product->save();
  if(!$pid)throw new RuntimeException('Product fixture failed');$products[]=(int)$pid;
  $cart=store('cart');$token=$cart['headers']['cart-token']??'';
  if(!expect(is_string($token)&&strlen($token)>20&&empty($cart['json']['items']),'checkout_native_empty_cart_token'))throw new RuntimeException('Store API cart token missing');
  $cart=store('cart/add-item','POST',['id'=>$pid,'quantity'=>2],$token);$token=$cart['headers']['cart-token']??$token;
  expect(count($cart['json']['items']??[])===1&&($cart['json']['items'][0]['quantity']??0)===2&&(int)($cart['json']['totals']['total_price']??0)===3800,'checkout_native_cart_quantity_total');
  $address=['first_name'=>'Synthetic','last_name'=>'Customer','company'=>'','address_1'=>'100 QA Example Street','address_2'=>'','city'=>'Los Angeles','state'=>'CA','postcode'=>'90001','country'=>'US','email'=>'synthetic-checkout@example.invalid','phone'=>'2025550100'];
  $shipping=$address;unset($shipping['email'],$shipping['phone']);
  $result=store('checkout','POST',['billing_address'=>$address,'shipping_address'=>$shipping,'payment_method'=>'bacs','payment_data'=>[],'create_account'=>false,'customer_note'=>'Disposable workflow order'],$token);
  $oid=(int)($result['json']['order_id']??0);if($oid>0)$orders[]=$oid;
  if(!expect($oid>0&&($result['json']['payment_result']['payment_status']??'')==='success','checkout_store_api_success'))throw new RuntimeException('Native checkout did not create an order');
  $order=wc_get_order($oid);
  if(!expect($order instanceof WC_Order&&$order->get_payment_method()==='bacs'&&$order->get_status()==='on-hold'&&(float)$order->get_total()===38.0&&$order->get_customer_id()===0,'checkout_offline_on_hold_total_guest'))throw new RuntimeException('Unexpected order data');
  expect(\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),'checkout_hpos_enabled');
  global $wpdb;
  $row=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d',$wpdb->prefix.'wc_orders',$oid));
  expect((int)$row===$oid,'checkout_hpos_persisted');
  clean_post_cache($pid);wc_delete_product_transients($pid);
  expect(wc_get_product($pid)->get_stock_quantity()===5,'checkout_native_stock_reduced');
  $r=calltool($ro,'wp_woo_get_order',['order_id'=>$oid]);$d=$r['data']??[];
  expect($r['ok']&&($d['id']??0)===$oid&&($d['status']??'')==='on-hold'&&(float)($d['total']??0)===38.0&&($d['line_items'][0]['product_id']??0)===$pid&&($d['line_items'][0]['quantity']??0)===2,'checkout_connector_read_order');
  $r=calltool($ro,'wp_woo_update_order',['order_id'=>$oid,'status'=>'cancelled','confirm'=>true,'dry_run'=>false]);
  expect(!$r['ok'],'checkout_readonly_change_denied');
  $note=$order->get_customer_note();
  $r=calltool($key,'wp_woo_update_order',['order_id'=>$oid,'customer_note'=>'Disposable connector note','confirm'=>true,'dry_run'=>false]);$cid=(int)($r['data']['change_id']??0);
  $read=calltool($key,'wp_woo_get_order',['order_id'=>$oid]);
  $changed=expect($r['ok']&&$cid>0&&($read['data']['customer_note']??null)==='Disposable connector note','checkout_connector_update_journal');
  if($changed){
   $r=calltool($key,'wp_undo_change',['change_id'=>$cid,'confirm'=>true,'dry_run'=>false]);
   $read=calltool($key,'wp_woo_get_order',['order_id'=>$oid]);
   expect($r['ok']&&($read['data']['customer_note']??null)===$note&&($read['data']['status']??'')==='on-hold','checkout_connector_undo_note');
  }else expect(false,'checkout_connector_undo_note');
  $r=calltool($key,'wp_woo_update_order',['order_id'=>$oid,'status'=>'cancelled','confirm'=>true,'dry_run'=>false]);
  $read=calltool($key,'wp_woo_get_order',['order_id'=>$oid]);
  clean_post_cache($pid);wc_delete_product_transients($pid);
  expect($r['ok']&&($read['data']['status']??'')==='cancelled'&&wc_get_product($pid)->get_stock_quantity()===7,'checkout_connector_cancel_and_restock');
 });
}catch(Throwable $e){$fail[]='setup:'.get_class($e).':'.$e->getMessage();}
finally {
 foreach($keys as $id)Cowboy_MCP_Auth::revoke_key($id);
 foreach($orders as $id){$order=wc_get_order($id);if($order instanceof WC_Order)$order->delete(true);}
 foreach($products as $id){$p=wc_get_product($id);if($p)$p->delete(true);}
 foreach(array_reverse($ids)as $id)wp_delete_post($id,true);
 foreach($oldOptions as $name=>$value){if($value===false)delete_option($name);else update_option($name,$value);}
 if($mu!==null&&is_file($mu))unlink($mu);
 if($muCreated&&is_dir($mud)&&count(scandir($mud))===2)rmdir($mud);
}
$clean=$mu===null||!file_exists($mu);
foreach($orders as $id)$clean=$clean&&!wc_get_order($id);
foreach($products as $id)$clean=$clean&&!wc_get_product($id);
foreach($ids as $id)$clean=$clean&&!get_post($id);
expect($clean,'workflow_fixture_cleanup');
echo json_encode(['suite'=>'native-workflow-acceptance','checks_passed'=>count($checks),'passed'=>$checks,'failed'=>$fail,'browser_editor'=>'NOT_RUN','external_payment'=>'NOT_RUN','atomic_feature_enabled_in_disposable_site'=>true],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
