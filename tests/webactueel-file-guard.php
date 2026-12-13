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
function wp_delete_file($path): void {unlink($path);}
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
    $r=$d['handlers']['wp_read_file'];$w=$d['handlers']['wp_write_file'];
    file_put_contents($path,'body { color: black; }');chmod($path,0644);
    $base=$r(['path'=>$rel]);
    check($base['content_complete']&&$base['sha256']===hash_file('sha256',$path),'read hash');
    check(code($w(['path'=>$rel,'content'=>'bad']))==='file_checksum_required','blind overwrite');
    check(code($w(['path'=>$rel,'content'=>'bad','expected_sha256'=>str_repeat('0',64)]))==='stale_file','stale hash');
    check(hash_file('sha256',$path)===$base['sha256'],'unchanged');
    check(cowboy_mcp_write_file_plan(['path'=>$rel,'content'=>'bad'])['would_fail']==='file_checksum_required','preview');
    $GLOBALS['mods']=false;
    check(code($w(['path'=>$rel,'content'=>'bad','expected_sha256'=>$base['sha256']]))==='file_policy_denied','server policy');
    $GLOBALS['mods']=true;
    $GLOBALS['allow']=false;
    check(code($w(['path'=>$rel,'content'=>'bad','expected_sha256'=>$base['sha256']]))==='file_policy_denied','native capability');
    $GLOBALS['allow']=true;
    $new=$w(['path'=>$rel,'content'=>'body { color: blue; }','expected_sha256'=>$base['sha256']]);
    check($new['written']&&$new['readback_verified']&&$new['sha256']===hash_file('sha256',$path),'verified write');
    check((fileperms($path)&0777)===0644,'permissions preserved');
    $restored=$w(['path'=>$rel,'content'=>$base['content'],'expected_sha256'=>$new['sha256']]);
    check($restored['readback_verified']&&$restored['sha256']===$base['sha256'],'verified restore');
    $GLOBALS['raw']=false;$masked=$r(['path'=>$rel]);check($masked['sha256']===null&&!$masked['content_complete'],'no hash for redacted read');$GLOBALS['raw']=true;
    $fresh=$w(['path'=>'themes/fixture/new.css','content'=>'/* fixture */']);
    check($fresh['readback_verified'],'exclusive new file');
    check(code($w(['path'=>'themes/fixture/new.css','content'=>'bad']))==='file_checksum_required','new file cannot be overwritten blindly');
    check(code($w(['path'=>'themes/fixture/key.pem','content'=>'bad']))==='secret_file','secret blocked');
    check(code($w(['path'=>'themes/missing/style.css','content'=>'bad']))==='file_policy_denied','missing directory refused');
    check(count(glob($root.'/themes/fixture/.cowboy-*'))===0,'temporary files cleaned');
    echo 'LEGACY_FILE_GUARD_PASS '.$GLOBALS['checks']."/16\n";
} finally {
    foreach ([$path,$root.'/themes/fixture/new.css'] as $p) if (is_file($p)) unlink($p);
    rmdir($root.'/themes/fixture');rmdir($root.'/themes');rmdir($root);
}
