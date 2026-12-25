<?php
/** Exact signed menu rename, durable before-image, independent Runner readback. */
declare(strict_types=1);

use Webactueel\WordPressConnector\Runtime\SnapshotStore;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Security\OutboundManagementAuthorization as ManagementGrant;
use Webactueel\WordPressConnector\Support\Fingerprint;

$GLOBALS['durable_menu_term'] = new WP_Term(200);
$GLOBALS['durable_menu_term']->taxonomy = 'nav_menu';
$GLOBALS['durable_menu_writes'] = 0;
$GLOBALS['durable_menu_snapshot'] = null;
$GLOBALS['durable_menu_fault'] = '';
$GLOBALS['durable_menu_collision'] = '';
function sanitize_title($value): string { return strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', trim($value))); }
function wp_term_is_shared($id): bool { return false; }
function get_term_by($field,$value,$taxonomy) {
    if ('nav_menu' !== $taxonomy || !in_array($field,array('name','slug'),true)) {
        throw new LogicException('Wrong menu target lookup.');
    }
    if ($GLOBALS['durable_menu_collision'] === $value) {
        $other = clone $GLOBALS['durable_menu_term'];
        $other->term_id = 201;
        return $other;
    }
    $term = $GLOBALS['durable_menu_term'];
    return $value === $term->$field ? clone $term : false;
}
function wp_update_term($id,$taxonomy,$fields) {
    if (200 !== $id || 'nav_menu' !== $taxonomy || array('name','slug') !== array_keys($fields)) {
        throw new LogicException('Managed rename provider received unknown fields.');
    }
    ++$GLOBALS['durable_menu_writes'];
    $GLOBALS['durable_menu_snapshot'] = (new SnapshotStore())->get('pre-'.$GLOBALS['durable_core_request']);
    $fault = $GLOBALS['durable_menu_fault'];
    $GLOBALS['durable_menu_fault'] = '';
    if ('drop' !== $fault) {
        $GLOBALS['durable_menu_term']->name = $fields['name'];
        $GLOBALS['durable_menu_term']->slug = 'third-state' === $fault ? 'foreign-slug' : $fields['slug'];
    }
    if ('throw-after' === $fault) throw new RuntimeException('Synthetic provider exception.');
    return array('term_id'=>200,'term_taxonomy_id'=>901);
}
$beforeMenu = clone $GLOBALS['durable_menu_term'];
$rename = array('action'=>'menu.update','payload'=>array('id'=>200,'name'=>'New menu name'));
$renameBody = array('operations'=>array($rename));
durableAssert(false === $management_reader->invoke(null,$renameBody,'apply',ManagementGrant::approved_actions($registry)),
    'Menu rename accepted without an exact synthetic grant.');
durableAssert(ManagementGrant::approve($registry,array('connector.batch','menu.update')), 'Exact menu rename fixture grant failed.');
durableAssert(true === $management_reader->invoke(null,$renameBody,'preview',ManagementGrant::approved_actions($registry)),
    'Exact grant did not admit bounded menu preview.');
$previewMenu = $core_run($rename,true);
durableAssert(true === ($previewMenu['ok'] ?? false) && 0 === $GLOBALS['durable_menu_writes'],
    'Menu preview unexpectedly wrote or failed: '.json_encode($previewMenu));
$rename['expected_fingerprint'] = $previewMenu['data']['operations'][0]['expected_fingerprint'] ?? '';
$menuBeforeState = $previewMenu['data']['operations'][0]['result']['before'] ?? null;
$menuAfterState = $previewMenu['data']['operations'][0]['result']['after'] ?? null;
durableAssert(is_array($menuBeforeState) && is_array($menuAfterState) &&
    'custom-original-slug' === $menuBeforeState['slug'] && 'new-menu-name' === $menuAfterState['slug'] &&
    Fingerprint::make($menuBeforeState) === $rename['expected_fingerprint'],
    'Preview not bound to actual original slug and projected after-state.');
$bad = $rename;
$bad['expected_fingerprint'] = str_repeat('0',64);
durableAssert(false === ($core_run($bad)['ok'] ?? true) && 0 === $GLOBALS['durable_menu_writes'],
    'A stale signed menu rename reached provider.');
$GLOBALS['durable_menu_collision'] = 'new-menu-name';
durableAssert(false === ($core_run($rename)['ok'] ?? true) && 0 === $GLOBALS['durable_menu_writes'],
    'A conflicting slug reached provider.');
$GLOBALS['durable_menu_collision'] = '';
$GLOBALS['durable_fail_update'] = 'wpconnector_snapshot_';
durableAssert(false === ($core_run($rename)['ok'] ?? true) && 0 === $GLOBALS['durable_menu_writes'],
    'A failed durable menu snapshot reached provider.');
$GLOBALS['durable_fail_update'] = '';
$applied = $core_run($rename);
$storedMenu = $GLOBALS['durable_menu_snapshot'];
$appliedAudit = get_option('wpconnector_event_'.hash('sha256',$applied['request_id'].':0'));
durableAssert(true === ($applied['ok'] ?? false) && true === ($applied['data']['operations'][0]['readback_verified'] ?? false)
    && 'new-menu-name' === $GLOBALS['durable_menu_term']->slug && 1 === $GLOBALS['durable_menu_writes']
    && $beforeMenu->description === $GLOBALS['durable_menu_term']->description
    && 'menu.update' === ($storedMenu['action'] ?? null)
    && 'custom-original-slug' === ($storedMenu['payload']['_menu_restore']['slug'] ?? null)
    && Fingerprint::make($menuAfterState) === ($storedMenu['payload']['_menu_restore']['expected_current_fingerprint'] ?? null)
    && Fingerprint::make($menuAfterState) === ($appliedAudit['after'] ?? null),
    'Menu apply lacks exact durable slug snapshot, independent after-readback or data integrity: '.json_encode($applied));
$restoreId = 'management-exec-'.sprintf('%032x',999);
$manual = $runner->run(Request::fromArray(array('version'=>1,'request_id'=>$restoreId,'action'=>'connector.rollback',
    'payload'=>array('request_id'=>$applied['request_id']),'dry_run'=>false,'confirm'=>true)),
    array('management_rollback'=>true,'management_rollback_action'=>'menu.update'));
durableAssert(false === ($manual['ok'] ?? true) && 1 === $GLOBALS['durable_menu_writes'],
    'New manual signed rollback exposed without authorization contract.');
// Reset the disposable fixture between cases; no real site is used.
$GLOBALS['durable_menu_term'] = clone $beforeMenu;
$GLOBALS['durable_core_health_failure'] = true;
$failed = $core_run($rename);
$GLOBALS['durable_core_health_failure'] = false;
$failedAudit = get_option('wpconnector_event_'.hash('sha256',$failed['request_id'].':0'));
durableAssert(false === ($failed['ok'] ?? true) && 3 === $GLOBALS['durable_menu_writes']
    && 'restored' === ($failedAudit['recovery'] ?? null) && (array)$beforeMenu === (array)$GLOBALS['durable_menu_term'],
    'Health-failure compensation did not restore exact custom slug.');
foreach (array('drop'=>1,'throw-after'=>2) as $fault=>$expectedWrites) {
    $GLOBALS['durable_menu_fault'] = $fault;
    $count = $GLOBALS['durable_menu_writes'];
    $failed = $core_run($rename);
    $failedAudit = get_option('wpconnector_event_'.hash('sha256',$failed['request_id'].':0'));
    durableAssert(false === ($failed['ok'] ?? true) && $count+$expectedWrites === $GLOBALS['durable_menu_writes']
        && 'restored' === ($failedAudit['recovery'] ?? null) && (array)$beforeMenu === (array)$GLOBALS['durable_menu_term'],
        'Provider failure did not independently verify exact original menu state.');
}
$GLOBALS['durable_menu_fault'] = 'third-state';
$count = $GLOBALS['durable_menu_writes'];
$failed = $core_run($rename);
$failedAudit = get_option('wpconnector_event_'.hash('sha256',$failed['request_id'].':0'));
durableAssert(false === ($failed['ok'] ?? true) && $count+1 === $GLOBALS['durable_menu_writes']
    && 'unknown' === ($failedAudit['recovery'] ?? null) && 'foreign-slug' === $GLOBALS['durable_menu_term']->slug,
    'An unknown third-party menu state was overwritten or certified.');
durableAssert(ManagementGrant::revoke(), 'Could not revoke synthetic menu grant.');
durableAssert(false === $management_reader->invoke(null,array('operations'=>array($rename)),'apply',ManagementGrant::approved_actions($registry)),
    'Revoked menu rename grant remained usable.');
echo "PASS: exact signed menu rename, durable custom slug, independent after-readback, health and provider recovery, stale/collision/third-state denial, no new signed manual undo\n";
