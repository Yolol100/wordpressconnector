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
function get_post_meta($id,$key,$single) {return $GLOBALS['tree'];}
function current_user_can($cap,...$a): bool {return $GLOBALS['allow'];}
function check($ok): void {if(!$ok)throw new RuntimeException('Elementor contract assertion failed');++$GLOBALS['checks'];}
$GLOBALS['checks']=0;$GLOBALS['allow']=true;
$d=require COWBOY_MCP_PATH.'includes/tools/elementor/tools-elementor.php';
$names=array_column($d['tools'],'name');
check(count($names)===count(array_unique($names)));
$GLOBALS['tree']=[['id'=>'a','elType'=>'container','elements'=>[['id'=>'b','elType'=>'widget','widgetType'=>'e-heading'],['id'=>'b','elType'=>'widget','widgetType'=>'icon-list']]]];
$h=$d['handlers'];
$r=$h['wp_elementor_audit_atomic_readiness'](['post_id'=>7]);
check($r['elements']===3&&$r['atomic']===1&&$r['classic_with_equivalent']===1);
check($r['unmapped_types']['icon-list']===1&&$r['duplicate_ids']===['b']);
check($h['wp_elementor_audit_atomic_readiness'](['post_id'=>'7'])->code==='invalid_target');
check($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$GLOBALS['tree']])->code==='duplicate_element_ids');
$GLOBALS['allow']=false;
check($h['wp_elementor_audit_atomic_readiness'](['post_id'=>7])->code==='invalid_target');
check($h['wp_elementor_update_template'](['template_id'=>7,'elements'=>$GLOBALS['tree']])->code==='insufficient_caps');
$GLOBALS['allow']=true;
$c=$h['wp_elementor_check_contrast'](['foreground'=>'#000','background'=>'#fff']);
check($c['ratio']===21.0&&$c['grade']==='AAA');
check($h['wp_elementor_check_contrast'](['foreground'=>'#777','background'=>'#777'])['grade']==='fail');
check($h['wp_elementor_check_contrast'](['foreground'=>'##fff','background'=>'#000'])->code==='invalid_color');
check(is_wp_error(\Webactueel\Cowboy\Elementor\audit_tree([['elType'=>'widget','widgetType'=>'invalid type']])));
$tree=[['elType'=>'container']];for($i=0;$i<66;$i++)$tree=[['elType'=>'container','elements'=>$tree]];
check(is_wp_error(\Webactueel\Cowboy\Elementor\audit_tree($tree)));
echo 'GOBUILDWP_ELEMENTOR_PASS '.$GLOBALS['checks']."/12\n";
