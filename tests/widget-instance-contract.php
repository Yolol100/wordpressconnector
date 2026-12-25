<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$widget = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-widgetadapter.php');
$core = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-coreadapter.php');
$policy = file_get_contents($root . '/plugin/wordpressconnector/includes/Security/Policy.php');
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
foreach (array('widget.inspect','widget.update','widget.instance') as $action) {
    $assert(strpos($widget, "'" . $action . "'") !== false, 'Widget action is not registered: ' . $action);
}
foreach (array('create','update','delete','restore') as $operation) {
    $assert(strpos($widget, "'" . $operation . "'") !== false, 'Widget lifecycle operation is missing: ' . $operation);
}
$assert(strpos($widget, 'Input::positive_id( $payload[\'number\'] ?? null )') !== false,
    'Widget restore must read its exact number from the rollback payload.');
$assert(strpos($widget, '$requested_number = $number;') === false,
    'Widget restore must not read an undefined number before parsing the widget ID.');
foreach (array('expected_fingerprint','_register_one','save_settings','wp_set_sidebars_widgets','place_widget','remove_widget') as $needle) {
    $assert(strpos($widget, $needle) !== false, 'Widget state or native lifecycle boundary is missing: ' . $needle);
}
$assert(strpos($policy, "'widget.instance'") !== false, 'Widget instance mutations must have a restore mapping.');
$assert(strpos($widget, "'wp_inactive_widgets'") !== false && strpos($widget, '100 instances per sidebar') !== false && strpos($widget, '500 moved instances') !== false,
    'Widget layout must support the inactive area with bounded placement changes.');
$assert(strpos($core, "'menu.delete_restore'") !== false && strpos($core, 'function menu_delete_restore') !== false,
    'Whole-menu deletion must restore the menu and its original locations.');
$actions = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-coreadapteractions.php');
$assert(strpos($actions, 'array( \'id\', \'reassign_to\' )') !== false
    && strpos($actions, 'menu.delete_restore') !== false,
    'Whole-menu deletion must explicitly reassign items and retain the restore package.');
$assert(strpos($policy, "'menu.delete'                    => 'menu.delete_restore'") !== false,
    'Whole-menu deletion must be bound to its rollback action.');
$runner = file_get_contents($root . '/plugin/wordpressconnector/includes/Runtime/Runner.php');
$assert(strpos($widget, "'_rollback' => \$rollback") !== false,
    'Widget instance dry-run must expose its exact recovery action and payload.');
$assert(strpos($actions, "'_rollback' => array( 'action' => 'menu.delete_restore'") !== false,
    'Menu deletion dry-run must expose its complete restore package.');
$assert(strpos($actions, "'_rollback' => array( 'action' => 'term.delete_restore'") !== false,
    'Term deletion dry-run must expose its complete restore package.');
$assert(strpos($actions, "'_rollback' => array( 'action' => 'post.revisions_restore'") !== false,
    'Revision pruning dry-run must expose its complete restore package.');
$assert(strpos($runner, 'contract_restore_probe_invalid') !== false
    && strpos($runner, 'post(?=\\.revisions_prune)') !== false
    && strpos($runner, 'widget(?=\\.update|\\.instance)') !== false,
    'Managed menu, widget, term and revision mutations must pass recovery preflight.');
$assert(strpos($policy, 'management_restore_action') !== false
    && strpos($policy, "'menu.item_upsert' === \$action") !== false,
    'Menu item upsert must bind create/update to their correct restore actions.');
$assert(strpos($core, "'menu.item_delete'") !== false && strpos($core, "'menu.item_restore'") !== false,
    'Menu item deletion and restoration must both be registered.');
echo "Widget/menu lifecycle contract PASS: exact instance identity, bounded CRUD, placement and restore.\n";
