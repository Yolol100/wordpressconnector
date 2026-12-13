<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
define('ABSPATH', __DIR__);
define('COWBOY_MCP_PATH',dirname(__DIR__).'/');
define('ELEMENTOR_VERSION','4.4.3');
class WP_Error {public function __construct(public string $code,public string $message){}}
function is_wp_error($v){return $v instanceof WP_Error;}
function current_user_can($cap){return $GLOBALS['allow'];}
function wp_json_encode($v){return json_encode($v);}
class Cowboy_MCP_Tools {
 public static function domain_available($f){return true;}
 public static function tool($name,$desc,$props,$annotations=[],$output=[]){return compact('name','annotations');}
}
class FixtureWidget {
 public function get_controls(){return ['title'=>['type'=>'text','default'=>'PRIVATE_FIXTURE','tab'=>'content'],
 'align'=>['type'=>'choose','options'=>['left'=>'Left','right'=>'Right','secret user email@example.invalid'=>'not static']],
 'invalid'=>['callback'=>function(){}]];}
}
class FixtureManager {public function get_widget_types(){return ['heading'=>new FixtureWidget()];}}
class FixturePlugin {public static $instance;}
class_alias(FixturePlugin::class,'Elementor\\Plugin');
FixturePlugin::$instance=(object)['widgets_manager'=>new FixtureManager()];
class FixtureString {
 public static function get_key(){return 'string';}
 public function get_enum(){return ['left','right'];}
 public function get_regex(){return null;}
}
class FixtureSize {
 public static function get_key(){return 'size';}
 public function get_settings(){return ['units'=>['px','em']];}
}
class FixtureUnion {
 public static function get_key(){return 'union';}
 public function get_prop_types(){return ['string'=>new FixtureString(),'size'=>new FixtureSize()];}
}
class FixtureSchema {
 public static function get(){return ['align'=>new FixtureString(),'gap'=>new FixtureSize(),'value'=>new FixtureUnion()];}
}
class_alias(FixtureString::class,'Elementor\\Modules\\AtomicWidgets\\PropTypes\\Primitives\\String_Prop_Type');
class_alias(FixtureSize::class,'Elementor\\Modules\\AtomicWidgets\\PropTypes\\Size_Prop_Type');
class_alias(FixtureUnion::class,'Elementor\\Modules\\AtomicWidgets\\PropTypes\\Union_Prop_Type');
$d=require COWBOY_MCP_PATH.'includes/tools/elementor/tools-elementor.php';
$h=$d['handlers'];$names=array_column($d['tools'],'name');
$pass=0;$fail=[];$expect=function($v,$label)use(&$pass,&$fail){if($v)++$pass;else $fail[]=$label;};
$GLOBALS['allow']=true;
$widget='wp_elementor_get_widget_schema';$style='wp_elementor_get_atomic_style_schema';
$expect(in_array($widget,$names,true)&&in_array($style,$names,true)&&is_callable($h[$widget]??null)&&is_callable($h[$style]??null),'registry');
if(!isset($h[$widget],$h[$style])){echo json_encode(['passed'=>$pass,'failed'=>$fail]).PHP_EOL;exit(1);}
$w=$h[$widget](['widget_type'=>'heading']);
$expect(is_array($w)&&($w['controls']['title']['type']??null)==='text','native_control_type');
$expect(!str_contains(json_encode($w),'PRIVATE_FIXTURE')&&!isset($w['controls']['invalid']),'no_defaults_or_callbacks');
$expect(($w['controls']['align']['option_keys']??null)===['left','right'],'bounded_option_keys');
$expect(is_wp_error($h[$widget](['widget_type'=>'../heading'])),'invalid_widget');
$expect(is_wp_error($h[$widget](['widget_type'=>'missing'])),'missing_widget');
$expect(is_wp_error($h[$style]([])),'unavailable_atomic');
class_alias(FixtureSchema::class,'Elementor\\Modules\\AtomicWidgets\\Styles\\Style_Schema');
$r=$h[$style]([]);
$expect(($r['schema']??null)===['align'=>'string','gap'=>'size','value'=>'union'],'native_style_overview');
$r=$h[$style](['properties'=>['gap','align','value','missing']]);
$expect(($r['schema']['gap']['units']??null)===['px','em'],'size_units');
$expect(($r['schema']['align']['enum']??null)===['left','right'],'string_enum');
$expect(($r['schema']['value']['alternatives']['size']['$$type']??null)==='size','nested_union');
$expect(($r['unknown_properties']??null)===['missing'],'missing_style');
$expect(is_wp_error($h[$style](['properties'=>[9]])),'strict_property_type');
$expect(is_wp_error($h[$style](['properties'=>array_fill(0,31,'gap')])),'bounded_request');
$GLOBALS['allow']=false;
$expect(is_wp_error($h[$widget](['widget_type'=>'heading'])),'native_widget_permission');
$expect(is_wp_error($h[$style]([])),'native_style_permission');
echo json_encode(['passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
