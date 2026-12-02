<?php
/** Test-only: exercise concurrent exclusive lock behavior on local synthetic WP. */
if (!defined('WP_CLI') || !WP_CLI || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('WPCONNECTOR_QA_DISPOSABLE') !== '1' || wp_get_environment_type() !== 'local'
    || home_url('/') !== 'http://127.0.0.1:8765/' || realpath(ABSPATH) !== realpath(getenv('RUNNER_TEMP') . '/connector-combined-wordpress')) {
    throw new RuntimeException('Unexpected fixture environment.');
}
$worker=getenv('WPCONNECTOR_QA_WORKER');
$dir=realpath(getenv('WPCONNECTOR_QA_RACE_DIR'));
if(!in_array($worker,array('one','two'),true)||$dir!==realpath(getenv('RUNNER_TEMP').'/combined-package/race'))throw new RuntimeException('Invalid fixture worker.');
global $wpdb;
$joined=false;
add_filter('query',static function($sql)use($worker,$dir,&$joined,$wpdb){
    if(!$joined && preg_match('/^\s*INSERT\s+INTO\b/i',$sql) && strpos($sql,$wpdb->options)!==false && strpos($sql,'wpconnector_mutation_lock')!==false){
        $joined=true;
        if(file_put_contents($dir.'/'.$worker.'.ready','ready')!==5)throw new RuntimeException('Barrier write failed.');
        $limit=microtime(true)+15;
        do{
            clearstatcache();
            if(is_file($dir.'/one.ready')&&is_file($dir.'/two.ready'))return $sql;
            usleep(10000);
        }while(microtime(true)<$limit);
        throw new RuntimeException('Concurrent fixture barrier timed out.');
    }
    return $sql;
});
$store=new \Webactueel\WordPressConnector\Runtime\ProcessedStore();
$token=$store->acquireMutationLock('fixture-race-'.$worker);
if(!$joined)throw new RuntimeException('Fixture did not reach concurrent insert.');
$result=$token===''?'denied':'acquired';
if(file_put_contents($dir.'/'.$worker.'.result',$result)!==strlen($result))throw new RuntimeException('Result write failed.');
// Do not release either lock while the other worker is executing. No provider mutation.
