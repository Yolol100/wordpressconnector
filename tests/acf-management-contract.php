<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/wordpress-escape-fixture.php';

$GLOBALS['acf_management_values'] = array(
    501 => array(
        'headline' => 'Original headline',
        'summary' => 'Original summary',
        'related' => array(11, 12),
    ),
);
$GLOBALS['acf_management_fail_field'] = '';

function get_fields($target, $format = false): array
{
    return $GLOBALS['acf_management_values'][$target] ?? array();
}
function get_field($field, $target, $format = false)
{
    return $GLOBALS['acf_management_values'][$target][(string) $field] ?? null;
}
function update_field($field, $value, $target): bool
{
    if ((string) $field === (string) $GLOBALS['acf_management_fail_field']) {
        $GLOBALS['acf_management_fail_field'] = '';
        return false;
    }
    $GLOBALS['acf_management_values'][$target][(string) $field] = $value;
    return true;
}
function delete_field($field, $target): bool
{
    unset($GLOBALS['acf_management_values'][$target][(string) $field]);
    return true;
}

$root = dirname(__DIR__) . '/plugin/wordpressconnector/includes/';
require $root . 'Support/Json.php';
require $root . 'Support/class-fingerprint.php';
require $root . 'Support/Input.php';
require $root . 'Security/Policy.php';
require $root . 'Runtime/class-registry.php';
require $root . 'Adapters/class-acfadapter.php';

use Webactueel\WordPressConnector\Adapters\AcfAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Fingerprint;

$registry = new Registry();
(new AcfAdapter())->register($registry);
$descriptor = $registry->descriptor('acf.update');
if (empty($descriptor['mutation']) || empty($descriptor['privileged'])) {
    throw new RuntimeException('ACF update must remain privileged and mutating.');
}
$before = $registry->execute('acf.get', array('target' => 501, 'fields' => array('headline', 'summary')));
$changes = array('headline' => 'Updated headline', 'summary' => 'Updated summary');
$preview = $registry->execute('acf.update', array('target' => 501, 'fields' => $changes), array('dry_run' => true));
if ($preview['_current_fingerprint'] !== $before['fingerprint']
    || $preview['after'] !== $changes
    || $registry->execute('acf.get', array('target' => 501, 'fields' => array('headline', 'summary')))['fingerprint'] !== $before['fingerprint']) {
    throw new RuntimeException('ACF dry-run changed state or returned an invalid preview.');
}
if (($preview['_rollback']['action'] ?? null) !== 'acf.update'
    || ($preview['_rollback']['payload']['target'] ?? null) !== 501
    || ($preview['_rollback']['payload']['expected_after_fingerprint'] ?? null) !== Fingerprint::make($changes)
    || ($preview['_rollback']['payload']['expected_restored_fingerprint'] ?? null) !== $before['fingerprint']) {
    throw new RuntimeException('ACF dry-run did not prepare a fingerprint-bound recovery point.');
}
$applied = $registry->execute('acf.update', array('target' => 501, 'fields' => $changes), array('dry_run' => false));
if (true !== ($applied['readback_verified'] ?? false)
    || $registry->execute('acf.get', array('target' => 501, 'fields' => array('headline', 'summary')))['fields'] !== $changes) {
    throw new RuntimeException('ACF update did not verify provider readback.');
}
$restored = $registry->execute('acf.update', $applied['_rollback']['payload'], array('rollback_mode' => true));
if (true !== ($restored['restored'] ?? false)
    || true !== ($restored['readback_verified'] ?? false)
    || $registry->execute('acf.get', array('target' => 501, 'fields' => array('headline', 'summary')))['fingerprint'] !== $before['fingerprint']) {
    throw new RuntimeException('ACF rollback did not restore and verify the original field values.');
}
$legacyApply = $registry->execute('acf.update', array('target' => 501, 'fields' => $changes), array('dry_run' => false));
unset($legacyApply['_rollback']['payload']['expected_after_fingerprint'], $legacyApply['_rollback']['payload']['expected_restored_fingerprint']);
$legacyRestore = $registry->execute('acf.update', $legacyApply['_rollback']['payload'], array('rollback_mode' => true));
if (true !== ($legacyRestore['readback_verified'] ?? false)) {
    throw new RuntimeException('Legacy direct ACF rollback payload compatibility failed.');
}

$staleApply = $registry->execute('acf.update', array('target' => 501, 'fields' => $changes), array('dry_run' => false));
$GLOBALS['acf_management_values'][501]['headline'] = 'Concurrent external change';
try {
    $registry->execute('acf.update', $staleApply['_rollback']['payload'], array('rollback_mode' => true));
    throw new RuntimeException('ACF rollback accepted a stale provider state.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'changed since the original write')) {
        throw $error;
    }
}
$GLOBALS['acf_management_values'][501] = array(
    'headline' => 'Original headline',
    'summary' => 'Original summary',
    'related' => array(11, 12),
);
$baseline = $registry->execute('acf.get', array('target' => 501, 'fields' => array('headline', 'summary')))['fingerprint'];
$GLOBALS['acf_management_fail_field'] = 'summary';
try {
    $registry->execute('acf.update', array(
        'target' => 501,
        'fields' => array('headline' => 'Partial write', 'summary' => 'Rejected write'),
    ), array('dry_run' => false));
    throw new RuntimeException('Injected partial ACF update unexpectedly succeeded.');
} catch (RuntimeException $error) {
    if (false === strpos($error->getMessage(), 'ACF update failed; original fields restored and independently verified')) {
        throw $error;
    }
}
if ($registry->execute('acf.get', array('target' => 501, 'fields' => array('headline', 'summary')))['fingerprint'] !== $baseline) {
    throw new RuntimeException('Partial ACF update left residual field changes after recovery.');
}

echo "ACF field update, dry-run, fingerprint, readback, rollback and recovery OK\n";
