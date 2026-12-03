<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$store = file_get_contents($root . '/plugin/wordpressconnector/includes/Runtime/class-processedstore.php');
$storeImplementation = file_get_contents($root . '/plugin/wordpressconnector/includes/Runtime/trait-processedstoremethods.php');
if (!is_string($store) || !is_string($storeImplementation)) { throw new RuntimeException('Missing canonical processedstore source.'); }
$store .= $storeImplementation;
$runner = file_get_contents($root . '/plugin/wordpressconnector/includes/Runtime/class-runner.php');
if ($store === false || $runner === false) { fwrite(STDERR, "Unable to read runtime lock sources.\n"); exit(1); }
$normalizedStore = preg_replace('/\\s+/', '', $store);
if (! is_string($normalizedStore)) { throw new RuntimeException('Could not normalize processed lock implementation.'); }
$storeChecks = array('private const LOCK_KEY'=>'mutation lock key','private const LOCK_TTL'=>'stale lock TTL','ReleaseApproval::insert_unique_claim(self::LOCK_KEY'=>'insert-only initial lock acquisition','ReleaseApproval::insert_unique_claim($key,$record)'=>'insert-only request reservation','compare_and_swap_lock'=>'stale lock compare-and-swap','delete_lock_if_value'=>'conditional lock release','wp_cache_delete(self::LOCK_KEY'=>'option cache invalidation');
foreach ($storeChecks as $needle=>$label) { if (strpos($normalizedStore, preg_replace('/\\s+/', '', $needle))===false) { fwrite(STDERR,"ProcessedStore missing {$label}.\n"); exit(1); } }

if (strpos($normalizedStore,'add_option(self::LOCK_KEY')!==false || strpos($normalizedStore,'add_option($key,$record')!==false) {
    throw new RuntimeException('WordPress option upsert is unsafe for an atomic claim.');
}

$claimSource = file_get_contents($root . '/plugin/wordpressconnector/includes/Security/class-releaseapproval.php');
if (! is_string($claimSource)) { throw new RuntimeException('Missing canonical shared claim implementation.'); }
$normalizedClaim = preg_replace('/\s+/', '', $claimSource);
foreach (array('$wpdb->insert(', 'maybe_serialize($value)', "wp_cache_delete('notoptions','options')", 'suppress_errors($previous)') as $needle) {
    if (strpos($normalizedClaim, $needle) === false) throw new RuntimeException('Shared atomic claim guard missing: ' . $needle);
}
$normalized = preg_replace('/\s+/', '', $runner);
if (! is_string($normalized)) { exit(1); }
$runnerChecks = array('$this->processed->acquireMutationLock($request->id())'=>'mutation lock acquisition','$this->processed->get($request->id())'=>'idempotency recheck after acquisition','$this->processed->begin($request->id(),$request_fingerprint,$request->action())'=>'durable pending reservation before mutation','finally{'=>'guaranteed lock cleanup','$this->processed->releaseMutationLock($lock_token)'=>'mutation lock release','execute_with_state_guards'=>'state guard inside serialized mutation path');
foreach ($runnerChecks as $needle=>$label) { if (strpos($normalized,$needle)===false) { fwrite(STDERR,"Runner missing {$label}.\n"); exit(1); } }
$acquirePosition=strpos($normalized,'$this->processed->acquireMutationLock($request->id())');$getPosition=strpos($normalized,'$this->processed->get($request->id())');$beginPosition=strpos($normalized,'$this->processed->begin($request->id(),$request_fingerprint,$request->action())');$executePosition=strpos($normalized,'$data=$this->execute_with_state_guards(');$putPosition=strpos($normalized,'$this->processed->put(');
if($acquirePosition===false||$getPosition===false||$beginPosition===false||$executePosition===false||$putPosition===false||!($acquirePosition<$getPosition&&$getPosition<$beginPosition&&$beginPosition<$executePosition&&$executePosition<$putPosition)){fwrite(STDERR,"Mutation lock/idempotency execution order is unsafe.\n");exit(1);}
echo "mutation lock contract OK\n";
