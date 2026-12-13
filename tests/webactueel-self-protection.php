<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
define('ABSPATH',__DIR__);
define('COWBOY_MCP_PATH','/fixture/wp-content/plugins/renamed-connector/');
function plugin_basename($path){return 'renamed-connector/cowboy-mcp.php';}
require dirname(__DIR__).'/includes/class-mcp-security.php';
require dirname(__DIR__).'/includes/class-mcp-installer.php';
$passed=0;$failed=[];
function check($v,$label){global $passed,$failed;if($v)++$passed;else $failed[]=$label;}
foreach(['cowboy-mcp','webactueel-mcp/cowboy-mcp.php','renamed-connector/cowboy-mcp.php'] as $target){
 check(Cowboy_MCP_Security::is_own_plugin($target)&&Cowboy_MCP_Installer::is_self($target),'shared_alias_'.$target);
}
check(!Cowboy_MCP_Installer::is_self('fixture-other/other.php'),'unrelated_plugin');
foreach(['plugin deactivate webactueel-mcp','plugin update renamed-connector','plugin install cowboy-mcp --force','plugin activate cowboy-mcp','plugin delete webactueel-mcp','plugin auto-updates enable webactueel-mcp','plugin update --all --exclude=cowboy-mcp','plugin deactivate --all --exclude=cowboy-mcp,webactueel-mcp','plugin install https://example.invalid/fixture.zip --force'] as $command){
 $r=Cowboy_MCP_Security::wp_cli_gate($command,true,true,true);
 check(!empty($r['blocked'])&&$r['code']==='self_target','blocked_'.$command);
}
foreach(['plugin list','plugin update unrelated','plugin update --all --exclude=cowboy-mcp,webactueel-mcp,renamed-connector'] as $command){
 $r=Cowboy_MCP_Security::wp_cli_gate($command,true,true,true);
 check(empty($r['blocked']),'allowed_'.$command);
}
echo json_encode(['passed'=>$passed,'failed'=>$failed],JSON_THROW_ON_ERROR).PHP_EOL;
exit($failed?1:0);
