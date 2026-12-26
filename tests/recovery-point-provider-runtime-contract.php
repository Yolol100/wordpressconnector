<?php
declare(strict_types=1);

$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpconnector-recovery-runtime-' . bin2hex(random_bytes(6));
$documentRoot = $fixture . DIRECTORY_SEPARATOR . 'public';
$wordpressRoot = $documentRoot . DIRECTORY_SEPARATOR . 'wordpress';
$contentRoot = $wordpressRoot . DIRECTORY_SEPARATOR . 'wp-content';
$pluginRoot = $contentRoot . DIRECTORY_SEPARATOR . 'plugins';
$themeRoot = $contentRoot . DIRECTORY_SEPARATOR . 'themes';
foreach (array(
    $documentRoot,
    $wordpressRoot . '/wp-admin/includes',
    $wordpressRoot . '/wp-includes',
    $pluginRoot . '/demo',
    $themeRoot,
) as $directory) {
    if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create recovery runtime fixture.');
    }
}
file_put_contents($documentRoot . '/index.php', "<?php\n");
file_put_contents($wordpressRoot . '/index.php', "<?php\n");
file_put_contents($wordpressRoot . '/wp-admin/includes/file.php', "<?php\n");
file_put_contents($pluginRoot . '/demo/demo.php', "original-plugin-bytes\n");

define('ABSPATH', $wordpressRoot . DIRECTORY_SEPARATOR);
define('WP_CLI', true);
define('WP_CONTENT_DIR', $contentRoot);
define('WP_PLUGIN_DIR', $pluginRoot);
define('DAY_IN_SECONDS', 86400);
$GLOBALS['force_recovery_fallback'] = false;

// A stale CLI DOCUMENT_ROOT pointing at ABSPATH must not hide the public parent.
$_SERVER['DOCUMENT_ROOT'] = $wordpressRoot;
$GLOBALS['recovery_runtime_options'] = array();

function apply_filters($tag, $value, ...$args) {
    if ('wpconnector_recovery_temporary_root' === $tag && !empty($GLOBALS['force_recovery_fallback'])) return '/proc';
    return $value;
}
function get_option($name, $default = false) {
    return array_key_exists($name, $GLOBALS['recovery_runtime_options'])
        ? $GLOBALS['recovery_runtime_options'][$name] : $default;
}
function update_option($name, $value, $autoload = null): bool {
    $GLOBALS['recovery_runtime_options'][$name] = $value;
    return true;
}
function delete_option($name): bool {
    if (!array_key_exists($name, $GLOBALS['recovery_runtime_options'])) return false;
    unset($GLOBALS['recovery_runtime_options'][$name]);
    return true;
}
function wp_mkdir_p($path): bool {
    return is_dir($path) || mkdir($path, 0700, true);
}
function get_filesystem_method(): string { return 'direct'; }
function WP_Filesystem(): bool { return true; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value): string { return trim(strip_tags((string)$value)); }
function site_url($path = '/'): string { return 'https://recovery-runtime.example.test/wordpress' . $path; }
function trailingslashit($value): string { return rtrim($value, '/\\') . DIRECTORY_SEPARATOR; }
function wp_json_encode($value): string { return (string) json_encode($value); }
function wp_salt($scheme = 'auth'): string { return 'recovery-runtime-test-salt'; }
function get_theme_root($stylesheet = ''): string { return WP_CONTENT_DIR . '/themes'; }

final class WP_Filesystem_Direct {
    public function mkdir($path, $chmod = false, $chown = false, $chgrp = false): bool {
        return is_dir($path) || mkdir($path, is_int($chmod) ? $chmod : 0700, true);
    }
    public function chmod($path, $mode = false, $recursive = false): bool {
        return chmod($path, is_int($mode) ? $mode : 0700);
    }
    public function put_contents($path, $contents, $mode = false): bool {
        $ok = false !== file_put_contents($path, $contents);
        if ($ok && is_int($mode)) chmod($path, $mode);
        return $ok;
    }
    public function get_contents($path) { return is_file($path) ? file_get_contents($path) : false; }
    public function copy($source, $destination, $overwrite = false, $mode = false): bool {
        if (file_exists($destination) && !$overwrite) return false;
        $ok = copy($source, $destination);
        if ($ok && is_int($mode)) chmod($destination, $mode);
        return $ok;
    }
    public function move($source, $destination, $overwrite = false): bool {
        if (dirname($source) !== dirname($destination)) {
            throw new RuntimeException('Recovery quarantine move crossed filesystems.');
        }
        if (file_exists($destination) && !$overwrite) return false;
        return rename($source, $destination);
    }
    public function delete($path, $recursive = false, $type = false): bool {
        if (is_link($path) || is_file($path)) return unlink($path);
        if (is_dir($path)) return rmdir($path);
        return true;
    }
}

require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Adapters/class-recoverypointprovider.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$removeTree = static function (string $path) use (&$removeTree): void {
    if (!file_exists($path) && !is_link($path)) return;
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    foreach (new DirectoryIterator($path) as $entry) {
        if (!$entry->isDot()) $removeTree($entry->getPathname());
    }
    rmdir($path);
};

try {
    $provider = new \Webactueel\WordPressConnector\Adapters\RecoveryPointProvider();
    $reflection = new ReflectionClass($provider);
    $backupRootMethod = $reflection->getMethod('backup_root');
    $backupRootMethod->setAccessible(true);
    $externalRoot = $backupRootMethod->invoke($provider);
    $assert(is_dir($externalRoot), 'Preferred external recovery root was not created.');
    $assert(dirname($externalRoot) === realpath(sys_get_temp_dir()), 'Preferred recovery root is not in the system temporary filesystem.');
    $assert(strpos($externalRoot . DIRECTORY_SEPARATOR, rtrim(realpath($documentRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0,
        'Preferred external recovery root is inside the public document root.');
    $externalIssued = $provider->issue(array(
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('dry_run' => false));
    $externalRecord = get_option('wpconnector_recovery_point_' . $externalIssued['id'], array());
    $assert(($externalRecord['backup']['root'] ?? null) === 'outside-document-root-v1', 'Preferred external recovery record did not persist its storage-layout marker.');
    file_put_contents($pluginRoot . '/demo/demo.php', "external-updated-bytes\\n");
    $externalRestore = $provider->restore(array(
        'id' => $externalIssued['id'],
        'signature' => $externalIssued['signature'],
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('rollback_mode' => true));
    $assert(($externalRestore['readback_verified'] ?? false) === true, 'External recovery restore did not verify.');
    $assert(file_get_contents($pluginRoot . '/demo/demo.php') === "original-plugin-bytes\\n", 'External recovery restore bytes differ.');
    $cleanupMethod = $reflection->getMethod('cleanup_expired');
    $cleanupMethod->setAccessible(true);
    $expiredExternalId = bin2hex(random_bytes(16));
    $expiredExternal = $externalRoot . DIRECTORY_SEPARATOR . $expiredExternalId;
    mkdir($expiredExternal, 0700);
    file_put_contents($expiredExternal . '/expired.php', "expired-external-bytes\\n");
    $expiredExternalRecord = array(
        'id' => $expiredExternalId,
        'provider' => 'wordpress-connector-protected-copy',
        'backup' => array('path' => $expiredExternalId, 'root' => 'outside-document-root-v1'),
        'expires_at' => time() - 10,
        'state' => 'issued',
    );
    update_option('wpconnector_recovery_point_' . $expiredExternalId, $expiredExternalRecord, false);
    update_option('wpconnector_recovery_point_index', array($expiredExternalId), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($expiredExternal), 'Expired external backup files remained after cleanup.');
    $assert(null === get_option('wpconnector_recovery_point_' . $expiredExternalId, null), 'Expired external registration remained after cleanup.');
    $GLOBALS['force_recovery_fallback'] = true;
    $backupRoot = $backupRootMethod->invoke($provider);
    $assert(is_dir($backupRoot), 'wp-content fallback recovery root was not created after external storage failure.');
    $assert(dirname($backupRoot) === realpath($contentRoot . '/.wpconnector-recovery'), 'Fallback recovery root is not in the per-site wp-content directory.');
    $assert(is_file(dirname($backupRoot) . '/.htaccess') && is_file(dirname($backupRoot) . '/index.php')
        && is_file(dirname($backupRoot) . '/web.config'), 'Fallback web-server protection files were not created.');
    $assert(strpos(file_get_contents(dirname($backupRoot) . '/.htaccess'), 'Require all denied') !== false,
        'Fallback Apache denial rule is missing.');
    $assert(strpos($backupRoot . DIRECTORY_SEPARATOR, rtrim(realpath($documentRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) === 0,
        'Fallback storage should be inside wp-content for this forced-failure test.');
    $assert(strpos($backupRoot, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) === 0,
        'Fallback storage should remain within the public document tree only under explicit server-denial files.');

    $issued = $provider->issue(array(
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('dry_run' => false));
    $assert(($issued['verified'] ?? false) === true, 'New recovery point did not verify.');
    $issuedRecord = get_option('wpconnector_recovery_point_' . $issued['id'], array());
    $assert(($issuedRecord['backup']['root'] ?? null) === 'wp-content-protected-v1', 'Fallback recovery record did not persist its storage-layout marker.');
    file_put_contents($pluginRoot . '/demo/demo.php', "updated-plugin-bytes\n");
    $restored = $provider->restore(array(
        'id' => $issued['id'],
        'signature' => $issued['signature'],
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('rollback_mode' => true));
    $assert(($restored['readback_verified'] ?? false) === true, 'New-layout recovery restore did not verify readback.');
    $assert(file_get_contents($pluginRoot . '/demo/demo.php') === "original-plugin-bytes\n", 'New-layout recovery did not restore original bytes.');

    $legacyRoot = WP_CONTENT_DIR . '/wpconnector-recovery';
    if (!is_dir($legacyRoot)) mkdir($legacyRoot, 0700, true);
    $legacyId = bin2hex(random_bytes(16));
    $legacyBackup = $legacyRoot . DIRECTORY_SEPARATOR . $legacyId;
    mkdir($legacyBackup, 0700);
    file_put_contents($legacyBackup . '/demo.php', "legacy-original-bytes\n");
    file_put_contents($pluginRoot . '/demo/demo.php', "legacy-updated-bytes\n");
    $fingerprintMethod = $reflection->getMethod('directory_fingerprint');
    $fingerprintMethod->setAccessible(true);
    $fingerprint = $fingerprintMethod->invoke($provider, $legacyBackup);
    $legacyRecord = array(
        'id' => $legacyId,
        'provider' => 'wordpress-connector-protected-copy',
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
        'backup' => array('path' => $legacyId),
        'fingerprint' => $fingerprint,
        'created_at' => time(),
        'expires_at' => time() + DAY_IN_SECONDS,
        'state' => 'issued',
    );
    $signMethod = $reflection->getMethod('sign');
    $signMethod->setAccessible(true);
    $legacyRecord['signature'] = $signMethod->invoke($provider, $legacyRecord);
    update_option('wpconnector_recovery_point_' . $legacyId, $legacyRecord, false);
    update_option('wpconnector_recovery_point_index', array($legacyId), false);
    $legacyRestore = $provider->restore(array(
        'id' => $legacyId,
        'signature' => $legacyRecord['signature'],
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('rollback_mode' => true));
    $assert(($legacyRestore['readback_verified'] ?? false) === true, 'Legacy recovery point did not restore.');
    $assert(file_get_contents($pluginRoot . '/demo/demo.php') === "legacy-original-bytes\n", 'Legacy recovery restore bytes differ.');

    $cleanupMethod = $reflection->getMethod('cleanup_expired');
    $cleanupMethod->setAccessible(true);
    $expiredId = bin2hex(random_bytes(16));
    $expiredBackup = $legacyRoot . DIRECTORY_SEPARATOR . $expiredId;
    mkdir($expiredBackup, 0700);
    file_put_contents($expiredBackup . '/old.php', "expired-backup\n");
    $expiredRecord = array(
        'id' => $expiredId,
        'provider' => 'wordpress-connector-protected-copy',
        'backup' => array('path' => $expiredId),
        'expires_at' => time() - 10,
        'state' => 'issued',
    );
    update_option('wpconnector_recovery_point_' . $expiredId, $expiredRecord, false);
    update_option('wpconnector_recovery_point_index', array($expiredId), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($expiredBackup), 'Expired legacy backup files remained after cleanup.');
    $assert(null === get_option('wpconnector_recovery_point_' . $expiredId, null), 'Expired legacy registration remained after cleanup.');
    $assert(!in_array($expiredId, get_option('wpconnector_recovery_point_index', array()), true), 'Expired legacy ID remained in the recovery index.');

    $expiredFallbackId = bin2hex(random_bytes(16));
    $expiredFallback = $backupRoot . DIRECTORY_SEPARATOR . $expiredFallbackId;
    mkdir($expiredFallback, 0700);
    file_put_contents($expiredFallback . '/expired.php', "expired-fallback-bytes\\n");
    $expiredFallbackRecord = array(
        'id' => $expiredFallbackId,
        'provider' => 'wordpress-connector-protected-copy',
        'backup' => array('path' => $expiredFallbackId, 'root' => 'wp-content-protected-v1'),
        'expires_at' => time() - 10,
        'state' => 'issued',
    );
    update_option('wpconnector_recovery_point_' . $expiredFallbackId, $expiredFallbackRecord, false);
    update_option('wpconnector_recovery_point_index', array($expiredFallbackId), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($expiredFallback), 'Expired fallback backup files remained after cleanup.');
    $assert(null === get_option('wpconnector_recovery_point_' . $expiredFallbackId, null), 'Expired fallback registration remained after cleanup.');
    $assert(!in_array($expiredFallbackId, get_option('wpconnector_recovery_point_index', array()), true), 'Expired fallback ID remained in the recovery index.');

    $orphanId = bin2hex(random_bytes(16));
    $orphanDirectory = $legacyRoot . DIRECTORY_SEPARATOR . $orphanId;
    mkdir($orphanDirectory, 0700);
    file_put_contents($orphanDirectory . '/orphan.php', "orphan-bytes\n");
    update_option('wpconnector_recovery_point_index', array($orphanId), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($orphanDirectory), 'Indexed orphan backup files remained after cleanup.');
    $assert(!in_array($orphanId, get_option('wpconnector_recovery_point_index', array()), true), 'Indexed orphan ID remained after cleanup.');

    $unindexedOrphanId = bin2hex(random_bytes(16));
    $unindexedOrphan = $backupRoot . DIRECTORY_SEPARATOR . $unindexedOrphanId;
    mkdir($unindexedOrphan, 0700);
    file_put_contents($unindexedOrphan . '/orphan.php', "unindexed-orphan\n");
    update_option('wpconnector_recovery_point_index', array(), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($unindexedOrphan), 'Unindexed orphan recovery files remained after cleanup.');

    echo "PASS: CLI subdirectory recovery stays outside webroot; new and legacy restore readback; expired and orphaned backup cleanup preserves file/record/index consistency.\n";
} finally {
    $removeTree($fixture);
    if (isset($backupRoot) && is_dir($backupRoot)) $removeTree($backupRoot);
    if (isset($externalRoot) && is_dir($externalRoot)) $removeTree($externalRoot);
    if (is_dir($contentRoot . '/.wpconnector-recovery')) $removeTree($contentRoot . '/wpconnector-recovery');
}
