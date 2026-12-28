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
$GLOBALS['fixture_raw_override'] = false;
$GLOBALS['fixture_raw_error'] = false;
if (!defined('ARRAY_A')) { define('ARRAY_A','ARRAY_A'); }
function has_filter($hook) { return in_array($hook,$GLOBALS['fixture_filters'],true); }
function is_serialized($value): bool { return is_string($value) && 0 === strpos($value,'a:'); }
final class ExactOptionReadFixture {
    public string $options = 'wp_options';
    public string $last_error = '';
    public int $prepared = 0;
    public int $reads = 0;
    public function prepare($sql,$table,$name): array {
        if ('SELECT option_value, autoload FROM %i WHERE option_name = %s' !== $sql || $this->options !== $table || 'blogdescription' !== $name) {
            throw new LogicException('Any non-exact prepared row read is forbidden.');
        }
        ++$this->prepared;
        return array($sql,$table,$name);
    }
    public function get_row($prepared,$shape): ?array {
        if (array('SELECT option_value, autoload FROM %i WHERE option_name = %s','wp_options','blogdescription') !== $prepared || ARRAY_A !== $shape) {
            throw new LogicException('Unexpected raw option query or response format.');
        }
        ++$this->reads;
        if ($GLOBALS['fixture_raw_error']) { $this->last_error = 'Synthetic read failure'; return null; }
        $row = $GLOBALS['fixture_row'] ?? null;
        if ($GLOBALS['fixture_raw_override'] && is_array($row)) {
            return array('option_value'=>'Raw/native mismatch','autoload'=>$row['autoload']);
        }
        return is_array($row) ? array('option_value'=>$row['value'],'autoload'=>$row['autoload']) : null;
    }
}
$GLOBALS['wpdb'] = new ExactOptionReadFixture();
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
function wp_load_alloptions($force_cache = false): array {
    ++$GLOBALS['fixture_membership_calls'];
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


// Approved raw verification helper is strictly read-only; it is not registered
// as an action and leaves the previously proved managed-write denial intact.
$verifier = '\Webactueel\WordPressConnector\Support\OptionStorage';
$db = $GLOBALS['wpdb'];
$writeCounts = array($GLOBALS['fixture_autoload_writes'],$GLOBALS['fixture_value_writes'],$GLOBALS['fixture_deletes']);
$priorReads = $db->reads;
if ('modern' === $mode) {
    foreach (array('on','off') as $token) {
        $GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>$token);
        option_assert(array('value'=>'Test description','autoload'=>$token) === $verifier::explicit_scalar_row('blogdescription'),'Explicit raw token was not observed exactly.');
    }
    $GLOBALS['fixture_row'] = null;
    option_assert(null === $verifier::explicit_scalar_row('blogdescription'),'Verified absence was not preserved.');
    foreach (array('yes','no','auto','auto-on','auto-off') as $token) {
        $GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>$token);
        try {
            $verifier::explicit_scalar_row('blogdescription');
            throw new LogicException('Heuristic/legacy token was falsely verified as reproducible.');
        } catch (RuntimeException $error) {
            option_assert(false !== strpos($error->getMessage(),'explicit reproducible autoload token'),'Unexpected raw token failure.');
        }
    }
    $GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>'on');
    $GLOBALS['fixture_raw_override'] = true;
    try {
        $verifier::explicit_scalar_row('blogdescription');
        throw new LogicException('Native/raw mismatch was falsely admitted.');
    } catch (RuntimeException $error) {
        option_assert(false !== strpos($error->getMessage(),'bounded nonserialized scalar'),'Unexpected mismatch failure.');
    }
    $GLOBALS['fixture_raw_override'] = false;
    foreach (array('a:0:{}',str_repeat('x',8193)) as $invalid) {
        $GLOBALS['fixture_row'] = array('value'=>$invalid,'autoload'=>'on');
        try {
            $verifier::explicit_scalar_row('blogdescription');
            throw new LogicException('Nonreproducible raw value was falsely admitted.');
        } catch (RuntimeException $error) {
            option_assert(false !== strpos($error->getMessage(),'bounded nonserialized scalar'),'Unexpected invalid scalar failure.');
        }
    }
    $GLOBALS['fixture_row'] = array('value'=>'Test description','autoload'=>'on');
    $GLOBALS['fixture_raw_error'] = true;
    try {
        $verifier::explicit_scalar_row('blogdescription');
        throw new LogicException('Failed raw read falsely admitted as verified absence.');
    } catch (RuntimeException $error) {
        option_assert(false !== strpos($error->getMessage(),'Exact option row could not be observed'),'Unexpected raw read failure.');
    }
    $GLOBALS['fixture_raw_error'] = false;
    $db->last_error = '';
    $beforeFilter = $db->reads;
    $GLOBALS['fixture_filters'] = array('pre_option_blogdescription');
    try {
        $verifier::explicit_scalar_row('blogdescription');
        throw new LogicException('Filtered native read falsely admitted.');
    } catch (RuntimeException $error) {
        option_assert(false !== strpos($error->getMessage(),'active option filters'),'Unexpected filtered read failure.');
    }
    $GLOBALS['fixture_filters'] = array();
    option_assert($beforeFilter === $db->reads,'Filtered target reached raw SQL.');
    option_assert($db->reads - $priorReads === 12 && $db->prepared === $db->reads,'Unexpected number of prepared exact-one-row reads.');
} else {
    try {
        $verifier::explicit_scalar_row('blogdescription');
        throw new LogicException('Unsupported native autoload API falsely admitted.');
    } catch (RuntimeException $error) {
        option_assert(false !== strpos($error->getMessage(),'native explicit autoload API'),'Unexpected unavailable native API failure.');
    }
    option_assert($priorReads === $db->reads,'Unsupported native API reached raw SQL.');
}
$beforeProtected = $db->reads;
try {
    $verifier::explicit_scalar_row('active_plugins');
    throw new LogicException('Protected system key falsely admitted.');
} catch (RuntimeException $error) {
    option_assert(false !== strpos($error->getMessage(),'System-owned option'),'Unexpected protected-key failure.');
}
option_assert($beforeProtected === $db->reads && $writeCounts === array($GLOBALS['fixture_autoload_writes'],$GLOBALS['fixture_value_writes'],$GLOBALS['fixture_deletes']),'Verifier wrote state or queried protected storage.');
echo "PASS: {$mode} exact prepared raw autoload verifier; no writes, no protected key queries, no new route\n";

echo "PASS: {$mode} option autoload limitation and explicit managed preflight/apply/rollback denial; no provider calls on denied path\n";
