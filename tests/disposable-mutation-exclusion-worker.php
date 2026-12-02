<?php
/** Test-only: exercise concurrent exclusive lock behavior on local synthetic WP. */
if (!defined('WP_CLI') || !WP_CLI || getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('WPCONNECTOR_QA_DISPOSABLE') !== '1' || wp_get_environment_type() !== 'local'
    || home_url('/') !== 'http://127.0.0.1:8765/' || realpath(ABSPATH) !== realpath(getenv('RUNNER_TEMP') . '/connector-combined-wordpress')) {
    throw new RuntimeException('Unexpected fixture environment.');
}
$worker=getenv('WPCONNECTOR_QA_WORKER');
$phase=getenv('WPCONNECTOR_QA_PHASE');
$dir=realpath(getenv('WPCONNECTOR_QA_RACE_DIR'));
if(!in_array($worker,array('one','two'),true)||!in_array($phase,array('lock','reservation','oidc'),true)||$dir!==realpath(getenv('RUNNER_TEMP').'/combined-package/race-'.$phase))throw new RuntimeException('Invalid fixture worker.');
$option_name=$phase==='lock'?'wpconnector_mutation_lock':($phase==='reservation'?'wpconnector_processed_'.hash('sha256','fixture-race-reservation'):'wpconnector_oidc_replay_'.hash('sha256','fixture-race-oidc'));
global $wpdb;
$joined=false;
add_filter('query',static function($sql)use($worker,$dir,&$joined,$wpdb,$option_name){
    if(!$joined && preg_match('/^\s*INSERT\s+INTO\b/i',$sql) && strpos($sql,$wpdb->options)!==false && strpos($sql,$option_name)!==false){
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
if ($phase==='lock') {
    $token=$store->acquireMutationLock('fixture-race-'.$worker);
    $result=$token===''?'denied':'acquired';
    if($result==='acquired'&&file_put_contents($dir.'/'.$worker.'.token',$token)!==strlen($token))throw new RuntimeException('Token fixture write failed.');
} elseif ($phase==='reservation') {
    try {
        $store->begin('fixture-race-reservation',hash('sha256','fixture-'.$worker),'audit.fixture');
        $result='acquired';
    } catch (RuntimeException $error) {
        if(strpos($error->getMessage(),'could not be reserved')===false)throw $error;
        $result='denied';
    }
} else {
    // Exercise only the actual replay-storage step with synthetic claims.
    // JWT signature/audience/issuer verification has separate contract tests.
    $method=new ReflectionMethod(\Webactueel\WordPressConnector\Security\GitHubOidc::class,'assert_not_replayed');
    try {
        $method->invoke(new \Webactueel\WordPressConnector\Security\GitHubOidc(),array('jti'=>'fixture-race-oidc','exp'=>(int)getenv('WPCONNECTOR_QA_OIDC_EXP')+($worker==='two'?1:0)));
        $result='acquired';
    } catch (RuntimeException $error) {
        if(strpos($error->getMessage(),'already used')===false&&strpos($error->getMessage(),'storage unavailable')===false)throw $error;
        $result='denied';
    }
}
if(!$joined)throw new RuntimeException('Fixture did not reach concurrent insert.');
if(file_put_contents($dir.'/'.$worker.'.result',$result)!==strlen($result))throw new RuntimeException('Result write failed.');
// Leave the winner's lock/reservation intact for independent verification.
