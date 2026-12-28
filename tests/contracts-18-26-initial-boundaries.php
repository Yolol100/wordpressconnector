<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$system = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php');
$core = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-coreadapter.php');
$theme = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-systemadapteractions.php');
$inspect = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-administrationinspectadapter.php');

foreach (array('plugin.inspect','theme.inspect','theme.activate','user.inspect') as $action) {
    if (strpos($system, "'" . $action . "'") === false) {
        throw new RuntimeException('Missing canonical action registration: ' . $action);
    }
}
foreach (array('menu.inspect','comment.inspect','comment.moderate','term.inspect') as $action) {
    if (strpos($core, "'" . $action . "'") === false) {
        throw new RuntimeException('Missing canonical action registration: ' . $action);
    }
}
if (strpos($theme, 'last installed Twenty Twenty fallback theme') === false) {
    throw new RuntimeException('Theme deletion must preserve a default Twenty Twenty fallback.');
}
$system = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php');
if (strpos($system, 'function require_verified_recovery_point') === false
    || strpos($system, 'recovery_point_signature') === false
    || strpos($system, '->verify( $id, $signature, $action, $type, $target, $context[\'management_recovery_scope\'] ?? null )') === false) {
    throw new RuntimeException('System updates must verify a signed provider recovery reference.');
}
foreach (array(
    array('plugin.update', 'plugin', '$file'),
    array('theme.update', 'theme', '$stylesheet'),
) as $contract) {
    list($action, $type, $target) = $contract;
    $needle = '$this->require_verified_recovery_point( $payload, \'' . $action . '\', \'' . $type . '\', ' . $target . ', $context )';
    if (strpos($theme, $needle) === false) {
        throw new RuntimeException('Missing target-bound recovery point guard for ' . $action);
    }
}
foreach (array('settings.inspect','core.inspect') as $action) {
    if (strpos($inspect, "'" . $action . "'") === false) {
        throw new RuntimeException('Missing bounded inspection: ' . $action);
    }
}
if (strpos($inspect, "'siteurl'") !== false || strpos($inspect, "'home'") !== false) {
    throw new RuntimeException('Protected URL settings must never enter the inspect allowlist.');
}
$coreActions = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-systemadapteractions.php');
$coreMethod = substr($coreActions, strpos($coreActions, 'public function core_update('), 2400);
if (strpos($coreMethod, 'require_verified_recovery_point') !== false
    || strpos($coreMethod, 'RecoveryPointProvider') !== false
    || strpos($coreMethod, "'_current_fingerprint' =>") === false) {
    throw new RuntimeException('core.update must require confirmation fingerprint but no Connector-created recovery point.');
}
echo "PASS: initial contract action aliases and theme fallback boundary\n";
