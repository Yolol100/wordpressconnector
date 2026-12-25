<?php
/**
 * Isolated taxonomy assignment contract: validate exact IDs before reads/writes.
 */
declare(strict_types=1);

$GLOBALS['term_assign_reads'] = 0;
$GLOBALS['term_assign_writes'] = 0;
$GLOBALS['term_assign_last_write'] = null;
$GLOBALS['term_assign_state'] = array(12);

function sanitize_key($value): string { return strtolower((string) $value); }
function taxonomy_exists($taxonomy): bool { return 'category' === $taxonomy; }
class WP_Error { public function get_error_message(): string { return 'qa_private_provider_diagnostic_9c31'; } }
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function wp_get_object_terms($object_id, $taxonomy, $args) {
    ++$GLOBALS['term_assign_reads'];
    if ('read' === ($GLOBALS['term_provider_failure'] ?? '')) { return new WP_Error(); }
    if (101 !== $object_id || 'category' !== $taxonomy || ($args['fields'] ?? '') !== 'ids') {
        throw new RuntimeException('Taxonomy lookup used the wrong object or arguments.');
    }
    if ('preflight_drift' === ($GLOBALS['term_provider_failure'] ?? '') && 0 === $GLOBALS['term_assign_reads'] % 2) {
        return array(99);
    }
    return $GLOBALS['term_assign_state'];
}
function wp_set_object_terms($object_id, $term_ids, $taxonomy, $append) {
    ++$GLOBALS['term_assign_writes'];
    if ('write' === ($GLOBALS['term_provider_failure'] ?? '')) { return new WP_Error(); }
    if ('partial' === ($GLOBALS['term_provider_failure'] ?? '')) {
        $GLOBALS['term_assign_state'] = array(13);
        return new WP_Error();
    }
    $GLOBALS['term_assign_last_write'] = array($object_id, $term_ids, $taxonomy, $append);
    if ('dropped' !== ($GLOBALS['term_provider_failure'] ?? '')) {
        $GLOBALS['term_assign_state'] = $append
            ? array_values(array_unique(array_merge($GLOBALS['term_assign_state'], $term_ids)))
            : array_reverse($term_ids);
    }
    return $term_ids;
}
$root = dirname(__DIR__);
foreach (array('Support/Json.php', 'Support/class-fingerprint.php', 'Support/Input.php',
    'Security/Policy.php', 'Adapters/class-coreadapter.php') as $path) {
    require_once $root . '/plugin/wordpressconnector/includes/' . $path;
}
$adapter = new \Webactueel\WordPressConnector\Adapters\CoreAdapter();
$good = array('object_id' => '000101', 'taxonomy' => 'category', 'terms' => array(12, '013'), 'append' => false);
$preview = $adapter->termAssign($good, array('dry_run' => true));
if (($preview['before'] ?? null) !== array(12)
    || ($preview['after'] ?? null) !== array(12, 13)
    || $GLOBALS['term_assign_writes'] !== 0
    || ! isset($preview['_current_fingerprint'])) {
    throw new RuntimeException('Valid taxonomy preview changed its contract.');
}
$written = $adapter->termAssign($good, array('dry_run' => false));
if ($GLOBALS['term_assign_last_write'] !== array(101, array(12, 13), 'category', false)
    || $GLOBALS['term_assign_writes'] !== 1
    || true !== ($written['readback_verified'] ?? false)
    || ($written['_rollback']['action'] ?? '') !== 'term.assign'
    || ($written['_rollback']['payload']['terms'] ?? null) !== array(12)) {
    throw new RuntimeException('Valid taxonomy assignment or rollback changed.');
}
$assertRejected = static function (array $payload, string $message) use ($adapter): void {
    foreach (array(true, false) as $dry_run) {
        $read_count = $GLOBALS['term_assign_reads'];
        $write_count = $GLOBALS['term_assign_writes'];
        try {
            $adapter->termAssign($payload, array('dry_run' => $dry_run));
            throw new RuntimeException('Invalid taxonomy assignment accepted.');
        } catch (RuntimeException $error) {
            if ($message !== $error->getMessage()) {
                throw $error;
            }
        }
        if ($read_count !== $GLOBALS['term_assign_reads']
            || $write_count !== $GLOBALS['term_assign_writes']) {
            throw new RuntimeException('Rejected taxonomy assignment accessed or modified WordPress terms.');
        }
    }
};
foreach (array(true, false, 101.5, -101, 0, '101junk', ' 101', '1.01e2',
    '9999999999999999999999999999', array(101), null) as $invalid_id) {
    $bad = $good;
    $bad['object_id'] = $invalid_id;
    $assertRejected($bad, 'object_id and valid taxonomy are required.');
}
foreach (array(false, '12', null, 12) as $invalid_list) {
    $bad = $good;
    $bad['terms'] = $invalid_list;
    $assertRejected($bad, 'terms must be an array of positive term IDs.');
}
foreach (array(true, false, 12.5, -1, 0, '0', '12junk', ' 12',
    '99999999999999999999999', array(12), null) as $invalid_term) {
    $bad = $good;
    $bad['terms'] = array($invalid_term);
    $assertRejected($bad, 'terms must contain positive term IDs.');
}
// Empty lists remain an intentional way to preview or clear assignments.
$empty = array('object_id' => 101, 'taxonomy' => 'category', 'terms' => array());
$cleared = $adapter->termAssign($empty, array('dry_run' => true));
if (($cleared['after'] ?? null) !== array() || $GLOBALS['term_assign_writes'] !== 1) {
    throw new RuntimeException('Explicit empty taxonomy terms no longer preview a clear operation.');
}
// Omission must fail closed for both previews and confirmed writes, not
// silently clear all assignments. An explicit [] remains the clear contract.
$omitted = array('object_id' => 101, 'taxonomy' => 'category');
$assertRejected($omitted, 'terms must be an array of positive term IDs.');
if ($GLOBALS['term_assign_writes'] !== 1) {
    throw new RuntimeException('Omitted terms caused an unexpected mutation.');
}
foreach (array('read'=>'WordPress term assignment lookup failed.', 'write'=>'WordPress term assignment failed.') as $mode => $expected) {
    $GLOBALS['term_provider_failure'] = $mode;
    $before = $GLOBALS['term_assign_last_write'];
    $writes = $GLOBALS['term_assign_writes'];
    $rejected = false;
    try { $adapter->termAssign($good, array('dry_run'=>false)); }
    catch (RuntimeException $error) { $rejected = $expected === $error->getMessage(); }
    if (!$rejected || $before !== $GLOBALS['term_assign_last_write'] || ('read' === $mode && $writes !== $GLOBALS['term_assign_writes'])) {
        throw new LogicException('Term assignment provider failure was not safely rejected.');
    }
}
unset($GLOBALS['term_provider_failure']);
$rollback = $written['_rollback']['payload'];
$GLOBALS['term_assign_state'] = array(14);
$writes = $GLOBALS['term_assign_writes'];
try {
    $adapter->termAssign($rollback, array('rollback_mode'=>true));
    throw new LogicException('A stale term restore was accepted.');
} catch (RuntimeException $error) {
    if ('WordPress term assignment rollback state changed.' !== $error->getMessage()) { throw $error; }
}
if ($writes !== $GLOBALS['term_assign_writes'] || array(14) !== $GLOBALS['term_assign_state']) {
    throw new LogicException('The stale restore changed a newer assignment.');
}
$GLOBALS['term_assign_state'] = array(12, 13);
$restored = $adapter->termAssign($rollback, array('rollback_mode'=>true));
if (true !== ($restored['readback_verified'] ?? false) || array(12) !== $GLOBALS['term_assign_state']) {
    throw new LogicException('Exact original term assignment was not independently restored.');
}
$GLOBALS['term_assign_reads'] = 0;
$GLOBALS['term_provider_failure'] = 'preflight_drift';
$writes = $GLOBALS['term_assign_writes'];
try {
    $adapter->termAssign($good, array('dry_run'=>false));
    throw new LogicException('Preflight did not reject a drifted term set.');
} catch (RuntimeException $error) {
    if ('WordPress term assignment preflight state changed.' !== $error->getMessage()) { throw $error; }
}
if ($writes !== $GLOBALS['term_assign_writes']) {
    throw new LogicException('Stale term preflight reached the write provider.');
}
$GLOBALS['term_provider_failure'] = 'dropped';
try {
    $adapter->termAssign($good, array('dry_run'=>false));
    throw new LogicException('A dropped provider write was certified.');
} catch (RuntimeException $error) {
    if ('WordPress term assignment outcome is unknown; persisted terms could not be independently verified.' !== $error->getMessage()) { throw $error; }
}
if (array(12) !== $GLOBALS['term_assign_state']) {
    throw new LogicException('The failed term write modified fixture state.');
}
unset($GLOBALS['term_provider_failure']);


$GLOBALS['term_provider_failure'] = 'partial';
try {
    $adapter->termAssign($good, array('dry_run'=>false));
    throw new LogicException('A provider failure after a partial write was certified.');
} catch (RuntimeException $error) {
    if ('WordPress term assignment outcome is unknown; persisted terms could not be independently verified.' !== $error->getMessage()) { throw $error; }
}
if (array(13) !== $GLOBALS['term_assign_state']) {
    throw new LogicException('Unknown assignment state triggered undocumented blind recovery.');
}
unset($GLOBALS['term_provider_failure']);
echo "Core taxonomy assignment strict-ID, provider result and rollback contract OK\n";