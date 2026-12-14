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
$r->getMethod('load_domains')->invoke(null,false);
$ms=(hrtime(true)-$t)/1000000;
$defs=$r->getProperty('tools')->getValue();
$handlers=$r->getProperty('handlers')->getValue();
$map=$r->getProperty('tool_map')->getValue();
$names=array_column($defs,'name');
if(count($names)!==count(array_unique($names))||count($names)!==count($map)||array_diff($names,array_keys($handlers))||array_diff(array_keys($handlers),$names))throw new RuntimeException('Registry definition/handler mismatch');
foreach($handlers as $handler)if(!is_callable($handler))throw new RuntimeException('Non-callable handler');
foreach(['wp_read_file','wp_write_file','wp_delete_file','wp_cache_get_inventory','wp_read_batch','wp_custom_css_inspect','wp_custom_css_update','wp_custom_css_patch'] as $name)if(!isset($map[$name]))throw new RuntimeException('Missing expected tool '.$name);
foreach(['wp_elementor_audit_atomic_readiness','wp_elementor_check_contrast'] as $name)if(isset($map[$name])!==$all)throw new RuntimeException('Conditional registration '.$name);
if(($map['wp_read_batch']['annotations']['readOnlyHint']??null)!==true||($map['wp_read_batch']['inputSchema']['properties']['calls']['maxItems']??null)!==25)throw new RuntimeException('Read batch security/bound contract');
$schema=$map['wp_delete_file']['inputSchema'];
if(!in_array('expected_sha256',$schema['required']??[],true))throw new RuntimeException('Missing delete checksum contract');
echo json_encode(['profile'=>$all?'synthetic-optional-providers':'core-only','registered_tools'=>count($names),'handler_count'=>count($handlers),'duplicates'=>0,'registry_load_ms'=>round($ms,3),'peak_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR).PHP_EOL;
