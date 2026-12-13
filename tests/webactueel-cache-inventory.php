<?php
// Offline fixture: actual Cowboy cache domain, stubbed providers. No purge.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH',__DIR__);
define('BREEZE_VERSION','fixture');
define('AUTOPTIMIZE_PLUGIN_VERSION','fixture');
class Breeze_Admin {}
class autoptimizeCache {public static function clearall(): void {throw new RuntimeException('unexpected purge');}}
class WP_Error {public function __construct(public string $code,public string $message) {}}
class Cowboy_MCP_Tools {public static function tool($name,$desc,$props,$annotations=[],$output=[]): array {return compact('name','annotations');}}
class Cowboy_MCP_Security {public static function admin_capability(): string {return 'manage_options';}}
function current_user_can($cap): bool {return $GLOBALS['allow'];}
function check($ok): void {if(!$ok)throw new RuntimeException('cache inventory assertion failed');}
$d=require dirname(__DIR__).'/includes/tools/cache/tools-cache.php';
$names=array_column($d['tools'],'name');
check(count($names)===count(array_unique($names)));
$GLOBALS['allow']=true;
$r=$d['handlers']['wp_cache_get_inventory']([]);
$p=array_column($r['providers'],'api_available','provider');
check(count($p)===9);
check($p['breeze']&&$p['autoptimize']);
check(!$p['redis-object-cache']&&!$p['wp-fastest-cache']);
$GLOBALS['allow']=false;
check($d['handlers']['wp_cache_get_inventory']([])->code==='insufficient_caps');
echo "ROYAL_CACHE_INVENTORY_PASS 5/5\n";
