<?php
// Offline domain contract using synthetic WordPress functions and temporary fixture files.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH',__DIR__);
class WP_Error {
    public function __construct(private string $code, private string $message) {}
    public function get_error_code(): string {return $this->code;}
    public function get_error_message(): string {return $this->message;}
}
function is_wp_error($v): bool {return $v instanceof WP_Error;}
function current_user_can($cap): bool {return $GLOBALS['allow'];}
function wp_is_file_mod_allowed($context): bool {return $GLOBALS['mods'];}
function wp_delete_file($path): void {if(empty($GLOBALS['deny_delete']))unlink($path);}
function wp_upload_dir(): array {return ['basedir'=>$GLOBALS['tmp'].'/uploads'];}
function size_format($size): string {return (string)$size;}
class Cowboy_MCP_Tools {
    public static function tool($name,$desc,$props,$annotations=[],$output=[]): array {return compact('name','annotations');}
    public static function tool_permitted($name): bool {return $GLOBALS['raw'];}
}
class Cowboy_MCP_Security {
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
    $d=require dirname(__DIR__).'/includes/tools/core/files.php';
    $h=$d['handlers'];
    $fail=[];$pass=0;
    $expect=function($ok,$label)use(&$fail,&$pass){if($ok){++$pass;}else{$fail[]=$label;}};
    $reset=function()use($path){file_put_contents($path,'fixture');clearstatcache(true,$path);return hash_file('sha256',$path);};
    $sha=$reset();$r=$h['wp_delete_file'](['path'=>$rel]);
    $expect(is_wp_error($r)&&is_file($path),'delete_requires_hash');
    $sha=$reset();$r=$h['wp_delete_file'](['path'=>$rel,'expected_sha256'=>str_repeat('0',64)]);
    $expect(is_wp_error($r)&&is_file($path),'delete_rejects_stale_hash');
    $sha=$reset();$GLOBALS['mods']=false;$r=$h['wp_delete_file'](['path'=>$rel,'expected_sha256'=>$sha]);$GLOBALS['mods']=true;
    $expect(is_wp_error($r)&&is_file($path),'delete_obeys_native_policy');
    $sha=$reset();$GLOBALS['allow']=false;$r=$h['wp_delete_file'](['path'=>$rel,'expected_sha256'=>$sha]);$GLOBALS['allow']=true;
    $expect(is_wp_error($r)&&is_file($path),'delete_obeys_capability');
    $sha=$reset();$GLOBALS['deny_delete']=true;$r=$h['wp_delete_file'](['path'=>$rel,'expected_sha256'=>$sha]);$GLOBALS['deny_delete']=false;
    $expect((is_wp_error($r)||empty($r['deleted']))&&is_file($path),'delete_readback_failure');
    $secret=$root.'/themes/fixture/fixture.pem';file_put_contents($secret,'synthetic fixture only');
    try {
        $r=$h['wp_read_file'](['path'=>'themes/fixture/fixture.pem']);
        $expect(is_wp_error($r),'read_secret_denied');
        $r=$h['wp_delete_file'](['path'=>'themes/fixture/fixture.pem','expected_sha256'=>hash_file('sha256',$secret)]);
        $expect(is_wp_error($r)&&is_file($secret),'delete_secret_denied');
    } finally {if(is_file($secret))unlink($secret);}
    $sha=$reset();$r=$h['wp_delete_file'](['path'=>$rel,'expected_sha256'=>$sha]);
    $expect(is_array($r)&&!empty($r['deleted'])&&!file_exists($path),'verified_delete');
    file_put_contents($path,"\xff\xfe");
    $r=$h['wp_read_file'](['path'=>$rel]);
    $expect(is_wp_error($r)||empty($r['content_complete']),'binary_not_exact_text');
    $sha=$reset();$link=$root.'/themes/fixture/link.css';symlink($path,$link);
    try {
        $r=$h['wp_read_file'](['path'=>'themes/fixture/link.css']);
        $expect(is_wp_error($r),'symlink_read_denied');
        $r=$h['wp_write_file'](['path'=>'themes/fixture/link.css','content'=>'changed','expected_sha256'=>$sha]);
        $expect(is_wp_error($r)&&file_get_contents($path)==='fixture','symlink_write_denied');
    } finally {if(is_link($link))unlink($link);}
    echo json_encode(['passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR)."\n";
    if($fail)throw new RuntimeException('file policy regression');
} finally {
    foreach ([$path,$root.'/themes/fixture/new.css'] as $p) if (is_file($p)) unlink($p);
    rmdir($root.'/themes/fixture');rmdir($root.'/themes');rmdir($root);
}
