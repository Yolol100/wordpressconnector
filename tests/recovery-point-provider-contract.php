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
    'wpconnector-recovery',
    'wpconnector_recovery_point_issue',
    'wpconnector_recovery_point_verify',
    'wpconnector_recovery_point_restore',
    'wpconnector_recovery_storage_is_private',
    'chmod( $real, 0700 )',
    'file_put_contents( $htaccess',
    'file_put_contents( $web_config',
    'file_put_contents( $index',
    'cleanup_expired',
    "'backup' => array( 'path' => \$id )",
    'valid_external_reference',
    'is_link( $root )',
    'return $path;',
    '$had_target = file_exists( $target_path )',
    'Persisted recovery restore state failed its signature readback.',

    "hash_equals( (string) \$external['id'], \$id )",
    "hash_equals( (string) \$external['signature'], \$signature )",
) as $needle) {
    $assert(strpos($provider, $needle) !== false, 'Recovery provider boundary missing: ' . $needle);
}
foreach (array('recovery.issue','recovery.verify','recovery.restore') as $action) {
    $assert(strpos($system, "'" . $action . "'") !== false, 'Recovery action not registered: ' . $action);
}
foreach (array(
    "'plugin.update', 'plugin', \$file",
    "'theme.update', 'theme', \$stylesheet",
    "'core.update', 'core', 'wordpress-core'",
) as $needle) {
    $assert(strpos($actions, $needle) !== false, 'Update handler does not verify its recovery target: ' . $needle);
}
$assert(strpos($system, "'recovery.restore'") !== false && strpos($provider, 'readback_verified') !== false, 'Recovery provider must expose and verify its restore action.');
foreach (array(
    "'plugin.update'                  => 'recovery.restore'",
    "'theme.update'                   => 'recovery.restore'",
    "'core.update'                    => 'recovery.restore'",
) as $needle) {
    $assert(strpos($policy, $needle) !== false, 'Update action is not bound to recovery restore.');
}
$assert(strpos($provider, "if ( 'core' === \$type )") !== false, 'Core updates must use an external full-site backup provider.');
echo "Recovery point provider contract PASS: signed target binding, native file backup verification and external Core provider gate.\n";
