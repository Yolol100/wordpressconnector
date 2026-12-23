<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

class WP_Post
{
    public int $ID;
    public string $post_type = 'page';
    public string $post_status = 'publish';
    public string $post_password = '';

    public function __construct(int $id)
    {
        $this->ID = $id;
    }
}

$GLOBALS['acf_test_groups'] = array(
    'group_existing123' => array(
        'ID' => 500,
        'key' => 'group_existing123',
        'title' => 'Existing',
        'active' => true,
        'location' => array(array(array('param' => 'post_type', 'operator' => '==', 'value' => 'page'))),
    ),
);
$GLOBALS['acf_test_fields'] = array();
$GLOBALS['acf_test_values'] = array();
$GLOBALS['acf_test_next_id'] = 1000;
$GLOBALS['acf_test_fail_key'] = '';
$GLOBALS['acf_value_calls'] = array();

function get_post($id)
{
    return (int) $id > 0 ? new WP_Post((int) $id) : null;
}
function get_post_type_object($type)
{
    return (object) array('public' => true);
}
function current_user_can($capability, ...$args): bool
{
    return true;
}
function get_fields($target, $format = false): array
{
    $GLOBALS['acf_value_calls'][] = array('get_fields', $target);
    return array();
}
function update_field($key, $value, $target): bool
{
    $GLOBALS['acf_value_calls'][] = array('update_field', $target);
    if (! empty($GLOBALS['acf_test_update_failure'])) {
        return false;
    }
    $targetKey = (string) $target;
    if (! isset($GLOBALS['acf_test_values'][$targetKey])) {
        $GLOBALS['acf_test_values'][$targetKey] = array();
    }
    $GLOBALS['acf_test_values'][$targetKey][(string) $key] = $value;
    return true;
}
function delete_field($key, $target): bool
{
    $GLOBALS['acf_value_calls'][] = array('delete_field', $target);
    $targetKey = (string) $target;
    unset($GLOBALS['acf_test_values'][$targetKey][(string) $key]);
    if (isset($GLOBALS['acf_test_values'][$targetKey]) && array() === $GLOBALS['acf_test_values'][$targetKey]) {
        unset($GLOBALS['acf_test_values'][$targetKey]);
    }
    return true;
}
function esc_html($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
}
function get_field($key, $target, $format = false)
{
    $GLOBALS['acf_value_calls'][] = array('get_field', $target);
    $targetKey = (string) $target;
    return $GLOBALS['acf_test_values'][$targetKey][(string) $key] ?? null;
}
function wp_json_encode($value): string
{
    return json_encode($value);
}

function acf_get_field_type($type)
{
    return in_array((string) $type, array('text','textarea','number','email','url','image','relationship','group','repeater'), true)
        ? (object) array('name' => (string) $type)
        : false;
}
function acf_get_location_rule_types(): array
{
    return array('Post' => array('post_type' => 'Post Type'));
}
function acf_get_location_rule_operators($rule): array
{
    return array('==' => 'is equal to', '!=' => 'is not equal to');
}
function acf_get_field_group($key)
{
    return $GLOBALS['acf_test_groups'][(string) $key] ?? null;
}
function acf_get_field_groups($args = array()): array
{
    return array_values($GLOBALS['acf_test_groups']);
}
function acf_get_field($key)
{
    $key = (string) $key;
    if (isset($GLOBALS['acf_test_fields'][$key])) {
        return $GLOBALS['acf_test_fields'][$key];
    }
    foreach ($GLOBALS['acf_test_fields'] as $field) {
        if ((string) ($field['ID'] ?? '') === $key || (string) ($field['name'] ?? '') === $key) {
            return $field;
        }
    }
    return null;
}
function acf_get_fields($parent)
{
    $parentId = is_array($parent) ? (int) ($parent['ID'] ?? 0) : (int) $parent;
    if (array_key_exists($parentId, $GLOBALS['acf_test_provider_fields'] ?? array())) {
        return $GLOBALS['acf_test_provider_fields'][$parentId];
    }
    $fields = array();
    foreach ($GLOBALS['acf_test_fields'] as $field) {
        if ((int) ($field['parent'] ?? 0) === $parentId) {
            $fields[] = $field;
        }
    }
    usort($fields, static function (array $a, array $b): int {
        return ((int) ($a['menu_order'] ?? 0)) <=> ((int) ($b['menu_order'] ?? 0));
    });
    return $fields;
}
function acf_update_field($field)
{
    if (! is_array($field) || empty($field['key'])) {
        return false;
    }
    if ((string) $field['key'] === (string) ($GLOBALS['acf_test_fail_key'] ?? '')) {
        return false;
    }
    if (empty($field['ID'])) {
        $field['ID'] = ++$GLOBALS['acf_test_next_id'];
    }
    if (! isset($field['menu_order'])) {
        $field['menu_order'] = 0;
    }
    $GLOBALS['acf_test_fields'][(string) $field['key']] = $field;
    return $field;
}
function acf_delete_field($id = 0): bool
{
    foreach ($GLOBALS['acf_test_fields'] as $key => $field) {
        if ((int) ($field['ID'] ?? 0) === (int) $id || (string) $key === (string) $id) {
            unset($GLOBALS['acf_test_fields'][$key]);
            return true;
        }
    }
    return false;
}
function acf_import_field_group($group)
{
    if (! is_array($group) || empty($group['key']) || isset($GLOBALS['acf_test_groups'][(string) $group['key']])) {
        return array();
    }
    $fields = isset($group['fields']) && is_array($group['fields']) ? array_values($group['fields']) : array();
    unset($group['fields']);
    $group['ID'] = ++$GLOBALS['acf_test_next_id'];
    if (! isset($group['active'])) {
        $group['active'] = true;
    }
    $GLOBALS['acf_test_groups'][(string) $group['key']] = $group;

    $saveTree = static function (array $definitions, int $parentId) use (&$saveTree): void {
        foreach (array_values($definitions) as $index => $definition) {
            $children = isset($definition['sub_fields']) && is_array($definition['sub_fields'])
                ? array_values($definition['sub_fields'])
                : array();
            unset($definition['sub_fields']);
            $definition['parent'] = $parentId;
            $definition['menu_order'] = $index;
            $saved = acf_update_field($definition);
            if ($children) {
                $saveTree($children, (int) $saved['ID']);
            }
        }
    };
    $saveTree($fields, (int) $group['ID']);
    return $group;
}
function acf_delete_field_group($id = 0): bool
{
    $key = '';
    foreach ($GLOBALS['acf_test_groups'] as $candidateKey => $group) {
        if ((string) $candidateKey === (string) $id || (int) ($group['ID'] ?? 0) === (int) $id) {
            $key = (string) $candidateKey;
            break;
        }
    }
    if ('' === $key) {
        return false;
    }
    $deleteTree = static function (int $parentId) use (&$deleteTree): void {
        foreach (acf_get_fields(array('ID' => $parentId)) as $field) {
            $deleteTree((int) $field['ID']);
            acf_delete_field((int) $field['ID']);
        }
    };
    $deleteTree((int) $GLOBALS['acf_test_groups'][$key]['ID']);
    unset($GLOBALS['acf_test_groups'][$key]);
    return true;
}

require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/Json.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/Input.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Security/Policy.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-registry.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Adapters/class-acfadapter.php';

use Webactueel\WordPressConnector\Adapters\AcfAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Security\Policy;

Policy::setPublicRepositoryContext(false);
$adapter = new AcfAdapter();
$registry = new Registry();
$adapter->register($registry);

$nested = array(
    array(
        'key' => 'field_heroimage123',
        'name' => 'hero_image',
        'label' => 'Hero image',
        'type' => 'image',
        'return_format' => 'id',
        'preview_size' => 'medium',
    ),
    array(
        'key' => 'field_details123',
        'name' => 'details',
        'label' => 'Details',
        'type' => 'group',
        'layout' => 'block',
        'sub_fields' => array(
            array(
                'key' => 'field_details_title123',
                'name' => 'title',
                'label' => 'Title',
                'type' => 'text',
            ),
            array(
                'key' => 'field_details_related123',
                'name' => 'related',
                'label' => 'Related',
                'type' => 'relationship',
                'post_type' => array('page'),
                'return_format' => 'id',
            ),
        ),
    ),
    array(
        'key' => 'field_items123',
        'name' => 'items',
        'label' => 'Items',
        'type' => 'repeater',
        'layout' => 'row',
        'min' => 0,
        'max' => 8,
        'collapsed' => 'field_item_title123',
        'sub_fields' => array(
            array(
                'key' => 'field_item_title123',
                'name' => 'item_title',
                'label' => 'Item title',
                'type' => 'text',
            ),
            array(
                'key' => 'field_item_image123',
                'name' => 'item_image',
                'label' => 'Item image',
                'type' => 'image',
            ),
        ),
    ),
);

$ensurePayload = array(
    'post_id' => 4470,
    'group_key' => 'group_existing123',
    'fields' => $nested,
);
$preview = $adapter->ensureFields($ensurePayload, array('dry_run' => true));
if (($preview['would_create'] ?? array()) !== array('field_heroimage123', 'field_details123', 'field_items123') || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($preview['_current_fingerprint'] ?? ''))) {
    fwrite(STDERR, "Complex ACF ensure dry-run failed.\n");
    exit(1);
}
$created = $adapter->ensureFields($ensurePayload, array('dry_run' => false));
if (($created['created'] ?? array()) !== array('field_heroimage123', 'field_details123', 'field_items123')) {
    fwrite(STDERR, "Complex ACF ensure create set mismatch.\n");
    exit(1);
}
if (! isset($created['after']['field_items123']['sub_fields'][1]['key'])
    || 'field_item_image123' !== $created['after']['field_items123']['sub_fields'][1]['key']) {
    fwrite(STDERR, "Complex ACF nested readback failed.\n");
    exit(1);
}
$repeatPreview = $adapter->ensureFields($ensurePayload, array('dry_run' => true));
if (! empty($repeatPreview['would_create'])) {
    fwrite(STDERR, "Complex ACF ensure is not idempotent for matching fields.\n");
    exit(1);
}
$removed = $adapter->removeFields($ensurePayload, array('dry_run' => false));
if (($removed['removed'] ?? array()) !== array('field_heroimage123', 'field_details123', 'field_items123')
    || is_array(acf_get_field('field_item_image123'))) {
    fwrite(STDERR, "Complex ACF recursive removal failed.\n");
    exit(1);
}

$failurePayload = array(
    'post_id' => 4470,
    'group_key' => 'group_existing123',
    'fields' => array(
        array(
            'key' => 'field_failure_parent123',
            'name' => 'failure_parent',
            'label' => 'Failure parent',
            'type' => 'group',
            'sub_fields' => array(
                array(
                    'key' => 'field_failure_child123',
                    'name' => 'failure_child',
                    'label' => 'Failure child',
                    'type' => 'text',
                ),
                array(
                    'key' => 'field_failure_trigger123',
                    'name' => 'failure_trigger',
                    'label' => 'Failure trigger',
                    'type' => 'text',
                ),
            ),
        ),
    ),
);
$GLOBALS['acf_test_fail_key'] = 'field_failure_trigger123';
$failedAsExpected = false;
try {
    $adapter->ensureFields($failurePayload, array('dry_run' => false));
} catch (RuntimeException $error) {
    $failedAsExpected = true;
}
$GLOBALS['acf_test_fail_key'] = '';
if (! $failedAsExpected) {
    fwrite(STDERR, "Complex ACF injected partial-create failure did not fail.\n");
    exit(1);
}
foreach (array('field_failure_parent123', 'field_failure_child123', 'field_failure_trigger123') as $key) {
    if (is_array(acf_get_field($key))) {
        fwrite(STDERR, "Complex ACF partial-create compensation left residue: {$key}\n");
        exit(1);
    }
}

$groupPayload = array(
    'group' => array(
        'key' => 'group_landing123',
        'title' => 'Landing page fields',
        'location' => array(array(array('param' => 'post_type', 'operator' => '==', 'value' => 'page'))),
        'show_in_rest' => true,
    ),
    'fields' => array(
        array(
            'key' => 'field_landing_title123',
            'name' => 'landing_title',
            'label' => 'Landing title',
            'type' => 'text',
        ),
        array(
            'key' => 'field_landing_gallery123',
            'name' => 'landing_items',
            'label' => 'Landing items',
            'type' => 'repeater',
            'sub_fields' => array(
                array(
                    'key' => 'field_landing_image123',
                    'name' => 'landing_image',
                    'label' => 'Image',
                    'type' => 'image',
                    'return_format' => 'array',
                ),
            ),
        ),
    ),
);
$groupPreview = $adapter->createFieldGroup($groupPayload, array('dry_run' => true));
if (empty($groupPreview['would_create']) || ! preg_match('/^[a-f0-9]{64}$/D', (string) ($groupPreview['_current_fingerprint'] ?? ''))
    || 'acf.schema.delete_field_group' !== ($groupPreview['_rollback']['action'] ?? '')) {
    fwrite(STDERR, "Complex ACF field-group dry-run or recovery preview failed.\n");
    exit(1);
}
$groupCreated = $adapter->createFieldGroup($groupPayload, array('dry_run' => false));
if (empty($groupCreated['created']) || true !== ($groupCreated['readback_verified'] ?? false)
    || ! is_array(acf_get_field_group('group_landing123'))) {
    fwrite(STDERR, "Complex ACF field-group creation failed.\n");
    exit(1);
}
$rollback = $groupCreated['_rollback']['payload'] ?? array();
if (! is_string($rollback['expected_after_fingerprint'] ?? null)
    || ! is_string($rollback['expected_restored_fingerprint'] ?? null)) {
    fwrite(STDERR, "ACF field-group create rollback is not fingerprint-bound.\n");
    exit(1);
}
$groupDeleted = $adapter->deleteFieldGroup($rollback, array('dry_run' => false, 'rollback_mode' => true));
if (empty($groupDeleted['restored']) || true !== ($groupDeleted['readback_verified'] ?? false)
    || is_array(acf_get_field_group('group_landing123'))) {
    fwrite(STDERR, "Complex ACF field-group rollback deletion failed.\n");
    exit(1);
}

$groupCreatedAgain = $adapter->createFieldGroup($groupPayload, array('dry_run' => false));
$deletePayload = array(
    'group_key'       => 'group_landing123',
    'expected_schema' => $groupPayload,
);
$deletePreview = $adapter->deleteFieldGroup($deletePayload, array('dry_run' => true));
if (! is_array($deletePreview['_rollback']['payload']['group'] ?? null)
    || ! is_array($deletePreview['_rollback']['payload']['fields'] ?? null)
    || ! is_string($deletePreview['_rollback']['payload']['expected_after_fingerprint'] ?? null)
    || ! is_string($deletePreview['_rollback']['payload']['expected_restored_fingerprint'] ?? null)) {
    fwrite(STDERR, "ACF field-group delete dry-run lacks its fingerprint-bound restore snapshot.\n");
    exit(1);
}
$directDeleted = $adapter->deleteFieldGroup($deletePayload, array('dry_run' => false));
if (empty($directDeleted['deleted']) || true !== ($directDeleted['readback_verified'] ?? false)
    || ! is_array($directDeleted['_rollback'] ?? null)) {
    fwrite(STDERR, "Direct ACF field-group deletion failed its readback contract.\n");
    exit(1);
}
$groupRestored = $adapter->createFieldGroup($directDeleted['_rollback']['payload'], array('dry_run' => false, 'rollback_mode' => true));
if (empty($groupRestored['restored']) || true !== ($groupRestored['readback_verified'] ?? false)
    || ! is_array(acf_get_field_group('group_landing123'))) {
    fwrite(STDERR, "ACF field-group delete rollback did not recreate and verify the original schema.\n");
    exit(1);
}
$cleanupRollback = $groupCreatedAgain['_rollback']['payload'];
$cleanupRollback['expected_after_fingerprint'] = $groupRestored['fingerprint'];
$finalDelete = $adapter->deleteFieldGroup($cleanupRollback, array('dry_run' => false, 'rollback_mode' => true));
if (empty($finalDelete['restored']) || is_array(acf_get_field_group('group_landing123'))) {
    fwrite(STDERR, "ACF field-group fixture cleanup failed.\n");
    exit(1);
}

// Invalid schema input must be rejected without reflecting caller-controlled
// names, coercing arrays to strings, or changing persistent ACF state.
$opaque = 'qa_opaque_diagnostic_marker_4e62';
$baseField = array('key' => 'field_test_safe123', 'name' => 'safe_name', 'label' => 'Safe label', 'type' => 'text');
$schemaPayload = array('post_id' => 4470, 'group_key' => 'group_existing123', 'fields' => array($baseField));
$cases = array();
foreach (array('ensureFields', 'removeFields') as $operation) {
    $bad = $schemaPayload;
    $bad[$opaque] = true;
    $cases[] = array($operation, $bad, 'Unknown ACF');
}
foreach (array('createFieldGroup', 'deleteFieldGroup') as $operation) {
    $bad = $operation === 'createFieldGroup' ? $groupPayload : $rollback;
    $bad[$opaque] = true;
    $cases[] = array($operation, $bad, 'Unknown ACF');
}
foreach (array('ensureTextFields', 'ensureFields') as $operation) {
    $valid = $schemaPayload;
    if ('ensureTextFields' === $operation) {
        unset($valid['fields'][0]['type']);
    }
    foreach (array('key' => 'Invalid ACF field key', 'name' => 'Invalid ACF field name') as $field => $message) {
        foreach (array('<' . $opaque . '>', array($opaque)) as $input) {
            $bad = $valid;
            $bad['fields'][0][$field] = $input;
            $cases[] = array($operation, $bad, $message);
        }
    }
    $bad = $valid;
    $bad['fields'][0]['label'] = array($opaque);
    $cases[] = array($operation, $bad, 'Invalid ACF field label');
    $bad = $valid;
    $bad['fields'][0][$opaque] = true;
    $cases[] = array($operation, $bad, 'Unknown ACF');
    $bad = $valid;
    $bad['fields'] = array($opaque => 'invalid');
    $cases[] = array($operation, $bad, 'ACF schema field at index 0');
}
foreach (array($opaque, array($opaque)) as $input) {
    $bad = $schemaPayload;
    $bad['fields'][0]['type'] = $input;
    $cases[] = array('ensureFields', $bad, 'Unsupported ACF complex schema field type');
    $bad = $groupPayload;
    $bad['group']['key'] = $input;
    $cases[] = array('createFieldGroup', $bad, 'Invalid ACF field-group key');
    $bad = $groupPayload;
    $bad['group']['hide_on_screen'] = array($input);
    $cases[] = array('createFieldGroup', $bad, 'Invalid ACF hide_on_screen item');
    foreach (array('param' => 'Unsupported ACF location parameter', 'operator' => 'Unsupported ACF location operator') as $field => $message) {
        $bad = $groupPayload;
        $bad['group']['location'][0][0][$field] = $input;
        $cases[] = array('createFieldGroup', $bad, $message);
    }
}
$bad = $groupPayload;
$bad['group']['location'][0][0]['value'] = array($opaque);
$cases[] = array('createFieldGroup', $bad, 'Invalid ACF location value at group 0, rule 0');
$bad = $groupPayload;
$bad['group']['location'][0][0][$opaque] = true;
$cases[] = array('createFieldGroup', $bad, 'Unknown ACF location rule property');
$bad = $groupPayload;
$bad['group']['location'] = array($opaque => array());
$cases[] = array('createFieldGroup', $bad, 'ACF location group at index 0');
$bad = $groupPayload;
$bad['group'][$opaque] = true;
$cases[] = array('createFieldGroup', $bad, 'Unknown ACF field-group property');
$bad = $schemaPayload;
$bad['fields'][0]['wrapper'] = array($opaque => 'unknown');
$cases[] = array('ensureFields', $bad, 'Unknown ACF wrapper property');
$bad = $schemaPayload;
$bad['fields'][0]['conditional_logic'] = array(array(array('field' => 'field_test_safe123', 'operator' => '==', 'value' => 'yes', $opaque => true)));
$cases[] = array('ensureFields', $bad, 'Unknown ACF conditional_logic property');

$beforeInvalid = array($GLOBALS['acf_test_groups'], $GLOBALS['acf_test_fields'], $GLOBALS['acf_test_next_id']);
set_error_handler(static function (int $severity, string $message): bool {
    throw new ErrorException($message, 0, $severity);
});
try {
    foreach ($cases as $case) {
        list($operation, $payload, $expected) = $case;
        $rejected = false;
        try {
            $adapter->$operation($payload, array('dry_run' => false));
        } catch (RuntimeException $error) {
            if (false === strpos($error->getMessage(), $expected) || false !== strpos($error->getMessage(), $opaque)) {
                throw new LogicException('Unexpected or reflected ACF diagnostic for ' . $operation . ': ' . $expected);
            }
            $rejected = true;
        }
        if (!$rejected || $beforeInvalid !== array($GLOBALS['acf_test_groups'], $GLOBALS['acf_test_fields'], $GLOBALS['acf_test_next_id'])) {
            throw new LogicException('Invalid ACF request changed state: ' . $operation . ' / ' . $expected);
        }
    }
} finally {
    restore_error_handler();
}
echo "ACF malformed schema rejection cases: " . count($cases) . "\n";
// Provider failure for an arbitrary field selector must not reflect it.
$GLOBALS['acf_test_update_failure'] = true;
$untrustedField = '<qa_private_field_marker>';
$rejected = false;
try {
    $adapter->update(array('post_id'=>4470,'fields'=>array($untrustedField=>'fixture')),array('dry_run'=>false));
} catch (RuntimeException $error) {
    $rejected = $error->getMessage() === 'ACF update failed for a requested field.';
}
unset($GLOBALS['acf_test_update_failure']);
if (!$rejected) {
    throw new LogicException('Unsafe field selector was reflected or a failed update was accepted.');
}
// ACF's acf/load_fields filter may corrupt the documented array return.
// Malformed lists and records must not be interpreted as an empty schema.
$providerCases = array(
    array(false, 'ACF provider returned an invalid schema field list.'),
    array(null, 'ACF provider returned an invalid schema field list.'),
    array('fixture_bad_list', 'ACF provider returned an invalid schema field list.'),
    array((object) array(), 'ACF provider returned an invalid schema field list.'),
    array(array(false), 'ACF provider returned an invalid schema field record.'),
    array(array(array()), 'ACF provider returned an invalid schema field record.'),
    array(array(array('key' => array('invalid'))), 'ACF provider returned an invalid schema field record.'),
    array(array(array('key' => '')), 'ACF provider returned an invalid schema field record.'),
    array(array(array('key' => '0')), 'ACF provider returned an invalid schema field record.'),
    // Distinct provider records may not describe the same persistent key.
    array(array(array('key' => 'field_duplicate123', 'name' => 'first'), array('key' => 'field_duplicate123', 'name' => 'second')), 'ACF provider returned duplicate schema field keys.'),
);
$providerText = array('post_id' => 4470, 'group_key' => 'group_existing123',
    'fields' => array(array('key' => 'field_provider_test123', 'name' => 'provider_test', 'label' => 'Provider test')));
$providerComplex = $providerText;
$providerComplex['fields'][0]['type'] = 'text';
$assertProviderRejected = static function (callable $run, string $expected): void {
    $before = array($GLOBALS['acf_test_groups'], $GLOBALS['acf_test_fields'], $GLOBALS['acf_test_next_id']);
    try {
        $run();
        throw new LogicException('Malformed provider schema accepted.');
    } catch (RuntimeException $error) {
        if ($expected !== $error->getMessage()) {
            throw $error;
        }
    }
    if ($before !== array($GLOBALS['acf_test_groups'], $GLOBALS['acf_test_fields'], $GLOBALS['acf_test_next_id'])) {
        throw new LogicException('Invalid provider schema changed persistent fixture state.');
    }
};
set_error_handler(static function (int $severity, string $message): bool {
    throw new ErrorException($message, 0, $severity);
});
try {
    foreach ($providerCases as $case) {
        $GLOBALS['acf_test_provider_fields'] = array(500 => $case[0]);
        $assertProviderRejected(static function () use ($adapter): void {
            $adapter->fieldGroups(array('post_id' => 4470));
        }, $case[1]);
        foreach (array(true, false) as $dryRun) {
            $assertProviderRejected(static function () use ($adapter, $providerText, $dryRun): void {
                $adapter->ensureTextFields($providerText, array('dry_run' => $dryRun));
            }, $case[1]);
            $assertProviderRejected(static function () use ($adapter, $providerComplex, $dryRun): void {
                $adapter->ensureFields($providerComplex, array('dry_run' => $dryRun));
            }, $case[1]);
        }
    }
    unset($GLOBALS['acf_test_provider_fields']);
    $adapter->ensureFields($ensurePayload, array('dry_run' => false));
    $parentId = (int) acf_get_field('field_details123')['ID'];
    foreach ($providerCases as $case) {
        $GLOBALS['acf_test_provider_fields'] = array($parentId => $case[0]);
        foreach (array(true, false) as $dryRun) {
            $assertProviderRejected(static function () use ($adapter, $ensurePayload, $dryRun): void {
                $adapter->ensureFields($ensurePayload, array('dry_run' => $dryRun));
            }, $case[1]);
            $assertProviderRejected(static function () use ($adapter, $ensurePayload, $dryRun): void {
                $adapter->removeFields($ensurePayload, array('dry_run' => $dryRun));
            }, $case[1]);
        }
    }
    unset($GLOBALS['acf_test_provider_fields']);
    $adapter->removeFields($ensurePayload, array('dry_run' => false));
    $groupResult = $adapter->createFieldGroup($groupPayload, array('dry_run' => false));
    $groupId = (int) acf_get_field_group('group_landing123')['ID'];
    $groupRollback = $groupResult['_rollback']['payload'];
    foreach ($providerCases as $case) {
        $GLOBALS['acf_test_provider_fields'] = array($groupId => $case[0]);
        foreach (array(true, false) as $dryRun) {
            $assertProviderRejected(static function () use ($adapter, $groupRollback, $dryRun): void {
                $adapter->deleteFieldGroup($groupRollback, array('dry_run' => $dryRun));
            }, $case[1]);
        }
    }
    unset($GLOBALS['acf_test_provider_fields']);
    $adapter->deleteFieldGroup($groupRollback, array('dry_run' => false));
} finally {
    unset($GLOBALS['acf_test_provider_fields']);
    restore_error_handler();
}
echo "ACF malformed provider field list and record rejection contracts OK\n";

// Exercise the persisted snapshot through the actual Runner and Registry.
// The option storage and ACF provider remain isolated in-memory fixtures.
function get_option($key, $default = false) { return $GLOBALS['acf_test_options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null): bool {
    $GLOBALS['acf_test_options'][$key] = $value;
    return true;
}
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-request.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/class-result.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/SnapshotStore.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/ProcessedStore.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Runtime/Runner.php';

// Both schema paths append after the highest existing menu order, retain
// provider field identity and report the same preview/create key ordering.
$fixtureBefore = $GLOBALS['acf_test_fields'];
$fixtureNextId = $GLOBALS['acf_test_next_id'];
try {
    $GLOBALS['acf_test_fields'] = array();
    $existing = acf_update_field(array(
        'key' => 'field_existing_order123', 'name' => 'existing_order', 'label' => 'Existing',
        'type' => 'text', 'parent' => 500, 'menu_order' => 9, 'required' => 0,
    ));
    $unrelated = acf_update_field(array(
        'key' => 'field_other_order123', 'name' => 'other_order', 'label' => 'Other group',
        'type' => 'text', 'parent' => 501, 'menu_order' => 90, 'required' => 0,
    ));
    foreach (array(
        array('ensureTextFields', 'removeTextFields', array(), false),
        array('ensureTextFields', 'removeTextFields', array(), true),
        array('ensureFields', 'removeFields', array('type' => 'text'), false),
    ) as $case) {
        list($ensure, $remove, $extra, $public) = $case;
        Policy::setPublicRepositoryContext($public);
        $fields = array(
            array('key' => 'field_order_alpha123', 'name' => 'order_alpha', 'label' => 'Alpha') + $extra,
            array('key' => 'field_order_beta123', 'name' => 'order_beta', 'label' => 'Beta') + $extra,
        );
        $payload = array('post_id' => 4470, 'group_key' => 'group_existing123', 'fields' => $fields);
        $original = $GLOBALS['acf_test_fields'];
        $keys = array_column($fields, 'key');
        $preview = $adapter->$ensure($payload, array('dry_run' => true));
        if ($preview['would_create'] !== $keys || $GLOBALS['acf_test_fields'] !== $original) {
            throw new RuntimeException('ACF shared field index changed dry-run ordering or wrote fields: ' . $ensure);
        }
        $result = $adapter->$ensure($payload, array('dry_run' => false));
        if ($result['created'] !== $keys || $result['_current_fingerprint'] !== $preview['_current_fingerprint']
            || acf_get_field($keys[0])['menu_order'] !== 10 || acf_get_field($keys[1])['menu_order'] !== 11
            || acf_get_field($existing['key']) !== $existing || acf_get_field($unrelated['key']) !== $unrelated) {
            throw new RuntimeException('ACF shared field index changed field ordering or identity: ' . $ensure);
        }
        $repeat = $adapter->$ensure($payload, array('dry_run' => true));
        if ($repeat['would_create'] !== array() || array_keys($repeat['before']) !== $keys) {
            throw new RuntimeException('ACF shared field index lost idempotent lookup: ' . $ensure);
        }
        $collision = $payload;
        $collision['fields'] = array(array(
            'key' => 'field_order_conflict123', 'name' => 'order_alpha', 'label' => 'Collision',
        ) + $extra);
        $persisted = $GLOBALS['acf_test_fields'];
        foreach (array(true, false) as $dryRun) {
            try {
                $adapter->$ensure($collision, array('dry_run' => $dryRun));
                throw new LogicException('ACF accepted a conflicting field name.');
            } catch (RuntimeException $e) {
                if (strpos($e->getMessage(), 'Existing ACF field name conflicts') !== 0
                    || $GLOBALS['acf_test_fields'] !== $persisted) {
                    throw $e;
                }
            }
        }
        if ('removeTextFields' === $remove) {
            // The stored normalized 'type' marker must work on rollback,
            // while create input and arbitrary remove types stay forbidden.
            $typed = $payload;
            $typed['fields'][0]['type'] = 'text';
            $legacy = $result['_rollback']['payload'];
            if ($legacy['fields'][0]['type'] !== 'text') {
                throw new RuntimeException('Text rollback snapshot format changed.');
            }
            $dryRollback = $adapter->$remove($legacy, array('dry_run' => true, 'rollback_mode' => true));
            if (array_keys($dryRollback['before']) !== $keys || $GLOBALS['acf_test_fields'] !== $persisted) {
                throw new RuntimeException('Stored text rollback preview did not preserve state.');
            }
            $invalid = array(array($ensure, $typed), array($remove, $legacy, false), array($remove, $legacy, 'true'));
            foreach (array('image', 'TEXT', null, true, array('text')) as $invalidType) {
                $bad = $legacy;
                $bad['fields'][0]['type'] = $invalidType;
                $invalid[] = array($remove, $bad);
            }
            foreach ($invalid as $attempt) {
                foreach (array(true, false) as $dryRun) {
                    try {
                        $adapter->{$attempt[0]}($attempt[1], array('dry_run' => $dryRun, 'rollback_mode' => $attempt[2] ?? ($attempt[0] === $remove)));
                        throw new LogicException('ACF accepted an unsupported text schema type.');
                    } catch (RuntimeException $e) {
                        if ($e->getMessage() !== 'Unknown ACF schema field property.'
                            || $GLOBALS['acf_test_fields'] !== $persisted) {
                            throw $e;
                        }
                    }
                }
            }
        }
        if ('removeTextFields' === $remove) {
            $snapshotStore = new \Webactueel\WordPressConnector\Runtime\SnapshotStore();
            $rollbackRegistry = new Registry();
            $adapter->register($rollbackRegistry);
            $runner = new \Webactueel\WordPressConnector\Runtime\Runner(
                $rollbackRegistry, $snapshotStore, new \Webactueel\WordPressConnector\Runtime\ProcessedStore()
            );
            $requestId = 'acf-schema-rollback-order-123';
            $snapshotStore->put($requestId, $result['_rollback'], array(
                'source_action' => 'acf.schema.ensure_text_fields', 'public_repository_mode' => $public,
            ));
            $rollbackPayload = array('request_id' => $requestId);
            $rollbackPreview = $runner->rollback($rollbackPayload, array('dry_run' => true, 'confirm' => true));
            if ($GLOBALS['acf_test_fields'] !== $persisted
                || ($public && !preg_match('/^[a-f0-9]{64}$/D', $rollbackPreview['_current_fingerprint'] ?? ''))
                || (!$public && $rollbackPreview['would_execute'] !== $result['_rollback'])) {
                throw new RuntimeException('Runner did not preview the stored text rollback safely.');
            }
            $rollbackResult = $runner->rollback($rollbackPayload, array('dry_run' => false, 'confirm' => true));
            if ($rollbackResult['restored_with'] !== 'acf.schema.remove_text_fields'
                || $rollbackResult['result']['removed'] !== $keys) {
                throw new RuntimeException('Runner did not execute the stored text rollback.');
            }
        } else {
            $adapter->$remove($result['_rollback']['payload'], array('dry_run' => false, 'rollback_mode' => true));
        }
        if ($GLOBALS['acf_test_fields'] !== $original) {
            throw new RuntimeException('ACF rollback failed to preserve unrelated fields: ' . $ensure);
        }
    }
} finally {
    $GLOBALS['acf_test_fields'] = $fixtureBefore;
    $GLOBALS['acf_test_next_id'] = $fixtureNextId;
    unset($GLOBALS['acf_test_options']);
    Policy::setPublicRepositoryContext(false);
}
echo "ACF field index order, collision, dry-run and rollback contract OK\n";

// Never allow the provider to select an implicit current post or a coerced ID.
$invalid = array(
    array('post_id' => true), array('post_id' => false), array('post_id' => 0),
    array('post_id' => -1), array('post_id' => 4470.5), array('post_id' => '4470junk'),
    array('post_id' => '4.47e3'), array('post_id' => ' 4470'), array('post_id' => null),
    array('post_id' => array(4470)), array('post_id' => '999999999999999999999999'),
    array('target' => 0), array('target' => -1), array('target' => '0'),
    array('target' => '4.47e3'), array('target' => ''), array('target' => '   '),
    array('target' => false, 'post_id' => 4470), array('target' => null, 'post_id' => 4470),
);
foreach ($invalid as $identity) {
    foreach (array('get', 'update', 'delete') as $method) {
        foreach (array(true, false) as $dry) {
            $payload = $identity + array('fields' => 'update' === $method ? array('field_fixture' => 'value') : array('field_fixture'));
            $beforeCalls = $GLOBALS['acf_value_calls'];
            try {
                $adapter->$method($payload, array('dry_run' => $dry));
                throw new RuntimeException('Invalid ACF identity reached the provider.');
            } catch (RuntimeException $error) {
                if (!in_array($error->getMessage(), array('Identifier must be a positive integer.', 'ACF target must be an explicit nonempty identifier.'), true)) {
                    throw $error;
                }
            }
            if ($beforeCalls !== $GLOBALS['acf_value_calls']) {
                throw new RuntimeException('Invalid ACF target caused a provider call.');
            }
        }
    }
}
foreach (array(
    array(array('post_id' => 4470), 4470), array(array('post_id' => '0004470'), 4470),
    array(array('target' => '0004470'), '0004470'), array(array('target' => 4470), 4470),
    array(array('target' => 'user_2'), 'user_2'), array(array('target' => 'category_3'), 'category_3'),
    array(array('target' => 'event_4'), 'event_4'), array(array('target' => 'option'), 'option'),
    array(array('target' => 'options', 'post_id' => 4470), 'options')
) as list($identity, $expected)) {
    foreach (array('get', 'update', 'delete') as $method) {
        $payload = $identity + array('fields' => 'update' === $method ? array('field_fixture' => 'value') : array('field_fixture'));
        $beforeCount = count($GLOBALS['acf_value_calls']);
        $result = $adapter->$method($payload, array('dry_run' => false));
        $calls = array_slice($GLOBALS['acf_value_calls'], $beforeCount);
        if ($expected !== ($result['target'] ?? null) || !$calls) {
            throw new RuntimeException('Explicit ACF target compatibility changed.');
        }
        foreach ($calls as $call) {
            if ($expected !== $call[1]) {
                throw new RuntimeException('ACF provider received a different target.');
            }
        }
    }
}
echo "ACF exact target and named target compatibility contract OK\n";
echo "complex ACF schema runtime contract OK\n";
