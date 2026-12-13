<?php
// Dispatcher contract with real Cowboy registry, synthetic WordPress and journal; never a live database test.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH',__DIR__);
class WP_Error {
    public function __construct(private string $code, private string $message) {}
    public function get_error_data(): array {return [];}
    public function get_error_code(): string {return $this->code;}
    public function get_error_message(): string {return $this->message;}
}
function is_wp_error($v): bool {return $v instanceof WP_Error;}
function current_user_can($cap): bool {return $GLOBALS['allow'];}
function wp_is_file_mod_allowed($context): bool {return $GLOBALS['mods'];}
function wp_delete_file($path): void {unlink($path);}
function wp_upload_dir(): array {return ['basedir'=>$GLOBALS['tmp'].'/uploads'];}
function size_format($size): string {return (string)$size;}
function apply_filters($name,$value,...$args){return $value;}
function get_option($name,$default=false){return $name==='cowboy_mcp_settings'?['safe_mode'=>true,'undo_enabled'=>true]:$default;}
function wp_json_encode($data,$flags=0){return json_encode($data,$flags);}
class Cowboy_MCP_Auth {public static array $current_key_context=[];public static function log(...$a){return 1;}}
class Cowboy_MCP_Audit_Log {public static function set_result(...$a){}public static function add_detail(...$a){}}
class FixtureWpdb {
    public ?string $held=null;
    public bool $busy=false;
    public bool $suppressed=false;
    public function suppress_errors($value){$old=$this->suppressed;$this->suppressed=$value;return $old;}
    public function prepare($sql,...$args){return [$sql,$args];}
    public function get_var($q){
        [$sql,$args]=$q;
        if(str_contains($sql,'GET_LOCK')){if($this->busy)return '0';$this->held=$args[0];return '1';}
        if(str_contains($sql,'IS_USED_LOCK'))return $this->held===$args[0]?'1':'0';
        if(str_contains($sql,'RELEASE_LOCK')){if($this->held===$args[0])$this->held=null;return '1';}
        throw new RuntimeException('Unexpected DB operation');
    }
}
$GLOBALS['wpdb']=new FixtureWpdb();
class Cowboy_MCP_Rollback {
    public static $batch_id=null;
    public static $mode='normal';
    public static function begin($name,$args,$annotations){
        if($GLOBALS['wpdb']->held===null)throw new RuntimeException('Capture without lock');
        if(self::$mode==='missing')return null;
        if(self::$mode==='lock_lost')$GLOBALS['wpdb']->held=null;
        $p=$GLOBALS['tmp'].'/'.$args['path'];
        return ['type'=>'file','before'=>is_file($p)?['content_b64'=>base64_encode(self::$mode==='mismatch'?'wrong':file_get_contents($p))]:null,'reason'=>null];
    }
    public static function reserve_file($capture,$args,$lock){if($GLOBALS['wpdb']->held!==$lock)throw new RuntimeException('Reservation without lock');return self::$mode==='reserve_fail'?new WP_Error('recovery_unavailable','Fixture reservation failure'):123;}
    public static function settle_file($id,$lock,$success){if($GLOBALS['wpdb']->held!==$lock)throw new RuntimeException('Settle without lock');return self::$mode==='commit_fail'?null:($success?'active':'not_undoable');}
    public static function commit($capture,$result){throw new RuntimeException('File path must use pre-mutation reservation');}
    public static function discard($capture){}
}
class Cowboy_MCP_Security {
    public static function is_settings_tool($name): bool {return false;}
    public static function tool_in_scope($name,$annotations=[]): bool {return $GLOBALS['raw'] || !empty($annotations['readOnlyHint']);}
    public static function admin_capability(): string {return 'manage_options';}
    public static function power_mode_enabled(): bool {return false;}
    public static function is_protected_storage_path($p): bool {return false;}
    public static function path_within_folded($a,$b): bool {return str_starts_with(strtolower($a).'/',strtolower($b).'/');}
    public static function current_scope(): ?array {return ['mode'=>$GLOBALS['raw']?'full':'read_only'];}
    public static function scrub_cli_output($v): string {return str_replace('secret','[masked]',$v);}
}
class Cowboy_MCP_Compat {public static function content_dir(): string {return $GLOBALS['tmp'];}}
function check($ok,$name): void {if(!$ok)throw new RuntimeException($name);++$GLOBALS['checks'];}
function code($r): string {return is_wp_error($r)?$r->get_error_code():'';}
$GLOBALS['checks']=0;$GLOBALS['allow']=true;$GLOBALS['mods']=true;$GLOBALS['raw']=true;
$GLOBALS['tmp']=sys_get_temp_dir().'/cowboy-file-'.bin2hex(random_bytes(8));
mkdir($GLOBALS['tmp'].'/themes/fixture',0777,true);
$root=$GLOBALS['tmp'];$rel='themes/fixture/style.css';$path=$root.'/'.$rel;
try {
    define('COWBOY_MCP_PATH',dirname(__DIR__).'/');
    require COWBOY_MCP_PATH.'includes/class-mcp-tools.php';
    $d=require COWBOY_MCP_PATH.'includes/tools/core/files.php';
    $rc=new ReflectionClass(Cowboy_MCP_Tools::class);
    foreach(['loaded','abilities_loaded'] as $p){$prop=$rc->getProperty($p);$prop->setValue(null,true);}
    $rc->getMethod('append_domain')->invoke(null,$d,'files');
    file_put_contents($path,'original');
    $sha=hash_file('sha256',$path);
    $params=['name'=>'wp_write_file','arguments'=>['path'=>$rel,'content'=>'changed','expected_sha256'=>$sha]];
    $call=fn($p)=>Cowboy_MCP_Tools::call_tool($p);
    $res=$call($params);
    check(!empty($res['isError'])&&file_get_contents($path)==='original','confirmation enforced');
    $params['arguments']['confirm']=true;
    $GLOBALS['raw']=false;
    check(code($call($params))==='tool_scope_denied'&&file_get_contents($path)==='original','read only refused');
    $GLOBALS['raw']=true;
    Cowboy_MCP_Rollback::$mode='missing';
    $res=$call($params);
    check(!empty($res['isError'])&&file_get_contents($path)==='original','missing capture refused');
    Cowboy_MCP_Rollback::$mode='mismatch';
    $res=$call($params);
    check(!empty($res['isError'])&&file_get_contents($path)==='original','mismatched capture refused');
    check($GLOBALS['wpdb']->held===null,'lock released after refused capture');
    $GLOBALS['wpdb']->busy=true;
    $res=$call($params);
    check(!empty($res['isError'])&&file_get_contents($path)==='original','lock contention refuses mutation');
    $GLOBALS['wpdb']->busy=false;
    Cowboy_MCP_Rollback::$mode='lock_lost';
    $res=$call($params);
    check(!empty($res['isError'])&&file_get_contents($path)==='original','lock loss refuses mutation');
    Cowboy_MCP_Rollback::$mode='reserve_fail';
    $res=$call($params);
    check(!empty($res['isError'])&&file_get_contents($path)==='original','durable reservation failure refuses mutation');
    Cowboy_MCP_Rollback::$mode='normal';
    $res=$call($params);
    $body=json_decode($res['content'][0]['text'],true);
    check(empty($res['isError'])&&$body['readback_verified']&&$body['recovery_recorded']&&$body['change_id']===123&&file_get_contents($path)==='changed','verified dispatch with simulated journal');
    $res=$call($params);
    check(!empty($res['isError'])&&file_get_contents($path)==='changed','stale repeat refused');
    Cowboy_MCP_Rollback::$mode='commit_fail';
    $params['arguments']['expected_sha256']=hash_file('sha256',$path);
    $params['arguments']['content']='original';
    $res=$call($params);
    $body=json_decode($res['content'][0]['text'],true);
    check(!empty($res['isError'])&&$body['status']==='unknown'&&$body['recovery_recorded']&&$body['pending_change_id']===123&&empty($body['change_id'])&&file_get_contents($path)==='original','journal failure never reported as verified success');
    check($GLOBALS['wpdb']->held===null&&!$GLOBALS['wpdb']->suppressed,'lock and database error mode restored');
    echo 'DISPATCH_CONTRACT_PASS '.$GLOBALS['checks']."/12\n";
} finally {
    foreach ([$path,$root.'/themes/fixture/new.css'] as $p) if (is_file($p)) unlink($p);
    rmdir($root.'/themes/fixture');rmdir($root.'/themes');rmdir($root);
}
