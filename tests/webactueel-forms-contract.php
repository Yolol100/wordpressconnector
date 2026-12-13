<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
define('ABSPATH',__DIR__);
class WP_Error {public function __construct(public string $code,public string $message){}}
class Cowboy_MCP_Security {public static function admin_capability(){return 'manage_options';}}
class Cowboy_MCP_Tools {
 public static function domain_available($f){return true;}
 public static function tool($n,$d,$p,$a=[],$o=[]){return ['name'=>$n,'annotations'=>$a];}
}
function current_user_can($cap,...$args){return ($GLOBALS['caps'][$cap]??false)&&($args[0]??0)!==9;}
function get_post_type($id){return in_array($id,[7,9],true)?'wpcf7_contact_form':'page';}
class FixtureTag {
 public function __construct(public string $basetype,public string $name,public bool $required,public array $values=['PRIVATE_FIXTURE'],public array $options=['SECRET_OPTION']){}
 public function is_required(){return $this->required;}
}
class WPCF7_ContactForm {
 public function __construct(private int $number){}
 public function id(){return $this->number;}
 public static function find($args){$GLOBALS['query']=$args;return [new self(7),new self(9)];}
 public static function get_instance($id){return new self($id);}
 public function prop($key){return $GLOBALS['template'];}
 public function scan_form_tags(){return $GLOBALS['tags'];}
}
define('FLUENTFORM_VERSION','fixture');
define('FLUENTFORM',true);
define('FORMINATOR_VERSION','fixture');
class Forminator_API {}
define('FLAMINGO_VERSION','fixture');
class Flamingo_Inbound_Message {}
$GLOBALS['caps']=['manage_options'=>true,'wpcf7_read_contact_forms'=>true,'wpcf7_read_contact_form'=>true];
$GLOBALS['template']='PRIVATE_TEMPLATE';
$GLOBALS['tags']=[new FixtureTag('email','your-email',true),new FixtureTag('select','choice',false),new FixtureTag('text','someone@example.invalid',false)];
$d=require dirname(__DIR__).'/includes/tools/forms/tools-forms.php';
$h=$d['handlers'];$pass=0;$fail=[];
function check($v,$n){global $pass,$fail;if($v)++$pass;else $fail[]=$n;}
foreach(['wp_forms_get_inventory','wp_cf7_list_forms','wp_cf7_get_schema']as $n)check(is_callable($h[$n]??null),'registered_'.$n);
if(!isset($h['wp_cf7_get_schema'],$h['wp_cf7_list_forms'],$h['wp_forms_get_inventory'])){echo json_encode(['passed'=>$pass,'failed'=>$fail]).PHP_EOL;exit(1);}
$r=$h['wp_forms_get_inventory']([]);
check($r['providers']['cf7']&&$r['providers']['fluent-forms']&&$r['providers']['forminator']&&!$r['providers']['wpforms']&&$r['flamingo_available'],'provider_presence');
$r=$h['wp_cf7_list_forms'](['limit'=>2,'offset'=>4]);
check($r['forms']===[['id'=>7]]&&$r['next_offset']===6&&$GLOBALS['query']['offset']===4,'native_bounded_list_and_cap');
check($h['wp_cf7_list_forms'](['limit'=>101])instanceof WP_Error,'oversize_page_refused');
check($h['wp_cf7_list_forms'](['offset'=>'3'])instanceof WP_Error,'strict_offset');
$r=$h['wp_cf7_get_schema'](['form_id'=>7]);
check($r['fields'][0]===['type'=>'email','name'=>'your-email','required'=>true],'native_schema_marker');
check($r['fields'][1]['required']===false&&$r['fields'][2]['name']===null,'optional_and_unsafe_name');
check(!preg_match('/PRIVATE_|SECRET_OPTION|example.invalid/',json_encode($r)),'no_values_or_template');
check($h['wp_cf7_get_schema'](['form_id'=>'7junk'])instanceof WP_Error,'strict_id');
check($h['wp_cf7_get_schema'](['form_id'=>8])instanceof WP_Error,'wrong_post_type');
check($h['wp_cf7_get_schema'](['form_id'=>9])instanceof WP_Error,'native_target_cap');
$GLOBALS['template']=str_repeat('x',262145);
check($h['wp_cf7_get_schema'](['form_id'=>7])instanceof WP_Error,'bounded_template');
$GLOBALS['template']='fixture';$GLOBALS['tags']=array_fill(0,301,new FixtureTag('text','fixture',false));
check($h['wp_cf7_get_schema'](['form_id'=>7])instanceof WP_Error,'bounded_fields');
$GLOBALS['caps']['wpcf7_read_contact_forms']=false;
check($h['wp_cf7_list_forms']([])instanceof WP_Error,'native_list_cap');
$GLOBALS['caps']['manage_options']=false;
check($h['wp_forms_get_inventory']([])instanceof WP_Error&&$h['wp_cf7_get_schema'](['form_id'=>7])instanceof WP_Error,'native_admin_cap');
echo json_encode(['passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
