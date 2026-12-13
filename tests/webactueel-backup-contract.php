<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
define('ABSPATH',__DIR__);
class WP_Error {public function __construct(public string $code,public string $message){}}
class Cowboy_MCP_Security {public static function admin_capability(){return 'manage_options';}}
class Cowboy_MCP_Tools {public static function tool($n,$d,$p,$a=[],$o=[]){return ['name'=>$n,'annotations'=>$a];}}
function current_user_can($cap){return $GLOBALS['admin']&&$cap==='manage_options';}
function wp_next_scheduled($hook){return $GLOBALS['schedule'][$hook]??false;}
$GLOBALS['admin']=true;$GLOBALS['schedule']=['updraft_backup'=>1780001000];$GLOBALS['options']=[];
$d=require dirname(__DIR__).'/includes/tools/backup/tools-backup.php';
$h=$d['handlers'];$pass=0;$fail=[];
function check($v,$name){global $pass,$fail;if($v)++$pass;else $fail[]=$name;}
$r=$h['wp_backup_get_inventory']([]);
check(count($r['providers'])===5,'five_provider_predicates');
check($h['wp_updraft_list_backups']([])instanceof WP_Error,'absent_provider');
class FixtureUpdraft {}
class FixtureUpdraftOptions {public static function get_updraft_option($n,$default=false){return $GLOBALS['options'][$n]??$default;}}
class_alias(FixtureUpdraft::class,'UpdraftPlus');
class_alias(FixtureUpdraftOptions::class,'UpdraftPlus_Options');
check($h['wp_backup_get_inventory']([])['providers']['updraftplus']===true,'provider_present');
check($h['wp_updraft_list_backups']([])['total']===0,'empty_history');
$GLOBALS['options']=['updraft_backup_history'=>[
  1780000000=>['db'=>'private-name.gz','themes'=>['private-theme.zip'],'uploads'=>[],'nonce'=>'PRIVATE_NONCE','label'=>'PRIVATE_LABEL','service'=>'SECRET_STORAGE'],
  1780000010=>['plugins'=>['private-plugin.zip'],'db'=>false],
  'invalid'=>['db'=>'private'],1780000020=>'invalid'
 ],'updraft_interval'=>'daily','updraft_retain'=>'3','updraft_interval_database'=>'PRIVATE_INTERVAL','updraft_retain_db'=>'PRIVATE_VALUE'];
$before=serialize($GLOBALS['options']);
$r=$h['wp_updraft_list_backups'](['limit'=>1]);
check($r['records'][0]['recorded_at']===1780000010&&$r['next_offset']===1&&$r['total']===2,'sorted_pagination');
check($r['skipped_invalid_records']===2,'invalid_records_skipped');
$r=$h['wp_updraft_list_backups'](['limit'=>1,'offset'=>1]);
check($r['records'][0]['entities_recorded']['db']===true&&$r['records'][0]['entities_recorded']['themes']===true&&!$r['records'][0]['entities_recorded']['uploads'],'component_presence');
check($r['next_offset']===null&&$r['verification']==='history_metadata_only','honest_metadata_status');
check(!preg_match('/PRIVATE_|SECRET_STORAGE|private-name|private-theme/',json_encode($r)),'no_archive_or_secret');
check($h['wp_updraft_list_backups'](['limit'=>101])instanceof WP_Error,'limit_validation');
check($h['wp_updraft_list_backups'](['offset'=>'1'])instanceof WP_Error,'strict_offset');
$s=$h['wp_updraft_get_schedule']([]);
check($s['files']['interval']==='daily'&&$s['files']['retention_count_configured']===3&&$s['files']['next_run_at']===1780001000,'schedule_native_values');
check($s['database']['interval']==='custom_or_unknown'&&$s['database']['retention_count_configured']===null&&$s['database']['next_run_at']===null,'unknown_schedule_filtered');
check(!str_contains(json_encode($s),'PRIVATE_'),'schedule_no_arbitrary_strings');
check($before===serialize($GLOBALS['options']),'no_option_mutation');
$GLOBALS['options']['updraft_backup_history']=array_fill(0,10001,[]);
check($h['wp_updraft_list_backups']([])instanceof WP_Error,'history_bound');
$GLOBALS['admin']=false;
check($h['wp_updraft_list_backups']([])instanceof WP_Error&&$h['wp_updraft_get_schedule']([])instanceof WP_Error&&$h['wp_backup_get_inventory']([])instanceof WP_Error,'admin_gate');
echo json_encode(['passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR).PHP_EOL;exit($fail?1:0);
