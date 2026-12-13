<?php
if (PHP_SAPI !== 'cli') { exit; }
// Offline defaults contract; no connections, credentials or real WordPress settings.
define('ABSPATH',__DIR__);
function get_option($name,$default=false){return $GLOBALS['settings'];}
require dirname(__DIR__).'/includes/class-mcp-hub.php';
$n=0;
foreach([[[],false],[false,false],[['hub_connections'=>false],false],[['hub_connections'=>true],true],[['hub_connections'=>'false'],false],[['hub_connections'=>1],false]] as [$settings,$expected]){
    $GLOBALS['settings']=$settings;
    if(Cowboy_MCP_Hub::switch_on()!==$expected)throw new RuntimeException('Hub default/explicit opt-in contract');
    ++$n;
}
echo "HUB_OPT_IN_PASS $n/6\n";
