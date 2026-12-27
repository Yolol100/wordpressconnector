<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$provider = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/class-recoverypointprovider.php');
$system = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php');
$actions = file_get_contents($root . '/plugin/wordpressconnector/includes/Adapters/trait-systemadapteractions.php');
$runner = file_get_contents($root . '/plugin/wordpressconnector/includes/Runtime/Runner.php');
$policy = file_get_contents($root . '/plugin/wordpressconnector/includes/Security/Policy.php');

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
foreach (array(
    'copy_directory',
    'backup_root',
    'directory_fingerprint',
    'hash_hmac',
    'expires_at',
    '.wpconnector-recovery',
    'outside-document-root-v1',
    'legacy_backup_root',
    'DOCUMENT_ROOT',
    'WP_CLI',
    'WPCONNECTOR_RECOVERY_DOCUMENT_ROOT',
    'site_url( \'/\' )',
    'sys_get_temp_dir()',
    'document_root()',
    'path_is_within',
    'site_identity',
    'function_exists( \'home_url\' )',
    'migrate_legacy_recovery_points',
    'legacy_backup_roots',
    'recovery_migration_failed',
    'recovery_storage_unavailable',
    'chmod( $real, 0700 )',
    'is_link( $root )',
    'cleanup_expired',
    'DirectoryIterator',
    'An unregistered recovery directory could not be removed.',
    'An expired recovery directory could not be removed.',
    'Recovery point capacity is full',
    'wpconnector_recovery_point_index',
    'WP_Filesystem_Direct',
    "'root' => \$backup_root_kind",
    "'wpconnector-recovery'",
    "'.wpconnector-recovery'",
    'is_link( $root )',
    'return $path;',
    '$had_target = file_exists( $target_path )',
    "dirname( \\$target_path ) . DIRECTORY_SEPARATOR . '.wpconnector-restore-'",
    "dirname( \\$target_path ) . DIRECTORY_SEPARATOR . '.wpconnector-failed-'",
    'Persisted recovery restore state failed its signature readback.',

) as $needle) {
    $assert(strpos($provider, $needle) !== false, 'Recovery provider boundary missing: ' . $needle);
}
foreach (array('recovery.issue','recovery.verify','recovery.restore') as $action) {
    $assert(strpos($system, "'" . $action . "'") !== false, 'Recovery action not registered: ' . $action);
}
foreach (array(
    "'plugin.update', 'plugin', \$file",
    "'theme.update', 'theme', \$stylesheet",
) as $needle) {
    $assert(strpos($actions, $needle) !== false, 'Update handler does not verify its recovery target: ' . $needle);
}
// A bare REST request has not loaded wp-admin dependencies. Require them
// before the native filesystem, directory lookup and upgrader operations.
foreach (array('plugin_install','plugin_update','plugin_delete','theme_install','theme_update','core_update') as $method) {
    $start = strpos($actions,'public function '.$method.'(');
    $end = strpos($actions,"\n\t}",$start);
    $body = substr($actions,$start,$end-$start);
    $assert(strpos($body,"wp-admin/includes/file.php") !== false, 'REST filesystem include missing: '.$method);
    if ('theme_install' === $method) {
        $assert(strpos($body,"wp-admin/includes/theme.php") < strpos($body,'themes_api('), 'REST theme API loaded too late.');
    }
}
$assert(strpos($provider,"wp-admin/includes/file.php") < strpos($provider,"function_exists( 'get_filesystem_method' )"), 'Recovery filesystem API dependency not loaded before readiness.');
$assert(strpos($provider, 'protected_wp_content_root') === false,
    'Recovery storage must never fall back into wp-content.');
$assert(strpos($provider, "'outside-document-root-v1'") !== false && strpos($provider, 'migrate_legacy_recovery_points') !== false,
    'Recovery storage must migrate legacy points to private external storage.');
$core_start = strpos($actions, 'public function core_update(');
$core_end = strpos($actions, "\n\t}", $core_start);
$core_update = false === $core_start || false === $core_end ? '' : substr($actions, $core_start, $core_end - $core_start);
$assert('' !== $core_update && strpos($core_update, 'require_verified_recovery_point') === false
    && strpos($core_update, 'recovery_point_id') === false
    && strpos($core_update, "'rollback_supported' => false") !== false,
    'Core updates must run directly without a recovery-point requirement or backup.');
$assert(strpos($policy, "'core.update'") === false,
    'Core updates must not have a recovery restore mapping.');
$assert(strpos($system, "'recovery.restore'") !== false && strpos($provider, 'readback_verified') !== false, 'Recovery provider must expose and verify its restore action.');
foreach (array(
    "'plugin.update'                  => 'recovery.restore'",
    "'theme.update'                   => 'recovery.restore'",
) as $needle) {
    $assert(strpos($policy, $needle) !== false, 'Plugin/theme update action is not bound to recovery restore.');
}
$assert(strpos($runner, "'core.update'") !== false
    && strpos($runner, "'core.update' === \$action") !== false
    && strpos($runner, 'Management preflight failed.') !== false,
    'Core updates must retain managed confirmation and audit preflight without requiring recovery.');
$assert(strpos($runner, '$core_update_probe_invalid') !== false
    && strpos($runner, '$restore_action = null') !== false
    && strpos($runner, 'if ( null !== $restore_action )') !== false
    && strpos($runner, 'execute_with_state_guards') !== false
    && strpos($runner, 'expected_fingerprint') !== false,
    'Core updates must keep dry-run fingerprint confirmation and audit while skipping recovery snapshot creation.');
$assert(strpos($provider, "'core.update'") === false && strpos($provider, 'wpconnector_recovery_point_issue') === false, 'Recovery provider must not issue or verify Core recovery points.');
echo "Recovery point provider contract PASS: plugin/theme recovery, direct Core update and managed confirmation.\n";
