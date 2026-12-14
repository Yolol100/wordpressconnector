<?php
// Offline registry contract; no WordPress bootstrap or live integrations.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH',__DIR__.'/');
define('COWBOY_MCP_PATH',dirname(__DIR__).'/');
define('COWBOY_MCP_VERSION','1.7.10');
function get_option($name,$default=false){return $default;}
function wp_json_encode($value,$flags=0){return json_encode($value,$flags);}
function apply_filters($name,$value,...$args){return $value;}
function did_action($name){return 0;}
function wp_is_block_theme(){return false;}
function get_bloginfo($key){return '6.9';}
function get_stylesheet(){return 'fixture';}
function get_template(){return 'fixture';}
function __($text,$domain=null){return $text;}
function is_multisite(){return false;}
class FixtureProvider {}
$all=($argv[1]??'core')==='all';
if($all){
    foreach(['WooCommerce','WC_Customer','WC_Coupon','WPSEO_Options','GFAPI','Elementor\\Plugin','FLBuilderModel','FLBuilder','SiteOrigin_Panels','wordfence','Tribe__Events__Main'] as $class)class_alias(FixtureProvider::class,$class);
    function acf_get_field_groups(){return [];}
    function wc_get_products(){return [];}
    function wc_get_orders(){return [];}
    function tribe_events(){return null;}
}
require COWBOY_MCP_PATH.'includes/class-mcp-tools.php';
require COWBOY_MCP_PATH.'includes/class-mcp-security.php';
require COWBOY_MCP_PATH.'includes/class-mcp-compat.php';
$r=new ReflectionClass(Cowboy_MCP_Tools::class);
$t=hrtime(true);
$load=$r->getMethod('load_domains');
if(PHP_VERSION_ID<80100)$load->setAccessible(true);
$load->invoke(null,false);
$ms=(hrtime(true)-$t)/1000000;
$readProperty=static function(string $name)use($r){
    $property=$r->getProperty($name);
    if(PHP_VERSION_ID<80100)$property->setAccessible(true);
    return $property->getValue();
};
$defs=$readProperty('tools');
$handlers=$readProperty('handlers');
$map=$readProperty('tool_map');
$names=array_column($defs,'name');
if(count($names)!==count(array_unique($names))||count($names)!==count($map)||array_diff($names,array_keys($handlers))||array_diff(array_keys($handlers),$names))throw new RuntimeException('Registry definition/handler mismatch');
foreach($handlers as $handler)if(!is_callable($handler))throw new RuntimeException('Non-callable handler');
foreach(['wp_read_file','wp_write_file','wp_delete_file','wp_cache_get_inventory','wp_read_batch','wp_custom_css_inspect','wp_custom_css_update','wp_custom_css_patch'] as $name)if(!isset($map[$name]))throw new RuntimeException('Missing expected tool '.$name);
foreach(['wp_get_term','wp_get_comment','wp_get_media','wp_get_menu','wp_get_option','wp_site_identity_inspect','wp_get_theme_mod','wp_list_roles','wp_list_cron','wp_provider_settings_inspect'] as $name)if(!isset($map[$name])||($map[$name]['annotations']['readOnlyHint']??null)!==true)throw new RuntimeException('Missing exact core read '.$name);
foreach(['wp_woo_list_tax_classes','wp_woo_get_shipping_zone','wp_woo_list_attributes','wp_woo_get_variation'] as $name)if(isset($map[$name])!==$all||($all&&($map[$name]['annotations']['readOnlyHint']??null)!==true))throw new RuntimeException('Conditional exact Woo read '.$name);
foreach(['wp_site_identity_update','wp_post_literal_replace','wp_provider_setting_update'] as $name)if(!isset($map[$name])||($map[$name]['annotations']['readOnlyHint']??null)!==false||($map[$name]['annotations']['destructiveHint']??null)!==true)throw new RuntimeException('Missing guarded text mutation '.$name);
foreach(['wp_elementor_audit_atomic_readiness','wp_elementor_check_contrast'] as $name)if(isset($map[$name])!==$all)throw new RuntimeException('Conditional registration '.$name);
if(($map['wp_read_batch']['annotations']['readOnlyHint']??null)!==true||($map['wp_read_batch']['inputSchema']['properties']['calls']['maxItems']??null)!==25)throw new RuntimeException('Read batch security/bound contract');
$schema=$map['wp_delete_file']['inputSchema'];
if(!in_array('expected_sha256',$schema['required']??[],true))throw new RuntimeException('Missing delete checksum contract');
// The journal uses the common audit redactor once; prove exact byte count and
// absence of preprocessed CSS, without accessing any real journal or database.
require_once COWBOY_MCP_PATH.'includes/class-mcp-audit-log.php';
require_once COWBOY_MCP_PATH.'includes/class-mcp-rollback.php';
$preview=(new ReflectionClass(Cowboy_MCP_Rollback::class))->getMethod('preview_state');
if(PHP_VERSION_ID<80100)$preview->setAccessible(true);
$sample='.test { color: red; }';
$masked=$preview->invoke(null,['css'=>$sample,'preprocessed'=>'private source','stylesheet'=>'fixture'],'custom_css','fixture');
if(($masked['css']??null)!=='(Additional CSS, '.strlen($sample).' bytes)'||array_key_exists('preprocessed',$masked))throw new RuntimeException('CSS journal projection mismatch');
echo json_encode(['profile'=>$all?'synthetic-optional-providers':'core-only','registered_tools'=>count($names),'handler_count'=>count($handlers),'duplicates'=>0,'registry_load_ms'=>round($ms,3),'peak_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR).PHP_EOL;
