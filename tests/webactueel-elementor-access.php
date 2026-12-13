<?php
// Offline tests for real Elementor handlers; no site or provider access.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
define('ABSPATH', __DIR__);
define('COWBOY_MCP_PATH', dirname(__DIR__).'/');
class WP_Error { public function __construct(public string $code, public string $message) {} }
function is_wp_error($v):bool{return $v instanceof WP_Error;}
class Cowboy_MCP_Tools {
 public static function tool($name,$desc,$props,$annotations=[],$output=[]):array{return compact('name','annotations');}
 public static function domain_available($f):bool{return true;}
}
class Cowboy_MCP_Security {
 public static function value_risk(string $v,string $k=''):int{return str_contains($v,'<script>')?1:0;}
}
function get_post($id){return in_array($id,[7,8],true)?(object)['ID'=>$id,'post_type'=>$id===7?'elementor_library':'page','post_title'=>'Fixture']:null;}
function current_user_can($cap,...$args):bool{return $GLOBALS['caps'][$cap]??false;}
function get_post_meta($id,$key,$single){return $GLOBALS['meta'][$key]??'';}
function wp_get_post_terms(...$a){return [];}
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function wp_slash($v){return is_string($v)?addslashes($v):$v;}
function update_post_meta($id,$key,$value){++$GLOBALS['writes'];$GLOBALS['meta'][$key]=is_string($value)?stripslashes($value):$value;return true;}
class FixtureElementor { public static $instance; }
class FixtureKit {public function get_active_id(){return 7;}}
class FixtureFiles {public function clear_cache(){}}
class_alias(FixtureElementor::class,'Elementor\\Plugin');
FixtureElementor::$instance=(object)['kits_manager'=>new FixtureKit(),'files_manager'=>new FixtureFiles()];
$GLOBALS['writes']=0;
$GLOBALS['caps']=['read_post'=>false,'edit_post'=>true,'unfiltered_html'=>false];
$old=[['id'=>'node1','elType'=>'widget','widgetType'=>'heading','settings'=>['title'=>'<script>old</script>','other'=>'plain']]];
$GLOBALS['meta']=['_elementor_data'=>json_encode($old),'_elementor_edit_mode'=>'builder','_elementor_page_settings'=>[]];
$h=(require COWBOY_MCP_PATH.'includes/tools/elementor/tools-elementor.php')['handlers'];
$fail=[];$pass=0;
$expect=function($ok,$label)use(&$fail,&$pass){if($ok)++$pass;else $fail[]=$label;};
$expect(is_wp_error($h['wp_elementor_get_template'](['template_id'=>7])),'template_read_cap');
$expect(is_wp_error($h['wp_elementor_get_page_content'](['post_id'=>8])),'page_read_cap');
$expect(is_wp_error($h['wp_elementor_get_global_styles']([])),'kit_read_cap');
$GLOBALS['caps']['read_post']=true;
$expect(is_array($h['wp_elementor_get_template'](['template_id'=>7])),'template_read_authorized');
$expect(is_array($h['wp_elementor_get_page_content'](['post_id'=>8])),'page_read_authorized');
$expect(is_array($h['wp_elementor_get_global_styles']([])),'kit_read_authorized');
$expect(is_wp_error($h['wp_elementor_get_template'](['template_id'=>'7junk'])),'template_exact_id');
$expect(is_wp_error($h['wp_elementor_get_page_content'](['post_id'=>'8junk'])),'page_exact_id');
$clean=$old;$clean[0]['settings']['title']='safe';
$expect(is_wp_error($h['wp_elementor_update_template'](['template_id'=>'7junk','elements'=>$clean])),'write_exact_id');
$expect(is_wp_error($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$clean,'allow_unfiltered_html'=>'false'])),'strict_opt_in');
$changed=$old;$changed[0]['settings']['title']='<script>new</script>';
$expect(is_wp_error($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$changed,'allow_unfiltered_html'=>true])),'native_unfiltered_cap');
$GLOBALS['meta']['_elementor_data']=json_encode($old);
$expect(is_wp_error($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$changed])),'equal_risk_value_replacement_denied');
$GLOBALS['meta']['_elementor_data']=json_encode($old);
$moved=$old;$moved[0]['settings']=['title'=>'plain','other'=>'<script>old</script>'];
$expect(is_wp_error($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$moved])),'risky_setting_relocation_denied');
$GLOBALS['meta']['_elementor_data']=json_encode($old);
$expect($GLOBALS['writes']===0,'rejected_calls_no_write');
$edit=$old;$edit[0]['settings']['other']='updated';
$expect(is_array($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$edit])),'preserve_exact_risky_value');
$expect(is_array($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$clean])),'remove_risky_value');
$GLOBALS['caps']['unfiltered_html']=true;
$expect(is_array($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$changed,'allow_unfiltered_html'=>true])),'authorized_explicit_unfiltered');
echo json_encode(['passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
