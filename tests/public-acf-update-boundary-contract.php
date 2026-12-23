<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/wordpress-escape-fixture.php';

define('ABSPATH', __DIR__ . '/');

class WP_Post
{
    public int $ID;
    public string $post_type = 'portfolio';
    public string $post_status = 'publish';
    public string $post_password = '';
    public int $post_parent = 0;

    public function __construct(int $id, string $status = 'publish', string $type = 'portfolio')
    {
        $this->ID = $id;
        $this->post_status = $status;
        $this->post_type = $type;
    }
}

function get_post($id)
{
    $id = (int) $id;
    if (98 === $id) return new WP_Post($id, 'inherit', 'attachment');
    if (99 === $id) return new WP_Post($id, 'draft');
    if ($id <= 0) return null;
    return new WP_Post($id);
}
function get_post_type_object($type)
{
    return (object) array('public' => true);
}
function current_user_can($capability, ...$args): bool
{
    return 'edit_post' === (string) $capability || 'manage_options' === (string) $capability;
}
function acf_get_field_groups($args = array()): array
{
    return array(array('key' => 'group_portfolio', 'ID' => 555));
}
function acf_get_field($key)
{
    $fields = array(
        'field_portfolio_stat_1_value' => array('key' => 'field_portfolio_stat_1_value', 'name' => 'portfolio_stat_1_value', 'type' => 'text', 'parent' => 555),
        'field_portfolio_stat_1_label' => array('key' => 'field_portfolio_stat_1_label', 'name' => 'portfolio_stat_1_label', 'type' => 'text', 'parent' => 555),
        'field_portfolio_textarea' => array('key' => 'field_portfolio_textarea', 'name' => 'portfolio_textarea', 'type' => 'textarea', 'parent' => 555),
        'field_portfolio_wysiwyg' => array('key' => 'field_portfolio_wysiwyg', 'name' => 'portfolio_wysiwyg', 'type' => 'wysiwyg', 'parent' => 555),
        'field_portfolio_nontext' => array('key' => 'field_portfolio_nontext', 'name' => 'portfolio_nontext', 'type' => 'image', 'parent' => 555),
        'field_portfolio_wrongparent' => array('key' => 'field_portfolio_wrongparent', 'name' => 'portfolio_wrongparent', 'type' => 'text', 'parent' => 999),
        'field_portfolio_secretname' => array('key' => 'field_portfolio_secretname', 'name' => 'api_key', 'type' => 'text', 'parent' => 555),
    );
    return $fields[(string) $key] ?? null;
}
function get_field($key, $postId, $format = false)
{
    return $GLOBALS['native_acf_guard_values'][(string) $key] ?? 'old-value';
}
function get_fields($postId = false, $format = true): array
{
    return $GLOBALS['native_acf_guard_values'] ?? array();
}
function update_field($key, $value, $postId): bool
{
    if (isset($GLOBALS['native_acf_guard_values'])) {
        ++$GLOBALS['native_acf_guard_writes'];
        if (empty($GLOBALS['native_acf_guard_ignore_write'])) {
            $GLOBALS['native_acf_guard_values'][(string) $key] = $value;
        }
    }
    return true;
}
function update_option($key, $value, $autoload = null): bool { return true; }
function get_option($key, $default = false) { return $default; }
function delete_option($key): bool { return true; }
function add_option($key, $value, $deprecated = '', $autoload = true): bool { return true; }
function wp_json_encode($value): string { return json_encode($value); }
function wp_cache_delete($key, $group = ''): bool { return true; }

require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/Json.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Security/Policy.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-request.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-result.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/SnapshotStore.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/ProcessedStore.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-registry.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/Runner.php';

use Webactueel\WordPressConnector\Runtime\ProcessedStore;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\Runner;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;
use Webactueel\WordPressConnector\Security\Policy;
use Webactueel\WordPressConnector\Support\Fingerprint;

Policy::setPublicRepositoryContext(true);
$registry = new Registry();
$registry->register('acf.update', static function (array $payload, array $context): array {
    $before = array();
    foreach ((array) ($payload['fields'] ?? array()) as $key => $value) {
        $before[(string) $key] = 'old-value';
    }
    return array(
        'target' => $payload['post_id'] ?? $payload['target'] ?? null,
        'before' => $before,
        'after' => $payload['fields'] ?? array(),
        '_current_fingerprint' => Fingerprint::make($before),
    );
}, array('mutation' => true, 'privileged' => true, 'description' => 'test ACF update'));
$runner = new Runner($registry, new SnapshotStore(), new ProcessedStore());

$descriptor = $registry->descriptor('acf.update');
try {
    Policy::assertActionAllowed($descriptor, true, false);
    fwrite(STDERR, "Raw privileged acf.update unexpectedly passed public policy.\n");
    exit(1);
} catch (RuntimeException $expected) {
    if (false === strpos($expected->getMessage(), 'public-repository mode')) {
        fwrite(STDERR, "Unexpected raw policy failure: {$expected->getMessage()}\n");
        exit(1);
    }
}

$base = array(
    'version' => 1,
    'request_id' => 'public-acf-boundary-0001',
    'action' => 'acf.update',
    'dry_run' => true,
    'confirm' => false,
    'payload' => array(
        'post_id' => 4470,
        'fields' => array(
            'field_portfolio_stat_1_value' => '+18%',
            'field_portfolio_stat_1_label' => 'Adviesaanvragen',
        ),
    ),
);
$result = $runner->run(Request::fromArray($base));
if (empty($result['ok']) || ($result['action'] ?? '') !== 'acf.update') {
    fwrite(STDERR, 'Bounded public ACF update dry-run was rejected: ' . (string) ($result['error'] ?? 'unknown') . "\n");
    exit(1);
}

foreach (array(
    'field_portfolio_textarea' => "Plain multiline editorial text.\nSecond line.",
    'field_portfolio_wysiwyg' => 'Plain editorial WYSIWYG text without markup.',
) as $fieldKey => $value) {
    $editorial = $base;
    $editorial['request_id'] = 'public-acf-editorial-' . substr(md5($fieldKey), 0, 12);
    $editorial['payload']['fields'] = array($fieldKey => $value);
    $editorialResult = $runner->run(Request::fromArray($editorial));
    if (empty($editorialResult['ok'])) {
        fwrite(STDERR, 'Allowed public editorial ACF field was rejected: ' . $fieldKey . "\n");
        exit(1);
    }
}

$cases = array();
$case = $base; $case['request_id'] = 'public-acf-boundary-1001'; $case['payload']['fields'] = array('portfolio_stat_1_value' => '+18%'); $cases['field name instead of key'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1002'; $case['payload']['fields'] = array('field_portfolio_nontext' => 'text'); $cases['non-text field'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1010'; $case['payload']['fields'] = array('field_portfolio_wysiwyg' => '<strong>markup</strong>'); $cases['WYSIWYG markup'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1003'; $case['payload']['fields'] = array('field_portfolio_wrongparent' => 'text'); $cases['field outside target group'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1004'; $case['payload']['post_id'] = 99; $cases['non-public post'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1005'; $case['payload']['fields'] = array('field_portfolio_stat_1_value' => array('not' => 'text')); $cases['non-string value'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1006'; $case['payload'] = array('target' => 'options', 'fields' => array('field_portfolio_stat_1_value' => '+18%')); $cases['options target'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1007'; $case['payload']['fields'] = array('field_portfolio_secretname' => 'value'); $cases['secret-like field name'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1008'; $case['payload']['unexpected'] = true; $cases['unknown payload key'] = $case;
$case = $base; $case['request_id'] = 'public-acf-boundary-1009'; $case['payload']['post_id'] = 98; $cases['unpublished attachment target'] = $case;

$expectedDiagnostics = array(
    'non-text field' => 'Public ACF field is missing or is not an allowed textual field: field_portfolio_nontext',
    'WYSIWYG markup' => 'Public multiline ACF values must be plain text without HTML markup: field_portfolio_wysiwyg',
    'field outside target group' => 'Public ACF field does not belong to a field group for the target post: field_portfolio_wrongparent',
);
foreach ($cases as $label => $request) {
    $result = $runner->run(Request::fromArray($request));
    if (isset($expectedDiagnostics[$label]) && ($result['error'] ?? null) !== $expectedDiagnostics[$label]) {
        throw new RuntimeException('Incorrect bounded ACF rejection diagnostic: ' . $label);
    }
    if (! empty($result['ok'])) {
        fwrite(STDERR, "Forbidden public ACF boundary case passed: {$label}\n");
        exit(1);
    }
}

$source = (string) file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/Runner.php');
$snapshotSource = (string) file_get_contents(dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/SnapshotStore.php');
foreach (array('assert_public_acf_update_payload', 'assert_public_rollback_record', 'publicRepositoryContext') as $needle) {
    if (false === strpos($source, $needle)) {
        fwrite(STDERR, "Runner is missing guarded public ACF/rollback boundary token: {$needle}\n");
        exit(1);
    }
}
foreach (array('source_action', 'public_repository_mode', 'getRecord') as $needle) {
    if (false === strpos($snapshotSource, $needle)) {
        fwrite(STDERR, "SnapshotStore is missing rollback provenance token: {$needle}\n");
        exit(1);
    }
}

// Also exercise the actual native ACF adapter, independent of the public
// transport double above. All mutations here are isolated fixture values.
Policy::setPublicRepositoryContext(false);
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/Input.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Adapters/class-acfadapter.php';
$nativeAcf = new \Webactueel\WordPressConnector\Adapters\AcfAdapter();
$key = 'field_portfolio_stat_1_value';
$GLOBALS['native_acf_guard_values'] = array($key => 'Original');
$GLOBALS['native_acf_guard_writes'] = 0;
$nativePayload = array('post_id' => 4470, 'fields' => array($key => 'Proposed'));
$nativePreview = $nativeAcf->update($nativePayload, array('dry_run' => true));
$GLOBALS['native_acf_guard_values'][$key] = 'Concurrent';
try {
    $nativeAcf->update($nativePayload, array('dry_run' => false, 'expected_prewrite_fingerprint' => $nativePreview['_current_fingerprint']));
    throw new LogicException('Native ACF accepted a stale guarded request.');
} catch (RuntimeException $error) {
    if ('Native target changed after the confirmed state check.' !== $error->getMessage()) { throw $error; }
}
if (0 !== $GLOBALS['native_acf_guard_writes'] || 'Concurrent' !== $GLOBALS['native_acf_guard_values'][$key]) {
    throw new RuntimeException('A stale ACF request reached update_field().');
}
$nativePreview = $nativeAcf->update($nativePayload, array('dry_run' => true));
$nativeResult = $nativeAcf->update($nativePayload, array('dry_run' => false, 'expected_prewrite_fingerprint' => $nativePreview['_current_fingerprint']));
if (true !== ($nativeResult['readback_verified'] ?? null) || isset($nativePreview['readback_verified']) ||
    ($nativeResult['fingerprint'] ?? null) !== $nativeAcf->get(array('post_id'=>4470,'fields'=>array($key)))['fingerprint'] ||
    1 !== $GLOBALS['native_acf_guard_writes'] || 'Proposed' !== $nativeResult['after'][$key] ||
    'Concurrent' !== $nativeResult['_rollback']['payload']['fields'][$key]) {
    throw new RuntimeException('Native ACF guarded write, readback or rollback changed.');
}
// A silently ignored provider write now fails closed: recovery must be verified and no success receipt is returned.
$GLOBALS['native_acf_guard_ignore_write'] = true;
$ignored_write_rejected = false;
try {
    $nativeAcf->update(array('post_id'=>4470, 'fields'=>array($key=>'Not persisted')), array('dry_run'=>false));
} catch (RuntimeException $error) {
    $ignored_write_rejected = 'ACF update failed; original fields restored and independently verified.' === $error->getMessage();
}
unset($GLOBALS['native_acf_guard_ignore_write']);
if ( ! $ignored_write_rejected
    || 'Proposed' !== $GLOBALS['native_acf_guard_values'][$key]
    || 'Proposed' !== $nativeAcf->get(array('post_id'=>4470,'fields'=>array($key)))['fields'][$key]) {
    throw new RuntimeException('Ignored ACF write was not rejected with verified restoration.');
}
echo "Public ACF update boundary, native prewrite guard and actual readback receipt contract OK.\n";
