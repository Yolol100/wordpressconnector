<?php
/**
 * Exact private management catalog and native Runner boundary.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$policy = file_get_contents($root . '/central-mcp/src/management-execution-policy.mjs');
$runner = file_get_contents($root . '/plugin/wordpressconnector/includes/Runtime/Runner.php');
$settings = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-administrationinspectadapter.php');
$shop = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-shopmanagementadapter.php');
$widget = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-widgetadapter.php');
$system = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php');
$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
};

$assert(is_string($policy) && str_contains($policy, 'ACTION_DOMAIN_BY_NAME=new Map(MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES)'), 'Exact action map is missing.');
$assert(is_string($policy) && str_contains($policy, "'comment.inspect','comment.moderate'") && str_contains($policy, "'user.inspect'"), 'Sensitive catalog scope debt was not repaired.');
$assert(is_string($policy) && str_contains($policy, "'shop.inspect','shop.order_update','shop.coupon'"), 'Shop sensitive scope coverage is missing.');
$assert(is_string($policy) && str_contains($policy, "'recovery.issue':'signed_system_recovery'") && str_contains($policy, "'settings.restore':'rollback_only'"), 'Dedicated controls are not accounted separately.');

foreach (array('settings.update', 'shop.order_update', 'shop.coupon', 'widget.update', 'widget.instance') as $action) {
    $assert(is_string($runner) && str_contains($runner, "'" . $action . "'"), 'Management Runner route missing for ' . $action);
}
$assert(is_string($runner) && str_contains($runner, '$settings_update_probe_invalid') && str_contains($runner, '$shop_order_probe_invalid') && str_contains($runner, '$shop_coupon_probe_invalid'), 'Typed native preflight probes are incomplete.');
$assert(is_string($runner) && str_contains($runner, "'core.update' === " . '$action') && str_contains($runner, 'false !== ( $probe[\'rollback_supported\'] ?? null )'), 'Core update rollback contract changed.');
$assert(is_string($runner) && !str_contains($runner, "'recovery.issue', 'recovery.verify', 'recovery.restore'"), 'Recovery leaf was added to the ordinary batch route.');

$assert(is_string($settings) && str_contains($settings, "'settings.restore'") && str_contains($settings, "empty( " . '$context' . "['rollback_mode'] )"), 'Settings restoration is not rollback-only.');
$assert(is_string($shop) && substr_count($shop, "'sensitive' => true") === 3 && str_contains($shop, "'capability' => 'manage_woocommerce'"), 'Shop native sensitive/capability flags changed.');
$assert(is_string($widget) && substr_count($widget, "'capability' => 'edit_theme_options'") === 3, 'Widget actions lost their native theme capability.');
$assert(is_string($system) && str_contains($system, "'recovery.issue'") && str_contains($system, "'recovery.verify'") && str_contains($system, "'recovery.restore'"), 'Native signed recovery controls are missing.');

echo "private management route contract PASS\n";
