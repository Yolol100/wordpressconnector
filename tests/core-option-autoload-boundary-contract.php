<?php
/**
 * Exact option-autoload boundary: a native value/effective-autoload read
 * cannot establish a reversible raw row. No managed provider call is allowed.
 */
declare(strict_types=1);
$mode = $argv[1] ?? 'modern';
if (!in_array($mode, array('modern','legacy','unavailable'), true)) {
    throw new LogicException('Unsupported test mode.');
}

$GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>'legacy' === $mode ? 'yes' : 'on');
$GLOBALS['fixture_get_calls'] = 0;
$GLOBALS['fixture_membership_calls'] = 0;
$GLOBALS['fixture_autoload_writes'] = 0;
$GLOBALS['fixture_value_writes'] = 0;
$GLOBALS['fixture_deletes'] = 0;
$GLOBALS['fixture_filters'] = array();
$GLOBALS['fixture_loaded_mismatch'] = false;
$GLOBALS['fixture_loaded_error'] = false;
$GLOBALS['fixture_loaded_unstable'] = false;
$GLOBALS['fixture_external_cache'] = false;
$GLOBALS['fixture_force_invalid'] = false;
$GLOBALS['wpdb'] = (object) array('last_error'=>'');
function has_filter($hook) { return in_array($hook,$GLOBALS['fixture_filters'],true); }
function is_serialized($value): bool { return is_string($value) && 0 === strpos($value,'a:'); }
function wp_using_ext_object_cache(): bool { return $GLOBALS['fixture_external_cache']; }
function wp_cache_delete($key,$group=''): bool { return true; }
function maybe_serialize($value) { return is_array($value) ? serialize($value) : (string)$value; }
function get_option($name, $default = false) {
    ++$GLOBALS['fixture_get_calls'];
    return 'blogdescription' === $name && isset($GLOBALS['fixture_row']) ? $GLOBALS['fixture_row']['value'] : $default;
}
if ('modern' === $mode) {
    function wp_autoload_values_to_autoload(): array { return array('yes','on','auto-on','auto'); }
    function wp_determine_option_autoload_value() { throw new LogicException('Verification does not write or determine a new token.'); }
}
function wp_load_alloptions($force_cache = false) {
    ++$GLOBALS['fixture_membership_calls'];
    if (!$force_cache) { throw new LogicException('Expected forced native membership reload.'); }
    if ($GLOBALS['fixture_loaded_error']) { $GLOBALS['wpdb']->last_error = 'Synthetic membership read failure'; return array(); }
    if ($GLOBALS['fixture_force_invalid']) { return null; }
    if ($GLOBALS['fixture_loaded_mismatch']) { return array('blogdescription'=>'Native membership mismatch'); }
    if ($GLOBALS['fixture_loaded_unstable'] && 0 === $GLOBALS['fixture_membership_calls'] % 2) { return array(); }
    $tokens = function_exists('wp_autoload_values_to_autoload') ? wp_autoload_values_to_autoload() : array('yes');
    $row = $GLOBALS['fixture_row'] ?? null;
    return is_array($row) && in_array($row['autoload'],$tokens,true) ? array('blogdescription'=>$row['value']) : array();
}

if ('unavailable' !== $mode) {
    function wp_set_option_autoload($name,$autoload): bool {
        if ('blogdescription' !== $name || !is_bool($autoload)) {
            throw new LogicException('Unexpected native autoload write.');
        }
        ++$GLOBALS['fixture_autoload_writes'];
        $row = $GLOBALS['fixture_row'] ?? null;
        if (!is_array($row)) { return false; }
        $modern = function_exists('wp_autoload_values_to_autoload');
        $target = $autoload ? ($modern ? 'on' : 'yes') : ($modern ? 'off' : 'no');
        if ($row['autoload'] === $target) { return false; }
        $GLOBALS['fixture_row']['autoload'] = $target;
        return true;
    }
}
function update_option($name,$value,$autoload = null): bool {
    ++$GLOBALS['fixture_value_writes'];
    $row = $GLOBALS['fixture_row'] ?? null;
    if (is_array($row) && $row['value'] === $value) { return false; } // Core: unchanged value skips autoload.
    return true;
}
function delete_option($name): bool {
    ++$GLOBALS['fixture_deletes'];
    throw new LogicException('Managed option must never delete an option.');
}
function esc_html($value): string { return (string)$value; }
function option_assert($condition, string $message): void {
    if (!$condition) { throw new LogicException($message); }
}
function option_observed(): array {
    return array('value'=>get_option('blogdescription',null),
        'loaded'=>array_key_exists('blogdescription',wp_load_alloptions(true)));
}
$root = dirname(__DIR__);
foreach (array('Support/Json.php','Support/class-fingerprint.php','Support/Input.php','Security/Policy.php',
    'Adapters/class-coreadapter.php') as $path) {
    require_once $root . '/plugin/wordpressconnector/includes/' . $path;
}
use Webactueel\WordPressConnector\Security\Policy;
use Webactueel\WordPressConnector\Support\Fingerprint;
$adapter = new \Webactueel\WordPressConnector\Adapters\CoreAdapter();
Policy::setPublicRepositoryContext(false);
$payload = array('name'=>'blogdescription','value'=>'Test description','autoload'=>false);

// This model implements the documented native Option API's observable state.
// In core >=6.6 these distinct raw tokens share the same value and effective
// load behavior, yet an exact native bool setter cannot restore legacy or
// heuristic aliases. An effective-read fingerprint would collide.
if ('modern' === $mode) {
    foreach (array(array('on','yes','auto','auto-on'),array('off','no','auto-off')) as $aliases) {
        $observations = array();
        $raw = array();
        foreach ($aliases as $token) {
            $GLOBALS['fixture_row']['autoload'] = $token;
            $observations[] = Fingerprint::make(option_observed());
            $raw[] = Fingerprint::make($GLOBALS['fixture_row']);
        }
        option_assert(1 === count(array_unique($observations)), 'Effective model did not expose the raw alias ambiguity.');
        option_assert(count($aliases) === count(array_unique($raw)), 'Raw states must not collide.');
    }
    // Explicitly demonstrate why guessing from the effective boolean is not
    // an exact undo. These writes are isolated in-memory mock calls only.
    foreach (array('yes','auto','auto-on','no','auto-off') as $token) {
        $GLOBALS['fixture_row']['autoload'] = $token;
        $before = $GLOBALS['fixture_row'];
        $wasLoaded = option_observed()['loaded'];
        wp_set_option_autoload('blogdescription',!$wasLoaded);
        wp_set_option_autoload('blogdescription',$wasLoaded);
        option_assert($before !== $GLOBALS['fixture_row'] && $wasLoaded === option_observed()['loaded'],
            'Bool restore incorrectly treated effective equivalence as exact raw recovery.');
    }
}
if ('legacy' === $mode) {
    // Core <6.6 can write legacy yes/no but unchanged update_option values do
    // not set autoload. The whole supported version range must not be treated
    // as one raw token model or preview without an exact observed row.
    $GLOBALS['fixture_row']['autoload'] = 'yes';
    option_assert(false === update_option('blogdescription','Test description',false)
        && 'yes' === $GLOBALS['fixture_row']['autoload'], 'Unchanged value incorrectly altered autoload.');
    option_assert(wp_set_option_autoload('blogdescription',false) && 'no' === $GLOBALS['fixture_row']['autoload']
        && wp_set_option_autoload('blogdescription',true) && 'yes' === $GLOBALS['fixture_row']['autoload'],
        'Legacy setter model failed to restore explicit yes/no.');
}
if ('unavailable' === $mode) {
    option_assert(!function_exists('wp_set_option_autoload'),'Missing native setter model was not exercised.');
}

// Missing and explicitly present null must not be conflated by legacy
// value reads. Creation would require an unauthorized deletion on undo.
$GLOBALS['fixture_row'] = null;
$absent = option_observed();
$GLOBALS['fixture_row'] = array('value'=>null,'autoload'=>'no');
option_assert($absent === option_observed(),'Legacy value/default model did not demonstrate presence ambiguity.');

// Production managed adapter explicitly fails closed at the boundary before
// reading any value or calling any provider, including dry-run and signed undo.
$GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>'modern' === $mode ? 'auto-on' : 'yes');
$before = $GLOBALS['fixture_row'];
$counts = array($GLOBALS['fixture_get_calls'],$GLOBALS['fixture_membership_calls'],
    $GLOBALS['fixture_autoload_writes'],$GLOBALS['fixture_value_writes'],$GLOBALS['fixture_deletes']);
foreach (array(
    array('management_execution'=>true,'dry_run'=>true),
    array('management_execution'=>true,'dry_run'=>false),
    array('management_execution'=>true,'rollback_mode'=>true),
    array('management_rollback'=>true,'rollback_mode'=>true),
) as $context) {
    try {
        $adapter->optionUpdate($payload,$context);
        throw new LogicException('Managed option update was falsely admitted.');
    } catch (RuntimeException $error) {
        option_assert('Managed option update cannot verify exact stored autoload recovery.' === $error->getMessage(),
            'Unexpected managed option failure: '.$error->getMessage());
    }
}
option_assert($before === $GLOBALS['fixture_row'] && $counts === array($GLOBALS['fixture_get_calls'],$GLOBALS['fixture_membership_calls'],
    $GLOBALS['fixture_autoload_writes'],$GLOBALS['fixture_value_writes'],$GLOBALS['fixture_deletes']),
    'Denied managed option touched native reads or writes.');

// Direct existing legacy option behavior and blocked-key rules remain intact.
$legacy = $adapter->optionUpdate($payload,array('dry_run'=>true));
option_assert($legacy['_current_fingerprint'] === Fingerprint::make('Test description'),
    'Legacy private preview compatibility changed.');
try {
    $adapter->optionUpdate(array('name'=>'active_plugins','value'=>'x'),array('dry_run'=>true));
    throw new LogicException('Legacy option protected-key check was lost.');
} catch (RuntimeException $error) {
    option_assert(false !== strpos($error->getMessage(),'System-owned option'),'Unexpected protected-key result.');
}


// Effective native membership is a read-only observation, never raw-token
// proof or a managed write/restore route. Aliases intentionally collapse.
$verifier = '\Webactueel\WordPressConnector\Support\OptionStorage';
$writeCounts = array($GLOBALS['fixture_autoload_writes'],$GLOBALS['fixture_value_writes'],$GLOBALS['fixture_deletes']);
$expected = static function(bool $loaded): array {
    return array('value'=>'Test description','effective_autoload'=>$loaded,'raw_token_verified'=>false,'exact_recovery_supported'=>false);
};
$tokens = 'modern' === $mode ? array('on'=>true,'yes'=>true,'auto'=>true,'auto-on'=>true,'off'=>false,'no'=>false,'auto-off'=>false,'unknown-token'=>false) : array('yes'=>true,'no'=>false,'unknown-token'=>false);
foreach ($tokens as $token=>$loaded) {
    $GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>$token);
    option_assert($expected($loaded) === $verifier::effective_scalar_state('blogdescription'),'Effective membership or raw-unverified marker wrong.');
}
$GLOBALS['fixture_row'] = null;
option_assert(null === $verifier::effective_scalar_state('blogdescription'),'Stable absence was not preserved.');
$denied = static function(string $message) use ($verifier): void {
    try {
        $verifier::effective_scalar_state('blogdescription');
        throw new LogicException('Uncertain effective observation was falsely admitted.');
    } catch (RuntimeException $error) {
        option_assert(false !== strpos($error->getMessage(),$message),'Unexpected effective observation failure: '.$error->getMessage());
    }
};
$GLOBALS['fixture_loaded_mismatch'] = true;
$denied('disagrees with existence');
$GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>'modern' === $mode ? 'on' : 'yes');
$denied('matching bounded scalar values');
$GLOBALS['fixture_loaded_mismatch'] = false;
$GLOBALS['fixture_loaded_unstable'] = true;
$denied('changed during verification');
$GLOBALS['fixture_loaded_unstable'] = false;
$GLOBALS['fixture_loaded_error'] = true;
$denied('membership could not be observed');
$GLOBALS['fixture_loaded_error'] = false;
$GLOBALS['wpdb']->last_error = '';
$GLOBALS['fixture_force_invalid'] = true;
$denied('membership could not be observed');
$GLOBALS['fixture_force_invalid'] = false;
foreach (array('a:0:{}',str_repeat('x',8193)) as $invalid) {
    $GLOBALS['fixture_row'] = array('value'=>$invalid,'autoload'=>'modern' === $mode ? 'on' : 'yes');
    $denied('matching bounded scalar values');
}
$GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>'modern' === $mode ? 'on' : 'yes');
$beforeFilter = $GLOBALS['fixture_membership_calls'];
$GLOBALS['fixture_filters'] = array('pre_option_blogdescription');
$denied('active option filters');
$GLOBALS['fixture_filters'] = array('wp_autoload_values_to_autoload');
$denied('transformed option');
$GLOBALS['fixture_filters'] = array();
$GLOBALS['fixture_external_cache'] = true;
$denied('without external cache');
$GLOBALS['fixture_external_cache'] = false;
option_assert($beforeFilter === $GLOBALS['fixture_membership_calls'],'Filtered or externally cached target reached membership reload.');
try {
    $verifier::effective_scalar_state('active_plugins');
    throw new LogicException('Protected system key falsely admitted.');
} catch (RuntimeException $error) {
    option_assert(false !== strpos($error->getMessage(),'System-owned option'),'Unexpected protected-key failure.');
}
option_assert($beforeFilter === $GLOBALS['fixture_membership_calls'] &&
    $writeCounts === array($GLOBALS['fixture_autoload_writes'],$GLOBALS['fixture_value_writes'],$GLOBALS['fixture_deletes']),
    'Verifier wrote state or observed protected storage.');
echo "PASS: {$mode} native effective autoload membership/value verifier; raw token/recovery unproven, zero writes, no new route\n";
echo "PASS: {$mode} option autoload limitation and explicit managed preflight/apply/rollback denial; no provider calls on denied path\n";
