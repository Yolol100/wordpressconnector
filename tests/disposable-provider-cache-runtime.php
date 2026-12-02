<?php
/** Disposable real provider compatibility only. Use native PHP bootstrap, not WP-CLI's memory settings. */
$root=realpath(getenv('RUNNER_TEMP').'/connector-combined-wordpress');
if (PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('WPCONNECTOR_QA_DISPOSABLE')!=='1'
    ||!$root||!is_file($root.'/wp-load.php')||ini_parse_quantity(ini_get('memory_limit'))!==256*1024*1024) {
    throw new RuntimeException('Unexpected fixture environment or PHP startup memory ceiling.');
}
$_SERVER['HTTP_HOST']='127.0.0.1:8765';
$_SERVER['SERVER_NAME']='127.0.0.1';
$_SERVER['SERVER_PORT']='8765';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/';
require $root.'/wp-load.php';
if (wp_get_environment_type()!=='local'||home_url('/')!=='http://127.0.0.1:8765/'||realpath(ABSPATH)!==$root) {
    throw new RuntimeException('Unexpected bootstrapped fixture environment.');
}
wp_set_current_user((int)get_user_by('login','admin')->ID);
(static function (): void {
$check=static function(bool $ok,string $label):void { if(!$ok)throw new RuntimeException($label);echo "PASS $label\n"; };
require_once ABSPATH.'wp-admin/includes/plugin.php';
foreach(array('wordpressconnector'=>'1.20.19','elementor'=>'4.3.5','woocommerce'=>'11.3.1','advanced-custom-fields'=>'6.8.12','wordpress-seo'=>'28.7','redis-cache'=>'3.0.2') as $slug=>$version){
    $matches=array_filter(get_plugins(),static function($meta,$file)use($slug){return strpos($file,$slug.'/')===0;},ARRAY_FILTER_USE_BOTH);
    $active=array_filter($matches,static function($meta,$file)use($version){return $meta['Version']===$version&&is_plugin_active($file);},ARRAY_FILTER_USE_BOTH);
    $check(count($active)===1,'pinned active provider '.$slug.' '.$version);
}
echo 'Effective memory limit: '.ini_get('memory_limit').'; Redis: '.(int)extension_loaded('redis').'; mysqli: '.(int)extension_loaded('mysqli').'; ZIP: '.(int)extension_loaded('zip').'; persistent cache: '.(int)wp_using_ext_object_cache()."\n";
$check(ini_parse_quantity(ini_get('memory_limit'))===256*1024*1024, '256 MiB effective PHP ceiling after native bootstrap');
$check(wp_using_ext_object_cache() && extension_loaded('redis') && extension_loaded('mysqli') && extension_loaded('zip'), 'required extensions and cache');
$check(current_user_can('manage_options'),'fixture administrator');
$id=wp_insert_post(wp_slash(array('post_title'=>'Combined provider fixture','post_type'=>'page','post_status'=>'publish','post_content'=>'<!-- wp:paragraph --><p>Fixture content</p><!-- /wp:paragraph -->')),true);
$check(is_int($id)&&$id>0,'created independent native page');
acf_add_local_field_group(array('key'=>'group_connector_fixture','title'=>'Fixture fields','fields'=>array(array('key'=>'field_connector_fixture','name'=>'fixture_text','label'=>'Fixture text','type'=>'text')),'location'=>array(array(array('param'=>'post_type','operator'=>'==','value'=>'page')))));
update_field('field_connector_fixture','Before fixture',$id);
$acf=new \Webactueel\WordPressConnector\Adapters\AcfAdapter();
$read=$acf->get(array('target'=>$id,'fields'=>array('fixture_text')));
$check(($read['fields']['fixture_text']??null)==='Before fixture','real ACF read');
$preview=$acf->update(array('target'=>$id,'fields'=>array('fixture_text'=>'After fixture')),array('dry_run'=>true));
$check(get_field('fixture_text',$id,false)==='Before fixture','ACF dry run preserves value');
$write=$acf->update(array('target'=>$id,'fields'=>array('fixture_text'=>'After fixture')),array('dry_run'=>false));
$check(($write['after']['fixture_text']??null)==='After fixture'&&get_field('fixture_text',$id,false)==='After fixture','ACF update and native readback');
$yoast=new \Webactueel\WordPressConnector\Adapters\YoastAdapter();
$seo=$yoast->inspect(array('id'=>$id),array());
$check(($seo['yoast_active']??false)===true,'real Yoast inspection');
$yoast->update(array('id'=>$id,'fields'=>array('title'=>'Fixture SEO')),array('dry_run'=>false));
$check(get_post_meta($id,'_yoast_wpseo_title',true)==='Fixture SEO','native Yoast metadata readback');
$blocks=(new \Webactueel\WordPressConnector\Adapters\GutenbergAdapter())->inspect(array('id'=>$id));
$check(($blocks['blocks'][0]['blockName']??null)==='core/paragraph','Gutenberg document read with all providers active');
$cap=(new \Webactueel\WordPressConnector\Adapters\ElementorCapabilitiesAdapter())->capabilities(array(),array());
$check(($cap['available']??false)===true,'Elementor capability inspection');
$cache=(new \Webactueel\WordPressConnector\Adapters\CacheMaintenanceAdapter())->capabilities();
$check(!empty($cache['layers']['elementor']['available']),'native Elementor cache capability read');
$product=new WC_Product_Simple();
$product->set_name('Synthetic product');
$product->set_regular_price('10.00');
$product->set_status('publish');
$product_id=$product->save();
$order=wc_create_order();
$check($product_id>0&&$order instanceof WC_Order,'native WooCommerce product and order creation');
$order->add_product($product,1);
$order->calculate_totals();
$order->save();
$fresh=wc_get_order($order->get_id());
$check($fresh instanceof WC_Order&&count($fresh->get_items())===1&&wc_format_decimal($fresh->get_total(),2)==='10.00','WooCommerce order readback; no payment');
$check(\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),'real WooCommerce HPOS mode');
$check(get_field('fixture_text',$id,false)==='After fixture'&&get_post_meta($id,'_yoast_wpseo_title',true)==='Fixture SEO','cross-provider state isolation');
$check(ini_parse_quantity(ini_get('memory_limit'))===256*1024*1024 && memory_get_peak_usage(true)<=256*1024*1024,'memory ceiling respected throughout provider checks');
echo 'Peak memory bytes: '.memory_get_peak_usage(true)."\n";
echo "COMBINED PROVIDERS AND CACHE PASS\n";
})();
