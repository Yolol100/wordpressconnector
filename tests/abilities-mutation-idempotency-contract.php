<?php

declare(strict_types=1);

if (! defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }

require_once __DIR__ . '/fixtures/elementor/modules/mcp/abilities/native-ability-fixture.php';
if (! defined('WP_PLUGIN_DIR')) { define('WP_PLUGIN_DIR', __DIR__ . '/fixtures'); }

$test_options = array();
$test_actions = array();
$test_filters = array();

function wp_json_encode($value)
{
    return json_encode($value);
}

function current_user_can($capability): bool
{
    return 'manage_options' === (string) $capability;
}

function update_option($name, $value, $autoload = false): bool
{
    global $test_options;
    $test_options[(string) $name] = $value;
    return true;
}

function get_option($name, $default = false)
{
    global $test_options;
    if ('active_plugins' === (string) $name) {
        return array('elementor/elementor.php');
    }
    return array_key_exists((string) $name, $test_options) ? $test_options[(string) $name] : $default;
}

function get_site_option($name, $default = false)
{
    return $default;
}

function add_action($hook, $callback, $priority = 10, $acceptedArgs = 1): void
{
    global $test_actions;
    $test_actions[(string) $hook][] = array($callback, (int) $priority, (int) $acceptedArgs);
}

function remove_action($hook, $callback, $priority = 10): bool
{
    global $test_actions;
    $hook = (string) $hook;
    if (empty($test_actions[$hook])) return false;
    foreach ($test_actions[$hook] as $index => $entry) {
        if ($entry[0] === $callback && $entry[1] === (int) $priority) {
            unset($test_actions[$hook][$index]);
            return true;
        }
    }
    return false;
}

function do_action($hook, ...$args): void
{
    global $test_actions;
    foreach ($test_actions[(string) $hook] ?? array() as $entry) {
        call_user_func_array($entry[0], array_slice($args, 0, $entry[2]));
    }
}

function add_filter($hook, $callback, $priority = 10, $acceptedArgs = 1): void
{
    global $test_filters;
    $test_filters[(string) $hook][] = array($callback, (int) $priority, (int) $acceptedArgs);
    if ('elementor/mcp/pre_execute_guard' === (string) $hook) {
        $GLOBALS['connector_guard_filter_arities'][] = (int) $acceptedArgs;
    }
}

function remove_filter($hook, $callback, $priority = 10): bool
{
    global $test_filters;
    $hook = (string) $hook;
    if (empty($test_filters[$hook])) return false;
    foreach ($test_filters[$hook] as $index => $entry) {
        if ($entry[0] === $callback && $entry[1] === (int) $priority) {
            unset($test_filters[$hook][$index]);
            return true;
        }
    }
    return false;
}

function apply_filters($hook, $value, ...$args)
{
    global $test_filters;
    $entries = array_values($test_filters[(string) $hook] ?? array());
    usort($entries, static function (array $a, array $b): int {
        return $a[1] <=> $b[1];
    });
    foreach ($entries as $entry) {
        $callArgs = array_merge(array($value), $args);
        $value = call_user_func_array($entry[0], array_slice($callArgs, 0, $entry[2]));
    }
    return $value;
}

function add_option($name, $value, $deprecated = '', $autoload = false): bool
{
    global $test_options;
    $name = (string) $name;
    if (array_key_exists($name, $test_options)) {
        return false;
    }
    $test_options[$name] = $value;
    return true;
}

function delete_option($name): bool
{
    global $test_options;
    unset($test_options[(string) $name]);
    return true;
}

function wp_cache_delete($key, $group = ''): bool
{
    return true;
}

function wp_generate_uuid4(): string
{
    static $counter = 0;
    ++$counter;
    return sprintf('00000000-0000-4000-8000-%012d', $counter);
}

final class WP_Error
{
    private string $code;
    public function __construct(string $code) { $this->code = $code; }
    public function get_error_code(): string { return $this->code; }
}
function is_wp_error($value): bool
{
    return $value instanceof WP_Error;
}


function maybe_serialize($value) { return is_array($value) ? serialize($value) : (string)$value; }

final class AbilityMutationContractWpdb
{
    public string $options = 'wp_options';
    public bool $errors_suppressed = false;
    public function suppress_errors($value = true): bool {
        $old = $this->errors_suppressed;
        $this->errors_suppressed = (bool)$value;
        return $old;
    }
    public function insert($table, $data, $format = null) {
        if ($table !== $this->options || ($data['autoload'] ?? null) !== 'no'
            || $format !== array('%s', '%s', '%s') || !$this->errors_suppressed) {
            throw new RuntimeException('Invalid atomic option insert.');
        }
        $name = $data['option_name'];
        if (array_key_exists($name, $GLOBALS['test_options'])) return false;
        $raw = $data['option_value'];
        if (!is_string($raw)) throw new RuntimeException('Option value must be serialized.');
        $GLOBALS['test_options'][$name] = strpos($raw, 'a:') === 0 ? unserialize($raw, array('allowed_classes'=>false)) : $raw;
        return 1;
    }

    public function delete($table, $where, $format = null): int
    {
        global $test_options;
        $name = isset($where['option_name']) ? (string) $where['option_name'] : '';
        if ('' === $name || ! array_key_exists($name, $test_options)) {
            return 0;
        }
        unset($test_options[$name]);
        return 1;
    }

    public function update($table, $data, $where, $format = null, $where_format = null): int
    {
        global $test_options;
        $name = isset($where['option_name']) ? (string) $where['option_name'] : '';
        $expected = $where['option_value'] ?? null;
        if ('' === $name || ! array_key_exists($name, $test_options) || $test_options[$name] !== $expected) {
            return 0;
        }
        $test_options[$name] = $data['option_value'] ?? null;
        return 1;
    }
}

$wpdb = new AbilityMutationContractWpdb();

final class AbilityMutationContractAbility
{
    public static int $executions = 0;
    public static bool $provider_error = false;
    public static bool $pre_execution_error = false;
    public static bool $guard_error = false;
    public static bool $status_error = false;
    public static bool $destructive = false;
    public static bool $legacy_hook = false;
    protected $execute_callback;

    public function __construct()
    {
        $this->execute_callback = array(
            new \Elementor\Modules\Mcp\Abilities\Contract_Native_Ability('elementor/manage-global-variable'),
            'execute_guarded'
        );
    }

    public function get_meta(): array
    {
        return array(
            'show_in_rest' => true,
            'mcp' => array('public' => true),
            'annotations' => array(
                'readonly' => false,
                'destructive' => self::$destructive,
                'idempotent' => false,
            ),
        );
    }

    public function get_label(): string { return 'Elementor test mutation'; }
    public function get_description(): string { return 'Test mutation with oversized output.'; }
    public function get_category(): string { return 'elementor'; }
    public function get_input_schema(): array { return array('type' => 'object'); }
    public function get_output_schema(): array { return array('type' => 'string'); }

    public function execute($input = null)
    {
        if (self::$pre_execution_error) {
            return new WP_Error('ability_invalid_permissions');
        }

        if (self::$legacy_hook) {
            do_action('wp_before_execute_ability', 'elementor/manage-global-variable', $input);
        } else {
            do_action('wp_before_execute_ability', 'elementor/manage-global-variable', $input, $this);
        }

        $provider = $this->execute_callback[0];
        $availability = $provider->is_available();
        if (is_wp_error($availability)) {
            return $availability;
        }

        if (self::$destructive) {
            $guard = apply_filters(
                'elementor/mcp/pre_execute_guard',
                self::$guard_error ? new WP_Error('elementor_guard_blocked') : null,
                $input
            );
            if (is_wp_error($guard)) {
                return $guard;
            }
        }

        ++self::$executions;
        if (self::$provider_error) {
            return new WP_Error('ability_invalid_output');
        }
        if (self::$status_error) {
            return array('status' => 'error', 'code' => 'elementor_provider_status');
        }
        return str_repeat('x', 270000);
    }
}

$ability = new AbilityMutationContractAbility();

function wp_get_ability(string $name)
{
    global $ability;
    return 'elementor/manage-global-variable' === $name ? $ability : null;
}

require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/class-json.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Security/class-policy.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-registry.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-request.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-result.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-snapshotstore.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-processedstore.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Adapters/class-abilitiesadapter.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-runner.php';

$registry = new \Webactueel\WordPressConnector\Runtime\Registry();
$adapter = new \Webactueel\WordPressConnector\Adapters\AbilitiesAdapter();
$adapter->register($registry);

$runner = new \Webactueel\WordPressConnector\Runtime\Runner(
    $registry,
    new \Webactueel\WordPressConnector\Runtime\SnapshotStore(),
    new \Webactueel\WordPressConnector\Runtime\ProcessedStore()
);

$request = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-retry-0001',
    'action' => 'wordpress.ability.execute',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'name' => 'elementor/manage-global-variable',
        'input' => array('value' => '#ffffff'),
    ),
));

$first = $runner->run($request);
if (true !== ($first['ok'] ?? false)
    || true !== ($first['data']['execution_completed'] ?? false)
    || true !== ($first['data']['result_omitted'] ?? false)
    || 1 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "First completed Ability mutation did not return a bounded terminal success.\n");
    exit(1);
}

$second = $runner->run($request);
if (true !== ($second['ok'] ?? false)
    || true !== ($second['data']['idempotent_replay'] ?? false)
    || 1 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Retry after completed Ability mutation executed provider code again.\n");
    exit(1);
}

AbilityMutationContractAbility::$provider_error = true;
$errorRequest = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-error-0002',
    'action' => 'wordpress.ability.execute',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'name' => 'elementor/manage-global-variable',
        'input' => array('value' => '#000000'),
    ),
));
$errorFirst = $runner->run($errorRequest);
if (false !== ($errorFirst['ok'] ?? true)
    || true !== ($errorFirst['meta']['terminal_mutation'] ?? false)
    || 'ability_invalid_output' !== ($errorFirst['meta']['terminal_context']['provider_error_code'] ?? null)
    || 2 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Provider WP_Error was not recorded as a terminal mutation outcome.\n");
    exit(1);
}
$errorReplay = $runner->run($errorRequest);
if (false !== ($errorReplay['ok'] ?? true)
    || true !== ($errorReplay['meta']['idempotent_replay'] ?? false)
    || true !== ($errorReplay['meta']['terminal_mutation'] ?? false)
    || 2 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Retry after terminal provider error executed the Ability again.\n");
    exit(1);
}

$differentPayload = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-error-0002',
    'action' => 'wordpress.ability.execute',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'name' => 'elementor/manage-global-variable',
        'input' => array('value' => '#111111'),
    ),
));
$differentResult = $runner->run($differentPayload);
if (false !== ($differentResult['ok'] ?? true)
    || false === strpos((string) ($differentResult['error'] ?? ''), 'different mutation')
    || 2 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "request_id reuse with a changed Ability payload did not fail closed.\n");
    exit(1);
}

AbilityMutationContractAbility::$provider_error = false;
AbilityMutationContractAbility::$pre_execution_error = true;
$preflightRequest = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-preflight-0004',
    'action' => 'wordpress.ability.execute',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'name' => 'elementor/manage-global-variable',
        'input' => array('value' => '#333333'),
    ),
));
$preflightFirst = $runner->run($preflightRequest);
if (false !== ($preflightFirst['ok'] ?? true)
    || true === ($preflightFirst['meta']['terminal_mutation'] ?? false)
    || 2 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Pre-execution Ability failure was incorrectly terminalized.\n");
    exit(1);
}

AbilityMutationContractAbility::$pre_execution_error = false;
$preflightRetry = $runner->run($preflightRequest);
if (false !== ($preflightRetry['ok'] ?? true)
    || false === strpos((string) ($preflightRetry['error'] ?? ''), 'pending')
    || 2 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "A pre-execution Ability failure reused an uncertain request ID.\n");
    exit(1);
}
$preflightRecovered = $runner->run(\Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1, 'request_id' => 'ability-preflight-recovered-01',
    'action' => 'wordpress.ability.execute', 'dry_run' => false, 'confirm' => true,
    'payload' => array('name' => 'elementor/manage-global-variable', 'input' => array('value' => '#333333')),
)));
if (true !== ($preflightRecovered['ok'] ?? false)
    || true !== ($preflightRecovered['data']['execution_completed'] ?? false)
    || true !== ($preflightRecovered['data']['result_omitted'] ?? false)
    || 3 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "A separately reconciled Ability request did not execute normally.\n");
    exit(1);
}

\Elementor\Modules\Mcp\Abilities\Contract_Native_Ability::$available = false;
$availabilityRequest = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-availability-0005',
    'action' => 'wordpress.ability.execute',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'name' => 'elementor/manage-global-variable',
        'input' => array('value' => '#555555'),
    ),
));
$availabilityFirst = $runner->run($availabilityRequest);
if (false !== ($availabilityFirst['ok'] ?? true)
    || true === ($availabilityFirst['meta']['terminal_mutation'] ?? false)
    || 3 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Elementor availability rejection was incorrectly terminalized.\n");
    exit(1);
}
\Elementor\Modules\Mcp\Abilities\Contract_Native_Ability::$available = true;
$availabilityRetry = $runner->run($availabilityRequest);
if (false !== ($availabilityRetry['ok'] ?? true)
    || false === strpos((string) ($availabilityRetry['error'] ?? ''), 'pending')
    || 3 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Unverified availability failure reused its original request ID.\n");
    exit(1);
}
$availabilityRecovered = $runner->run(\Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1, 'request_id' => 'ability-availability-recovered-01',
    'action' => 'wordpress.ability.execute', 'dry_run' => false, 'confirm' => true,
    'payload' => array('name' => 'elementor/manage-global-variable', 'input' => array('value' => '#555555')),
)));
if (true !== ($availabilityRecovered['ok'] ?? false)
    || true !== ($availabilityRecovered['data']['execution_completed'] ?? false)
    || 4 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Separately reconciled availability request did not execute normally.\n");
    exit(1);
}

AbilityMutationContractAbility::$destructive = true;
AbilityMutationContractAbility::$guard_error = true;
$guardRequest = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-guard-0006',
    'action' => 'wordpress.ability.execute',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'name' => 'elementor/manage-global-variable',
        'input' => array('value' => '#666666'),
    ),
));
$guardFirst = $runner->run($guardRequest);
if (false !== ($guardFirst['ok'] ?? true)
    || true === ($guardFirst['meta']['terminal_mutation'] ?? false)
    || 4 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Elementor pre-execute guard rejection was incorrectly terminalized.\n");
    exit(1);
}
AbilityMutationContractAbility::$guard_error = false;
$guardRetry = $runner->run($guardRequest);
if (false !== ($guardRetry['ok'] ?? true)
    || false === strpos((string) ($guardRetry['error'] ?? ''), 'pending')
    || 4 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Uncertain guarded request was retried without reconciliation.\n");
    exit(1);
}
$guardRecovered = $runner->run(\Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1, 'request_id' => 'ability-guard-recovered-01',
    'action' => 'wordpress.ability.execute', 'dry_run' => false, 'confirm' => true,
    'payload' => array('name' => 'elementor/manage-global-variable', 'input' => array('value' => '#666666')),
)));
if (true !== ($guardRecovered['ok'] ?? false)
    || true !== ($guardRecovered['data']['execution_completed'] ?? false)
    || 5 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Separately reconciled guarded request did not execute normally.\n");
    exit(1);
}
AbilityMutationContractAbility::$destructive = false;

AbilityMutationContractAbility::$status_error = true;
$statusRequest = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-status-error-0007',
    'action' => 'wordpress.ability.execute',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'name' => 'elementor/manage-global-variable',
        'input' => array('value' => '#777777'),
    ),
));
$statusFirst = $runner->run($statusRequest);
if (false !== ($statusFirst['ok'] ?? true)
    || true !== ($statusFirst['meta']['terminal_mutation'] ?? false)
    || 'elementor_provider_status' !== ($statusFirst['meta']['terminal_context']['provider_error_code'] ?? null)
    || 6 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Elementor status=error result was not recorded as a terminal failure.\n");
    exit(1);
}
$statusReplay = $runner->run($statusRequest);
if (false !== ($statusReplay['ok'] ?? true)
    || true !== ($statusReplay['meta']['idempotent_replay'] ?? false)
    || 6 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Retry after Elementor status=error executed the provider again.\n");
    exit(1);
}
AbilityMutationContractAbility::$status_error = false;

AbilityMutationContractAbility::$legacy_hook = true;
AbilityMutationContractAbility::$provider_error = true;
$legacyHookRequest = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-legacy-hook-0005',
    'action' => 'wordpress.ability.execute',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'name' => 'elementor/manage-global-variable',
        'input' => array('value' => '#444444'),
    ),
));
$legacyHookFirst = $runner->run($legacyHookRequest);
if (false !== ($legacyHookFirst['ok'] ?? true)
    || true !== ($legacyHookFirst['meta']['terminal_mutation'] ?? false)
    || 'ability_invalid_output' !== ($legacyHookFirst['meta']['terminal_context']['provider_error_code'] ?? null)
    || 7 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "WordPress 6.9/7.0 two-argument execution hook did not mark a started mutation terminally.\n");
    exit(1);
}
$legacyHookReplay = $runner->run($legacyHookRequest);
if (false !== ($legacyHookReplay['ok'] ?? true)
    || true !== ($legacyHookReplay['meta']['idempotent_replay'] ?? false)
    || 7 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Legacy-hook retry executed the provider twice.\n");
    exit(1);
}
AbilityMutationContractAbility::$legacy_hook = false;
AbilityMutationContractAbility::$provider_error = false;

$batchRequest = \Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version' => 1,
    'request_id' => 'ability-batch-0003',
    'action' => 'connector.batch',
    'dry_run' => false,
    'confirm' => true,
    'payload' => array(
        'operations' => array(
            array(
                'action' => 'wordpress.ability.execute',
                'payload' => array(
                    'name' => 'elementor/manage-global-variable',
                    'input' => array('value' => '#222222'),
                ),
            ),
        ),
    ),
));
$batchResult = $runner->run($batchRequest);
if (false !== ($batchResult['ok'] ?? true)
    || false === strpos((string) ($batchResult['error'] ?? ''), 'not allowed inside connector.batch')
    || 7 !== AbilityMutationContractAbility::$executions) {
    fwrite(STDERR, "Delegated Ability mutation was not blocked from connector.batch.\n");
    exit(1);
}

if (empty($GLOBALS['connector_guard_filter_arities']) ||
    array_unique($GLOBALS['connector_guard_filter_arities']) !== array(1)) {
    throw new \RuntimeException('Elementor MCP guard filter must register exactly one accepted argument.');
}

echo "abilities mutation idempotency contract OK\n";
