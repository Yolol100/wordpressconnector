<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
define('ABSPATH',__DIR__);define('ARRAY_A','ARRAY_A');
class WP_Error {public function __construct(public string $code, public string $message){}}
class Cowboy_MCP_Security {public static function admin_capability(){return 'manage_options';}}
class Cowboy_MCP_Tools {public static function tool($n,$d,$p,$a=[],$o=[]){return ['name'=>$n,'annotations'=>$a];}}
function current_user_can($cap){return $GLOBALS['admin']&&$cap==='manage_options';}
class StubDb {
 public $prefix='wp_42_';public $last_error='';public $suppressed=false;public $query='';public $values=[];public $rows=[];public $identifier=true;public $queries=0;
 function has_cap($c){return $this->identifier;}
 function suppress_errors($v=true){$old=$this->suppressed;$this->suppressed=$v;return $old;}
 function prepare($q,$v){$this->query=$q;$this->values=$v;return $q;}
 function get_results($q,$format){++$this->queries;return $this->rows;}
}
$wpdb=new StubDb();$GLOBALS['admin']=true;$GLOBALS['provider_allowed']=true;
$d=require dirname(__DIR__).'/includes/tools/seo/tools-redirection.php';$h=$d['handlers'];$pass=0;$fail=[];
function check($v,$n){global $pass,$fail;if($v)++$pass;else $fail[]=$n;}
check($h['wp_redirection_list_rules']([])instanceof WP_Error&&$wpdb->queries===0,'absent_provider');
define('REDIRECTION_VERSION','fixture');
class Red_Item{}class Red_Group{}
class Redirection_Capabilities {public static function has_access($cap){$GLOBALS['checked_cap']=$cap;return $GLOBALS['provider_allowed'];}}
$wpdb->rows=[
 ['id'=>'10','group_id'=>'4','position'=>'0','status'=>'enabled','regex'=>'0','action_code'=>'301','action_type'=>'url','match_type'=>'url','url'=>'PRIVATE_SOURCE','action_data'=>'PRIVATE_TARGET'],
 ['id'=>'12','group_id'=>'4','position'=>'1','status'=>'SECRET_STATUS','regex'=>'1','action_code'=>'999','action_type'=>'PRIVATE_ACTION','match_type'=>'PRIVATE_MATCH'],
];
$r=$h['wp_redirection_list_rules'](['limit'=>1,'after_id'=>9,'group_id'=>4,'source_path'=>'/old-page/']);
check($r['next_after_id']===10&&$r['count']===1&&$r['records'][0]['http_code']===301,'keyset_page');
check($wpdb->values===['wp_42_redirection_items',9,4,'/old-page/',2],'bound_values');
check(str_contains($wpdb->query,'BINARY url = BINARY %s')&&str_contains($wpdb->query,'regex = 0'),'exact_literal_filter');
check(!str_contains($wpdb->query,'action_data')&&!str_contains($wpdb->query,'match_data')&&!str_contains($wpdb->query,'SELECT *'),'minimal_projection');
check(!str_contains(json_encode($r),'PRIVATE_')&&!str_contains(json_encode($r),'/old-page/'),'no_raw_urls');
check($GLOBALS['checked_cap']==='redirection_cap_redirect_manage','provider_redirect_cap');
$r=$h['wp_redirection_list_rules'](['limit'=>2]);
check($r['records'][1]['status']==='unknown'&&$r['records'][1]['action_type']==='other'&&$r['records'][1]['match_type']==='conditional_or_other'&&$r['records'][1]['http_code']===null,'unknown_metadata_bounded');
check($r['next_after_id']===null,'last_page');
$old=$wpdb->queries;
foreach(['//external.example','/x?token=secret','/x#hash','/a%2fb','/^.*$/','https://example.com','/a//b',"/x\n"]as $path)check($h['wp_redirection_list_rules'](['source_path'=>$path])instanceof WP_Error,'invalid_path_'.$pass);
check($wpdb->queries===$old,'invalid_input_no_db');
check($h['wp_redirection_list_rules'](['limit'=>101])instanceof WP_Error&&$h['wp_redirection_list_rules'](['after_id'=>'1'])instanceof WP_Error&&$h['wp_redirection_list_rules'](['group_id'=>0])instanceof WP_Error,'strict_integers');
$wpdb->rows=[['id'=>'4','module_id'=>'1','position'=>'0','status'=>'enabled','name'=>'PRIVATE_GROUP']];
$r=$h['wp_redirection_list_groups']([]);
check($r['records'][0]===['id'=>4,'status'=>'enabled','position'=>0,'module_id'=>1]&&$GLOBALS['checked_cap']==='redirection_cap_group_manage','groups_provider_cap_and_projection');
check($wpdb->values===['wp_42_redirection_groups',0,21]&&!str_contains($wpdb->query,'name'),'group_site_scope');
$wpdb->last_error='PRIVATE_SQL_ERROR';
$r=$h['wp_redirection_list_groups']([]);
check($r instanceof WP_Error&&!str_contains($r->message,'PRIVATE_')&&!$wpdb->suppressed,'db_error_redacted_and_restored');
$wpdb->last_error='';$GLOBALS['provider_allowed']=false;$old=$wpdb->queries;
check($h['wp_redirection_list_groups']([])instanceof WP_Error&&$wpdb->queries===$old,'provider_permission_denial');
$GLOBALS['provider_allowed']=true;$GLOBALS['admin']=false;
check($h['wp_redirection_list_rules']([])instanceof WP_Error&&$wpdb->queries===$old,'admin_denial');
$GLOBALS['admin']=true;$wpdb->identifier=false;
check($h['wp_redirection_list_groups']([])instanceof WP_Error&&$wpdb->queries===$old,'identifier_api_required');
echo json_encode(['passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR).PHP_EOL;exit($fail?1:0);
