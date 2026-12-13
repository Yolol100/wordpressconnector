<?php
// Offline contract fixture for the actual domain; no WordPress/provider mutations.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH',__DIR__);
define('COWBOY_MCP_PATH',dirname(__DIR__).'/');
class WP_Error {public function __construct(public string $code, public string $message) {}}
function is_wp_error($v): bool {return $v instanceof WP_Error;}
class Cowboy_MCP_Tools {
    public static function tool($name,$desc,$props,$annotations=[],$output=[]): array {return compact('name','annotations');}
    public static function domain_available($f): bool {return true;}
}
function get_post($id) {return $id===7?(object)['ID'=>7,'post_type'=>'elementor_library']:null;}
function get_post_meta($id,$key,$single) {return $GLOBALS['meta'][$key]??'';}
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function wp_slash($v){return is_string($v)?addslashes($v):$v;}
function update_post_meta($id,$key,$value){if($GLOBALS['deny'])return false;$value=is_string($value)?stripslashes($value):$value;if(($GLOBALS['meta'][$key]??null)===$value)return false;$GLOBALS['meta'][$key]=$value;return true;}
class FixtureElementor {public static $instance;}
class FixtureKit {public function get_active_id(){return 7;}}
class FixtureFiles {public function clear_cache(){++$GLOBALS['cleared'];}}
class_alias(FixtureElementor::class,'Elementor\\Plugin');
FixtureElementor::$instance=(object)['kits_manager'=>new FixtureKit(),'files_manager'=>new FixtureFiles()];
function current_user_can($cap,...$a): bool {return $GLOBALS['allow'];}
function check($ok): void {if(!$ok)throw new RuntimeException('Elementor contract assertion failed');++$GLOBALS['checks'];}

$GLOBALS['checks']=0;$GLOBALS['allow']=true;$GLOBALS['deny']=true;$GLOBALS['cleared']=0;
$old=[['id'=>'old','elType'=>'container']];$next=[['id'=>'new','elType'=>'container']];
$GLOBALS['meta']=['_elementor_data'=>json_encode($old),'_elementor_page_settings'=>['custom_colors'=>[]]];
$h=(require COWBOY_MCP_PATH.'includes/tools/elementor/tools-elementor.php')['handlers'];
$fail=[];$pass=0;$expect=function($ok,$label)use(&$fail,&$pass){if($ok)++$pass;else $fail[]=$label;};
$r=cowboy_mcp_elementor_save_content(7,$next);
$expect(is_wp_error($r)&&$GLOBALS['cleared']===0,'failed_content_save');
$GLOBALS['cleared']=0;$r=$h['wp_elementor_update_global_styles'](['colors'=>[['_id'=>'a','color'=>'#000000']]]);
$expect(is_wp_error($r)&&$GLOBALS['cleared']===0,'failed_kit_save');
$GLOBALS['deny']=false;$GLOBALS['allow']=false;$r=$h['wp_elementor_update_global_styles'](['colors'=>[['_id'=>'a','color'=>'#000000']]]);
$expect(is_wp_error($r),'kit_capability');
$GLOBALS['allow']=true;$GLOBALS['deny']=false;
$r=cowboy_mcp_elementor_save_content(7,$next);
$expect($r===true&&json_decode($GLOBALS['meta']['_elementor_data'],true)===$next,'verified_content_save');
$r=cowboy_mcp_elementor_save_content(7,$next);
$expect($r===true,'idempotent_content_save');
$r=$h['wp_elementor_update_global_styles'](['colors'=>[['_id'=>'a','color'=>'#123456']]]);
$expect(is_array($r)&&$r['updated']&&$GLOBALS['meta']['_elementor_page_settings']['custom_colors'][0]['color']==='#123456','verified_kit_save');
echo json_encode(['passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR)."\n";
if($fail)throw new RuntimeException('Elementor persistence regression');
