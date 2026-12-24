<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/wordpress-escape-fixture.php';

if (! defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

// Model real WordPress option semantics: update_option() returns false when
// the stored value is identical, even though persistence succeeded.
$GLOBALS['failure_audit_options'] = array();
$GLOBALS['failure_audit_tamper']  = false;
function add_option($name, $value, $deprecated = '', $autoload = 'yes'): bool
{
    if (array_key_exists($name, $GLOBALS['failure_audit_options'])) {
        return false;
    }
    $GLOBALS['failure_audit_options'][ $name ] = $value;
    return true;
}
function get_option($name, $default = false)
{
    if ($GLOBALS['failure_audit_tamper'] && is_string($name) && 0 === strpos($name, 'wpconnector_event_')) {
        return array('tampered' => true);
    }
    return $GLOBALS['failure_audit_options'][ $name ] ?? $default;
}
function update_option($name, $value, $autoload = null): bool
{
    if (! array_key_exists($name, $GLOBALS['failure_audit_options'])) {
        $GLOBALS['failure_audit_options'][ $name ] = $value;
        return true;
    }
    if ($GLOBALS['failure_audit_options'][ $name ] === $value) {
        return false;
    }
    $GLOBALS['failure_audit_options'][ $name ] = $value;
    return true;
}
function wp_cache_delete($key, $group = ''): bool
{
    return true;
}
function get_current_blog_id(): int
{
    return 42;
}
function get_current_user_id(): int
{
    return 77;
}
function wp_json_encode($value, int $flags = 0)
{
    return json_encode($value, $flags | JSON_THROW_ON_ERROR);
}

$root = dirname(__DIR__) . '/plugin/wordpressconnector/includes/';
foreach (array(
    'Support/Json.php',
    'Support/class-fingerprint.php',
    'Support/Input.php',
    'Security/Policy.php',
    'Runtime/class-registry.php',
    'Runtime/class-diagnostics.php',
    'Runtime/SnapshotStore.php',
    'Runtime/ProcessedStore.php',
    'Runtime/Runner.php',
) as $path) {
    require_once $root . $path;
}

use Webactueel\WordPressConnector\Runtime\ProcessedStore;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Runner;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;
use Webactueel\WordPressConnector\Security\Policy;

Policy::setPublicRepositoryContext(false);
$registry = new Registry();
$registry->register('test.fail', static function (): array {
    throw new RuntimeException('Simulated provider failure');
});
$runner = new Runner($registry, new SnapshotStore(), new ProcessedStore());
$context = array(
    'management_execution' => true,
    'request_id'           => 'failure-audit-0001',
    'dry_run'              => false,
    'confirm'              => true,
);
$operations = array('operations' => array(
    array('action' => 'test.fail', 'payload' => array()),
));

// The failing action starts execution and changes nothing, so the failure
// audit event is byte-identical to the reserved event: update_option()
// returns false under real WordPress semantics. The Runner must verify the
// persisted record by reading it back and surface the original failure.
$message = null;
try {
    $runner->batch($operations, $context);
} catch (RuntimeException $error) {
    $message = $error->getMessage();
}
if (null === $message || false === strpos($message, 'Batch failed at operation 0: Simulated provider failure')
    || false !== strpos($message, 'could not be persisted')) {
    throw new RuntimeException('An unchanged failure audit record masked the original failure reason.');
}
$auditKey = 'wpconnector_event_' . hash('sha256', 'failure-audit-0001:0');
$event    = $GLOBALS['failure_audit_options'][ $auditKey ] ?? null;
if (! is_array($event) || 'unknown' !== $event['result'] || 'none' !== $event['recovery']
    || 'test.fail' !== $event['action']) {
    throw new RuntimeException('The failure audit record was not persisted exactly as reserved.');
}

// A genuinely unverifiable audit record must still fail loudly, with its own
// distinct diagnostic rather than the original action error.
$GLOBALS['failure_audit_tamper'] = true;
$message = null;
try {
    $runner->batch($operations, array_merge($context, array('request_id' => 'failure-audit-0002')));
} catch (RuntimeException $error) {
    $message = $error->getMessage();
}
if (null === $message || false === strpos($message, 'Management batch audit readback failed')) {
    throw new RuntimeException('An unverifiable failure audit record did not surface its own diagnostic.');
}

echo "Management failure audit readback and original-reason coverage passed\n";
