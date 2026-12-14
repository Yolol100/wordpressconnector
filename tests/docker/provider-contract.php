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
$full=Cowboy_MCP_Auth::generate_key('Docker provider QA');$key=$full['key'];
$fixturePosts=[];$groupId=0;
function section(string $name,callable $fn):void{global $fail;try{$fn();}catch(Throwable $e){$fail[]=$name.': '.get_class($e).': '.$e->getMessage();}}
function fixture(string $title,string $type='page',string $content=''):int{global $fixturePosts;$id=wp_insert_post(['post_type'=>$type,'post_title'=>$title,'post_status'=>'draft','post_content'=>$content],true);if(is_wp_error($id)||!$id)throw new RuntimeException('fixture creation failed');$fixturePosts[]=(int)$id;return (int)$id;}
try {
 expect(defined('ELEMENTOR_VERSION')&&class_exists('\Elementor\Plugin'),'elementor_loaded');
 expect(defined('WC_VERSION')&&class_exists('WooCommerce'),'woocommerce_loaded');
 expect(defined('ACF_VERSION')&&function_exists('acf_get_field_groups'),'acf_loaded');
 $r=rpc($key,'initialize',['protocolVersion'=>'2025-11-25','capabilities'=>(object)[],'clientInfo'=>['name'=>'Provider Docker QA','version'=>'1']]);$session=$r['session'];expect($r['http']===200&&!empty($session),'providers_mcp_initialize');
 section('registry',function()use($key,$session){
   $r=rpc($key,'tools/list',[],$session);$names=array_column($r['json']['result']['tools']??[],'name');
   expect($r['http']===200&&count($names)>0&&count($names)===count(array_unique($names)),'providers_mcp_unique_tools');
   Cowboy_MCP_Tools::boot_domains();$ref=new ReflectionClass(Cowboy_MCP_Tools::class);$map=$ref->getProperty('tool_map')->getValue();$handlers=$ref->getProperty('handlers')->getValue();
   expect(count($map)===count($handlers)&&!array_diff(array_keys($map),array_keys($handlers)),'real_registry_handlers');
   foreach(['wp_elementor_audit_atomic_readiness','wp_woo_get_product','wp_acf_get_field','wp_edit_blocks'] as $n)expect(isset($map[$n]),'register_'.$n);
   $GLOBALS['registry_count']=count($map);
 });
 section('elementor',function()use($key,$session){
   $id=fixture('WA Elementor fixture','elementor_library');
   $old=[['id'=>'qa111aaa','elType'=>'container','settings'=>[],'elements'=>[['id'=>'qa222bbb','elType'=>'widget','widgetType'=>'heading','settings'=>['title'=>'Original'],'elements'=>[]]]]];
   update_post_meta($id,'_elementor_data',wp_slash(wp_json_encode($old)));update_post_meta($id,'_elementor_edit_mode','builder');update_post_meta($id,'_elementor_template_type','container');
   $r=calltool($key,'wp_elementor_get_template',['template_id'=>$id],$session);expect($r['ok']&&($r['data']['elements']??null)===$old,'elementor_read_native');
   $r=calltool($key,'wp_elementor_audit_atomic_readiness',['post_id'=>$id],$session);expect($r['ok']&&($r['data']['elements']??0)===2,'elementor_structure_native');
   $r=calltool($key,'wp_elementor_check_contrast',['foreground'=>'#000000','background'=>'#ffffff'],$session);expect($r['ok']&&($r['data']['ratio']??0)==21,'elementor_contrast');
   $new=$old;$new[0]['elements'][0]['settings']['title']='Changed fixture';
   $bad=$new;$bad[0]['elements'][]=$bad[0]['elements'][0];
   $r=calltool($key,'wp_elementor_update_template',['template_id'=>$id,'elements'=>$bad,'confirm'=>true],$session);
   clean_post_cache($id);expect(!$r['ok']&&json_decode(get_post_meta($id,'_elementor_data',true),true)===$old,'elementor_duplicate_rejected');
   $r=calltool($key,'wp_elementor_update_template',['template_id'=>$id,'elements'=>$new],$session);
   clean_post_cache($id);expect(!$r['ok']&&!empty($r['data']['confirmation_required'])&&json_decode(get_post_meta($id,'_elementor_data',true),true)===$old,'elementor_safe_mode');
   $r=calltool($key,'wp_elementor_update_template',['template_id'=>$id,'elements'=>$new,'confirm'=>true],$session);
   clean_post_cache($id);$cid=(int)($r['data']['change_id']??0);
   $ok=expect($r['ok']&&$cid>0&&json_decode(get_post_meta($id,'_elementor_data',true),true)===$new,'elementor_write_and_journal');
   if($ok){$r=calltool($key,'wp_undo_change',['change_id'=>$cid,'confirm'=>true],$session);clean_post_cache($id);expect($r['ok']&&json_decode(get_post_meta($id,'_elementor_data',true),true)===$old,'elementor_undo_native');}
   $r=calltool($key,'wp_elementor_list_widgets',[],$session);expect($r['ok'],'elementor_real_widget_list');
   $r=calltool($key,'wp_elementor_get_widget_schema',['widget_type'=>'heading'],$session);
   expect($r['ok']&&!empty($r['data']['controls']),'elementor_native_widget_schema');
   $r=calltool($key,'wp_elementor_get_atomic_style_schema',[],$session);
   expect($r['ok']&&!empty($r['data']['schema']),'elementor_native_atomic_style_schema');
   $r=calltool($key,'wp_elementor_get_global_styles',[],$session);expect($r['ok'],'elementor_kit_read');
 });
 section('gutenberg',function()use($key,$session){
   $old="<!-- wp:paragraph -->\n<p>Original fixture</p>\n<!-- /wp:paragraph -->";$id=fixture('WA Gutenberg fixture','page',$old);
   $r=calltool($key,'wp_list_blocks',['post_id'=>$id,'full'=>true],$session);$hash=$r['data']['content_hash']??'';$ok=expect($r['ok']&&strlen($hash)===32&&count($r['data']['blocks']??[])>0,'gutenberg_read_native');
   if($ok){
     $args=['post_id'=>$id,'expected_hash'=>$hash,'operations'=>[['op'=>'update','path'=>'0','content'=>'<p>Changed fixture</p>']]];
     $r=calltool($key,'wp_edit_blocks',$args+['dry_run'=>true],$session);clean_post_cache($id);expect($r['ok']&&get_post($id)->post_content===$old,'gutenberg_preview_no_write');
     $r=calltool($key,'wp_edit_blocks',$args,$session);clean_post_cache($id);$cid=(int)($r['data']['change_id']??0);
     $ok=expect($r['ok']&&$cid>0&&str_contains(get_post($id)->post_content,'Changed fixture'),'gutenberg_write_native');
     if($ok){$r=calltool($key,'wp_edit_blocks',$args,$session);expect(!$r['ok'],'gutenberg_stale_hash_rejected');$r=calltool($key,'wp_undo_change',['change_id'=>$cid,'confirm'=>true],$session);clean_post_cache($id);expect($r['ok']&&get_post($id)->post_content===$old,'gutenberg_undo_native');}
   }
 });
 section('woocommerce_exact_reads',function()use($key,$session){
   $ro=Cowboy_MCP_Auth::generate_key('Woo exact read fixture',['mode'=>'read_only']);$read=$ro['key'];
   $aid=0;$zone=null;$parent=null;$variation=null;
   try{
     $aid=wc_create_attribute(['name'=>'WA QA exact','slug'=>'waqa-exact','type'=>'select','order_by'=>'menu_order','has_archives'=>false]);
     if(is_wp_error($aid)||!$aid)throw new RuntimeException('Attribute fixture failed');
     $r=calltool($read,'wp_woo_list_attributes');
     $attrs=array_column($r['data']['attributes']??[],'name','id');
     expect($r['ok']&&($attrs[$aid]??null)==='waqa-exact','woo_native_global_attributes');
     $r=calltool($read,'wp_woo_list_tax_classes');
     $classes=$r['data']['classes']??[];
     expect($r['ok']&&($classes[0]['slug']??null)===''&&count($classes)===1+count(WC_Tax::get_tax_classes()),'woo_native_tax_classes');
     $zone=new WC_Shipping_Zone();$zone->set_zone_name('WA exact zone');$zone->add_location('NL','country');$zone->save();
     $zid=(int)$zone->get_id();
     $r=calltool($read,'wp_woo_get_shipping_zone',['zone_id'=>$zid]);
     expect($r['ok']&&($r['data']['id']??null)===$zid&&($r['data']['locations'][0]['code']??null)==='NL','woo_exact_shipping_zone');
     $r=calltool($read,'wp_woo_get_shipping_zone',['zone_id'=>0]);
     expect($r['ok']&&($r['data']['id']??null)===0,'woo_rest_of_world_zone');
     expect(!calltool($read,'wp_woo_get_shipping_zone',['zone_id'=>2147483647])['ok'],'woo_missing_shipping_zone_denied');
     $parent=new WC_Product_Variable();$parent->set_name('WA exact variable');$parent->set_status('draft');$parent->save();
     $variation=new WC_Product_Variation();$variation->set_parent_id($parent->get_id());$variation->set_regular_price('19.50');$variation->save();
     $r=calltool($read,'wp_woo_get_variation',['product_id'=>(int)$parent->get_id(),'variation_id'=>(int)$variation->get_id()]);
     expect($r['ok']&&($r['data']['id']??null)===(int)$variation->get_id()&&($r['data']['parent_id']??null)===(int)$parent->get_id()&&($r['data']['regular_price']??null)==='19.50','woo_exact_variation_parent');
     expect(!calltool($read,'wp_woo_get_variation',['product_id'=>(int)$variation->get_id(),'variation_id'=>(int)$variation->get_id()])['ok'],'woo_wrong_variation_parent_denied');
   }finally{
     if($variation instanceof WC_Product_Variation)$variation->delete(true);
     if($parent instanceof WC_Product_Variable)$parent->delete(true);
     if($zone instanceof WC_Shipping_Zone&&$zone->get_id())$zone->delete(true);
     if(is_int($aid)&&$aid>0)wc_delete_attribute($aid);
     Cowboy_MCP_Auth::revoke_key($ro['id']);
   }
 });
 section('woocommerce',function()use($key,$session){
   global $fixturePosts;
   $r=calltool($key,'wp_woo_create_product',['name'=>'WA synthetic product','type'=>'simple','status'=>'draft','regular_price'=>'19.00','sku'=>'WA-QA-'.bin2hex(random_bytes(4)),'manage_stock'=>true,'stock_quantity'=>7],$session);
   $id=(int)($r['data']['id']??$r['data']['product_id']??0);if($id>0)$fixturePosts[]=$id;
   $p=$id?wc_get_product($id):null;
   $ok=expect($r['ok']&&$p&&$p->get_status()==='draft'&&$p->get_stock_quantity()===7,'woo_create_native');
   if($ok){
     $r=calltool($key,'wp_woo_get_product',['product_id'=>$id],$session);expect($r['ok'],'woo_read_native');
     $r=calltool($key,'wp_woo_update_product',['product_id'=>$id,'regular_price'=>'24.00','stock_quantity'=>3],$session);clean_post_cache($id);wc_delete_product_transients($id);$p=wc_get_product($id);$cid=(int)($r['data']['change_id']??0);
     $ok=expect($r['ok']&&$cid>0&&(float)$p->get_regular_price()===24.0&&$p->get_stock_quantity()===3,'woo_write_native');
     if($ok){$r=calltool($key,'wp_undo_change',['change_id'=>$cid,'confirm'=>true],$session);clean_post_cache($id);wc_delete_product_transients($id);$p=wc_get_product($id);expect($r['ok']&&(float)$p->get_regular_price()===19.0&&$p->get_stock_quantity()===7,'woo_undo_native');}
   }
 });
 section('acf',function()use($key,$session){
   global $groupId;
   $id=fixture('WA ACF fixture');
   $group=acf_import_field_group(['key'=>'group_wa_qa_docker','title'=>'WA QA Fields','fields'=>[['key'=>'field_wa_qa_docker','label'=>'QA field','name'=>'wa_qa_field','type'=>'text']],'location'=>[[['param'=>'post_type','operator'=>'==','value'=>'page']]],'active'=>true]);
   $groupId=(int)($group['ID']??0);
   expect($groupId>0,'acf_persisted_field_group');
   update_field('field_wa_qa_docker','Original',$id);
   $r=calltool($key,'wp_acf_get_field',['field_name'=>'field_wa_qa_docker','object_id'=>(string)$id],$session);expect($r['ok'],'acf_read_native');
   $r=calltool($key,'wp_acf_update_field',['field_name'=>'field_wa_qa_docker','object_id'=>(string)$id,'value'=>'Changed'],$session);
   clean_post_cache($id);$cid=(int)($r['data']['change_id']??0);
   $ok=expect($r['ok']&&$cid>0&&get_post_meta($id,'wa_qa_field',true)==='Changed','acf_write_native');
   if($ok){$r=calltool($key,'wp_undo_change',['change_id'=>$cid,'confirm'=>true],$session);clean_post_cache($id);expect($r['ok']&&get_post_meta($id,'wa_qa_field',true)==='Original','acf_undo_native');}
 });
}finally{
  Cowboy_MCP_Auth::revoke_key($full['id']);
  foreach(array_reverse($fixturePosts) as $id)wp_delete_post($id,true);
  if($groupId>0)acf_delete_field_group($groupId);
}
echo json_encode(['wordpress'=>get_bloginfo('version'),'elementor'=>defined('ELEMENTOR_VERSION')?ELEMENTOR_VERSION:null,'woo'=>defined('WC_VERSION')?WC_VERSION:null,'acf'=>defined('ACF_VERSION')?ACF_VERSION:null,'registry_count'=>$GLOBALS['registry_count']??null,'checks_passed'=>count($checks),'passed'=>$checks,'failed'=>$fail],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
