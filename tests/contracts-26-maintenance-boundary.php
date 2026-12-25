<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$maintenance = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-cachemaintenanceadapter.php');
$system = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php');
$actions = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-systemadapteractions.php');
if (strpos($maintenance, "'maintenance.cleanup'") === false || strpos($maintenance, 'delete_expired_transients') === false || strpos($maintenance, 'revision_pruning') === false) {
    throw new RuntimeException('Maintenance cleanup must be registered and disclose revision pruning status.');
}
if (strpos($system, "'core.update'") === false || strpos($actions, 'function core_update') === false) {
    throw new RuntimeException('Existing core update action unexpectedly disappeared.');
}
echo "PASS: maintenance cleanup registration and core update boundary\n";
