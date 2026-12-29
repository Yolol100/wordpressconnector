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
foreach (array($documentRoot . '/index.php', $wordpressRoot . '/index.php', $wordpressRoot . '/wp-admin/includes/file.php', $wordpressRoot . '/wp-admin/includes/plugin.php', $wordpressRoot . '/wp-admin/includes/update.php', $wordpressRoot . '/wp-admin/includes/class-wp-upgrader.php') as $fixtureFile) {
    if (false === file_put_contents($fixtureFile, "<?php\n") || !is_file($fixtureFile)) {
        throw new RuntimeException('Could not write required recovery runtime fixture file.');
    }
}
if (false === file_put_contents($pluginRoot . '/demo/demo.php', "original-plugin-bytes\n") || !is_file($pluginRoot . '/demo/demo.php')) {
    throw new RuntimeException('Could not write original plugin fixture bytes.');
}

define('ABSPATH', $wordpressRoot . DIRECTORY_SEPARATOR);
define('WP_CLI', true);
define('WP_CONTENT_DIR', $contentRoot);
define('WP_PLUGIN_DIR', $pluginRoot);
define('DAY_IN_SECONDS', 86400);
$GLOBALS['force_recovery_fallback'] = false;
$GLOBALS['fallback_temp_root'] = null;
$GLOBALS['recovery_migration_fault'] = null;

// A stale CLI DOCUMENT_ROOT pointing at ABSPATH must not hide the public parent.
$_SERVER['DOCUMENT_ROOT'] = $wordpressRoot;
$GLOBALS['recovery_runtime_options'] = array();

function apply_filters($tag, $value, ...$args) {
    if ('wpconnector_recovery_temporary_root' === $tag && !empty($GLOBALS['force_recovery_fallback'])) return $GLOBALS['fallback_temp_root'];
    return $value;
}
function get_option($name, $default = false) {
    return array_key_exists($name, $GLOBALS['recovery_runtime_options'])
        ? $GLOBALS['recovery_runtime_options'][$name] : $default;
}
function update_option($name, $value, $autoload = null): bool {
    $fault = $GLOBALS['recovery_migration_fault'] ?? null;
    if (is_array($fault) && is_array($value) && 'before_typed_record_commit' === ($fault['kind'] ?? null)
        && 'wpconnector_recovery_point_' . ($fault['id'] ?? '') === $name
        && isset($value['backup']['root'], $value['backup']['root_path'])) {
        $GLOBALS['recovery_migration_fault']['tripped'] = true;
        throw new RuntimeException('INJECTED_BEFORE_TYPED_RECORD_COMMIT');
    }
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
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function site_url($path = '/'): string { return 'https://recovery-runtime.example.test/wordpress' . $path; }
function trailingslashit($value): string { return rtrim($value, '/\\') . DIRECTORY_SEPARATOR; }
function wp_json_encode($value): string { return (string) json_encode($value); }
function get_current_user_id(): int { return 42; }
function get_plugins(): array {
    $items = array('demo/demo.php'=>array('Version'=>'1.0'));
    if (is_file(WP_PLUGIN_DIR . '/managed/managed.php')) {
        $items['managed/managed.php'] = array('Version'=>file_get_contents(WP_PLUGIN_DIR . '/managed/managed.php') === "managed-updated\n" ? '2.0' : '1.0');
    }
    return $items;
}
function get_site_transient($name) { return (object) array('response'=>array('managed/managed.php'=>(object) array('new_version'=>'2.0'))); }
function wp_update_plugins(): void {}
function wp_clean_plugins_cache($unused): void {}
function home_url($path): string { return 'https://recovery-runtime.example.test/wordpress' . $path; }
function wp_safe_remote_get($url,$args): array { return array('status'=>200,'body'=>'synthetic fixture'); }
function is_wp_error($value): bool { return false; }
function wp_remote_retrieve_response_code($value): int { return $value['status']; }
function wp_remote_retrieve_body($value): string { return $value['body']; }
class Automatic_Upgrader_Skin {}
class Plugin_Upgrader {
    public function __construct($skin) {}
    public function upgrade($file): bool {
        if ('managed/managed.php' !== $file) throw new RuntimeException('Unexpected fixture update target');
        return false !== file_put_contents(WP_PLUGIN_DIR . '/' . $file, "managed-updated\n");
    }
}
function wp_salt($scheme = 'auth'): string { return 'recovery-runtime-test-salt'; }
function get_theme_root($stylesheet = ''): string {
    return $GLOBALS['recovery_runtime_theme_roots'][$stylesheet] ?? WP_CONTENT_DIR . '/themes';
}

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
        $fault = $GLOBALS['recovery_migration_fault'] ?? null;
        if (is_array($fault) && is_string($fault['source'] ?? null)
            && 0 === strpos($path, rtrim($fault['source'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            && is_file($path) && !is_link($path)) {
            if ('before_first_legacy_delete' === ($fault['kind'] ?? null)) {
                $GLOBALS['recovery_migration_fault']['tripped'] = true;
                throw new RuntimeException('INJECTED_BEFORE_FIRST_LEGACY_DELETE');
            }
            if ('after_one_legacy_file_delete' === ($fault['kind'] ?? null)
                && 0 === (int) ($fault['deleted'] ?? 0)) {
                if (!unlink($path)) throw new RuntimeException('Could not delete the first owned legacy fixture file.');
                $GLOBALS['recovery_migration_fault']['deleted'] = 1;
                $GLOBALS['recovery_migration_fault']['tripped'] = true;
                throw new RuntimeException('INJECTED_AFTER_ONE_LEGACY_FILE_DELETE');
            }
        }
        if (is_link($path) || is_file($path)) return unlink($path);
        if (is_dir($path)) return rmdir($path);
        return true;
    }
}

require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Adapters/class-recoverypointprovider.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/Json.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Adapters/SystemAdapter.php';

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
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) return false;
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    $provider = new \Webactueel\WordPressConnector\Adapters\RecoveryPointProvider();
    $reflection = new ReflectionClass($provider);
    $backupRootMethod = $reflection->getMethod('backup_root');
    $backupRootMethod->setAccessible(true);
    $fingerprintMethod = $reflection->getMethod('directory_fingerprint');
    $fingerprintMethod->setAccessible(true);
    $signMethod = $reflection->getMethod('sign');
    $signMethod->setAccessible(true);
    $cleanupMethod = $reflection->getMethod('cleanup_expired');
    $cleanupMethod->setAccessible(true);
    $externalRoot = $backupRootMethod->invoke($provider);
    $assert(is_dir($externalRoot), 'Preferred external recovery root was not created.');
    $assert(dirname($externalRoot) === realpath(dirname($documentRoot)), 'Preferred recovery root is not in the private per-site sibling directory.');
    $assert(strpos($externalRoot . DIRECTORY_SEPARATOR, rtrim(realpath($documentRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0,
        'Preferred external recovery root is inside the public document root.');
    $externalIssued = $provider->issue(array(
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('dry_run' => false));
    $externalRecord = get_option('wpconnector_recovery_point_' . $externalIssued['id'], array());
    $assert(($externalRecord['backup']['root'] ?? null) === 'external-sibling-v1', 'Preferred external recovery record did not persist its typed storage-root ID.');
    if (false === file_put_contents($pluginRoot . '/demo/demo.php', "external-updated-bytes\n") || !is_file($pluginRoot . '/demo/demo.php')) {
        throw new RuntimeException('Could not write updated plugin fixture for external restore.');
    }
    $externalRestore = $provider->restore(array(
        'id' => $externalIssued['id'],
        'signature' => $externalIssued['signature'],
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('rollback_mode' => true));
    $assert(($externalRestore['readback_verified'] ?? false) === true, 'External recovery restore did not verify.');
    $assert(file_get_contents($pluginRoot . '/demo/demo.php') === "original-plugin-bytes\n", 'External recovery restore bytes differ.');

    // Dedicated provider runtime: actual bytes, scoped signed records, no caller secret.
    $managedTarget = $pluginRoot . '/managed/managed.php';
    mkdir(dirname($managedTarget), 0700, true);
    file_put_contents($managedTarget, "managed-original\n");
    $managedPayload = array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'managed/managed.php');
    $managedScope = array('binding' => str_repeat('a',32), 'epoch' => str_repeat('b',64), 'owner' => 42);
    $managedContext = array('management_recovery_scope' => $managedScope);
    $rejectManaged = static function (callable $call) use ($assert): void {
        try { $call(); } catch (RuntimeException $error) { return; }
        $assert(false, 'Managed recovery unexpectedly accepted an invalid state.');
    };
    $beforeManagedOptions = serialize($GLOBALS['recovery_runtime_options']);
    $rejectManaged(fn() => $provider->issue(array_replace($managedPayload, array('target'=>'managed/nonexistent.php')), $managedContext + array('dry_run'=>true)));
    $managedPreview = $provider->issue($managedPayload, $managedContext + array('dry_run' => true));
    $assert($beforeManagedOptions === serialize($GLOBALS['recovery_runtime_options']), 'Preview wrote managed recovery options.');
    $rejectManaged(fn() => $provider->issue($managedPayload, $managedContext + array('expected_prewrite_fingerprint' => str_repeat('0',64))));
    $managedIssued = $provider->issue($managedPayload, $managedContext + array('expected_prewrite_fingerprint' => $managedPreview['current_fingerprint']));
    $assert(!isset($managedIssued['signature']) && $managedIssued['backup_fingerprint'] === $managedPreview['current_fingerprint'], 'Managed opaque issue did not verify bytes.');
    $managedId = $managedIssued['recovery_id'];
    $managedRecord = $provider->managed_reference($managedId, 'plugin.update', 'plugin', 'managed/managed.php', $managedContext);
    $rejectManaged(fn() => $provider->verify($managedId, $managedRecord['signature'], 'plugin.update', 'plugin', 'managed/managed.php'));
    $wrongScope = array('management_recovery_scope' => array('binding' => str_repeat('c',32), 'epoch' => str_repeat('b',64), 'owner' => 42));
    $rejectManaged(fn() => $provider->managed_reference($managedId, 'plugin.update', 'plugin', 'managed/managed.php', $wrongScope));
    $rejectManaged(fn() => $provider->managed_reference($managedId, 'plugin.update', 'plugin', 'demo/demo.php', $managedContext));
    $restorePayload = array('id' => $managedId, 'signature' => $managedRecord['signature']) + $managedPayload;
    $rejectManaged(fn() => $provider->restore($restorePayload, $managedContext + array('rollback_mode' => true, 'dry_run' => true)));
    // Exercise the real SystemAdapter with an isolated synthetic WordPress upgrader;
    // do not manufacture the provider's successful update provenance directly.
    $managedAdapter = new \Webactueel\WordPressConnector\Adapters\SystemAdapter();
    $updatePayload = array('file'=>'managed/managed.php','expected_target_version'=>'2.0','recovery_point_id'=>$managedId,'recovery_point_signature'=>$managedRecord['signature']);
    $updatePreview = $managedAdapter->plugin_update($updatePayload,$managedContext + array('dry_run'=>true));
    $rejectManaged(fn() => $managedAdapter->plugin_update($updatePayload,$managedContext + array('expected_prewrite_fingerprint'=>str_repeat('0',64))));
    $updated = $managedAdapter->plugin_update($updatePayload,$managedContext + array('expected_prewrite_fingerprint'=>$updatePreview['current_fingerprint'],'request_id'=>'management-exec-' . str_repeat('d',32)));
    $assert($updated['installed_version']==='2.0' && $updated['readback_verified']===true && $updated['backup_fingerprint']===$managedIssued['backup_fingerprint'],'Native managed plugin update readback invalid');
    $updatedHash = $updated['target_fingerprint'];
    $assert($updatedHash !== $managedIssued['backup_fingerprint'], 'Update did not change fixture bytes.');
    $managedRecord = $provider->managed_reference($managedId, 'plugin.update', 'plugin', 'managed/managed.php', $managedContext);
    $restorePayload['signature'] = $managedRecord['signature'];
    $restoreContext = $managedContext + array('rollback_mode' => true);
    $restorePreview = $provider->restore($restorePayload, $restoreContext + array('dry_run' => true));
    $assert($restorePreview['current_fingerprint'] === $updatedHash, 'Restore preview did not bind updated bytes.');
    file_put_contents($managedTarget, "managed-tampered\n");
    $rejectManaged(fn() => $provider->restore($restorePayload, $restoreContext + array('expected_prewrite_fingerprint' => $updatedHash)));
    file_put_contents($managedTarget, "managed-updated\n");
    $managedRestored = $managedAdapter->recovery_restore($restorePayload, $restoreContext + array('expected_prewrite_fingerprint' => $updatedHash));
    $assert($managedRestored['health_verified'] === true && $managedRestored['readback_verified'] === true && get_plugins()['managed/managed.php']['Version'] === '1.0' && $managedRestored['restored_fingerprint'] === $managedIssued['backup_fingerprint'] && file_get_contents($managedTarget) === "managed-original\n", 'Managed restore did not recover exact original bytes.');
    $rejectManaged(fn() => $provider->restore($restorePayload, $restoreContext + array('expected_prewrite_fingerprint' => $updatedHash)));
    echo "PASS dedicated recovery issue/native adapter update/synthetic installer/restore exact bytes + negatives\n";

    // Force the preferred root unavailable, then make it available again. The
    // record must keep using the temporary root selected at issue time.
    $removeTree($externalRoot);
    delete_option('wpconnector_recovery_point_' . $externalIssued['id']);
    update_option('wpconnector_recovery_point_index', array(), false);
    $fallbackTempParent = $fixture . '/temporary-root';
    if (!mkdir($fallbackTempParent, 0700) || !is_dir($fallbackTempParent)) {
        throw new RuntimeException('Could not create temporary fallback parent fixture.');
    }
    $GLOBALS['fallback_temp_root'] = $fallbackTempParent;
    $siteIdentity = 'https://recovery-runtime.example.test/wordpress';
    $preferredBlocker = dirname(realpath($documentRoot)) . DIRECTORY_SEPARATOR . '.wpconnector-recovery-' . hash('sha256', $siteIdentity);
    if (false === file_put_contents($preferredBlocker, 'block preferred recovery root') || !is_file($preferredBlocker)) {
        throw new RuntimeException('Could not block the preferred recovery root for fallback test.');
    }
    $GLOBALS['force_recovery_fallback'] = true;
    $fallbackIssued = $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
    $fallbackRecord = get_option('wpconnector_recovery_point_' . $fallbackIssued['id'], array());
    $assert(($fallbackRecord['backup']['root'] ?? null) === 'external-temporary-v1', 'Fallback recovery record did not pin the temporary external root.');
    $fallbackBackup = $fallbackTempParent . DIRECTORY_SEPARATOR . 'wpconnector-recovery-' . hash('sha256', $siteIdentity) . DIRECTORY_SEPARATOR . $fallbackIssued['id'];
    $assert(is_dir($fallbackBackup), 'Fallback snapshot was not created in its recorded temporary root.');
    $fallbackRoot = dirname($fallbackBackup);
    $assert(($fallbackRecord['backup']['root_path'] ?? null) === realpath($fallbackRoot)
        && 0700 === (fileperms($fallbackRoot) & 0777)
        && strpos($fallbackRoot . DIRECTORY_SEPARATOR, rtrim(realpath($documentRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0,
        'Fallback external root was not pinned, private or outside the webroot.');
    if (!unlink($preferredBlocker)) {
        throw new RuntimeException('Could not make the preferred recovery root available again.');
    }
    $GLOBALS['force_recovery_fallback'] = false;
    $preferredReturned = $backupRootMethod->invoke($provider);
    $assert(strpos($preferredReturned, '.wpconnector-recovery-') !== false, 'Preferred recovery root did not return for the location-pinning test.');
    $duplicatePath = $preferredReturned . DIRECTORY_SEPARATOR . $fallbackIssued['id'];
    if (!symlink($fallbackBackup, $duplicatePath)) {
        throw new RuntimeException('Could not create duplicate-root symlink fixture.');
    }
    $ambiguousRootRejected = false;
    try {
        $provider->verify($fallbackIssued['id'], $fallbackIssued['signature'], 'plugin.update', 'plugin', 'demo/demo.php');
    } catch (RuntimeException $error) { $ambiguousRootRejected = true; }
    $assert($ambiguousRootRejected, 'Recovery verification accepted a second-root symbolic-link alias.');
    if (!unlink($duplicatePath)) {
        throw new RuntimeException('Could not remove duplicate-root symlink fixture.');
    }
    $provider->verify($fallbackIssued['id'], $fallbackIssued['signature'], 'plugin.update', 'plugin', 'demo/demo.php');
    if (false === file_put_contents($pluginRoot . '/demo/demo.php', "fallback-updated-bytes\n") || !is_file($pluginRoot . '/demo/demo.php')) {
        throw new RuntimeException('Could not write updated plugin fixture for fallback restore.');
    }
    $fallbackRestore = $provider->restore(array(
        'id' => $fallbackIssued['id'],
        'signature' => $fallbackIssued['signature'],
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('rollback_mode' => true));
    $assert(($fallbackRestore['readback_verified'] ?? false) === true, 'Temporary-root fallback recovery restore did not verify after preferred storage returned.');
    $assert(file_get_contents($pluginRoot . '/demo/demo.php') === "original-plugin-bytes\n", 'Pinned temporary-root restore bytes differ.');
    $fallbackRecord = get_option('wpconnector_recovery_point_' . $fallbackIssued['id'], array());
    $fallbackRecord['expires_at'] = time() - 10;
    unset($fallbackRecord['signature']);
    $fallbackRecord['signature'] = $signMethod->invoke($provider, $fallbackRecord);
    update_option('wpconnector_recovery_point_' . $fallbackIssued['id'], $fallbackRecord, false);
    update_option('wpconnector_recovery_point_index', array($fallbackIssued['id']), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($fallbackBackup)
        && null === get_option('wpconnector_recovery_point_' . $fallbackIssued['id'], null)
        && !in_array($fallbackIssued['id'], get_option('wpconnector_recovery_point_index', array()), true),
        'Expiry cleanup did not use the recorded temporary root after the preferred root returned.');

    $expiredExternalId = bin2hex(random_bytes(16));
    $expiredExternal = $externalRoot . DIRECTORY_SEPARATOR . $expiredExternalId;
    if (!mkdir($expiredExternal, 0700) || !is_dir($expiredExternal)) {
        throw new RuntimeException('Could not create expired external snapshot directory.');
    }
    if (false === file_put_contents($expiredExternal . '/expired.php', "expired-external-bytes\\n") || !is_file($expiredExternal . '/expired.php')) {
        throw new RuntimeException('Could not create expired external snapshot fixture.');
    }
    $expiredExternalRecord = array(
        'id' => $expiredExternalId,
        'provider' => 'wordpress-connector-protected-copy',
        'backup' => array('path' => $expiredExternalId, 'root' => 'external-sibling-v1'),
        'expires_at' => time() - 10,
        'state' => 'issued',
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
        'created_at' => time() - DAY_IN_SECONDS,
        'fingerprint' => $fingerprintMethod->invoke($provider, $expiredExternal),
    );
    $expiredExternalRecord['signature'] = $signMethod->invoke($provider, $expiredExternalRecord);
    update_option('wpconnector_recovery_point_' . $expiredExternalId, $expiredExternalRecord, false);
    update_option('wpconnector_recovery_point_index', array($expiredExternalId), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($expiredExternal), 'Expired external backup files remained after cleanup.');
    $assert(null === get_option('wpconnector_recovery_point_' . $expiredExternalId, null), 'Expired external registration remained after cleanup.');
    $legacyRoot = WP_CONTENT_DIR . '/wpconnector-recovery';
    if (!is_dir($legacyRoot) && (!mkdir($legacyRoot, 0700, true) || !is_dir($legacyRoot))) {
        throw new RuntimeException('Could not create legacy recovery root fixture.');
    }
    $legacyId = bin2hex(random_bytes(16));
    $legacyBackup = $legacyRoot . DIRECTORY_SEPARATOR . $legacyId;
    if (!mkdir($legacyBackup, 0700) || !is_dir($legacyBackup)) {
        throw new RuntimeException('Could not create legacy backup fixture directory.');
    }
    if (false === file_put_contents($legacyBackup . '/demo.php', "legacy-original-bytes\n") || !is_file($legacyBackup . '/demo.php')) {
        throw new RuntimeException('Could not create original legacy recovery fixture.');
    }
    if (false === file_put_contents($pluginRoot . '/demo/demo.php', "legacy-updated-bytes\n") || !is_file($pluginRoot . '/demo/demo.php')) {
        throw new RuntimeException('Could not create updated plugin fixture for legacy restore.');
    }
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
    $legacyRecord['signature'] = $signMethod->invoke($provider, $legacyRecord);
    $legacyOriginalSignature = $legacyRecord['signature'];
    update_option('wpconnector_recovery_point_' . $legacyId, $legacyRecord, false);
    update_option('wpconnector_recovery_point_index', array($legacyId), false);
    $beforeReadOnlyVerify = $GLOBALS['recovery_runtime_options'];
    $beforeReadOnlyRoot = file_exists($legacyBackup);
    $beforeExternalStats = stat($externalRoot);
    $legacyVerifiedBeforeMigration = $provider->verify($legacyId, $legacyOriginalSignature, 'plugin.update', 'plugin', 'demo/demo.php');
    $assert(($legacyVerifiedBeforeMigration['signature'] ?? null) === $legacyOriginalSignature, 'Read-only verification changed the original legacy signature.');
    $afterExternalStats = stat($externalRoot);
    $assert($GLOBALS['recovery_runtime_options'] === $beforeReadOnlyVerify && file_exists($legacyBackup) === $beforeReadOnlyRoot
        && $beforeExternalStats['mode'] === $afterExternalStats['mode'] && $beforeExternalStats['mtime'] === $afterExternalStats['mtime'],
        'Read-only legacy verification changed recovery metadata or files.');
    $systemAdapter = new \Webactueel\WordPressConnector\Adapters\SystemAdapter();
    $systemAdapter->recovery_verify(array(
        'id' => $legacyId,
        'signature' => $legacyOriginalSignature,
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('dry_run' => true));
    $assert($GLOBALS['recovery_runtime_options'] === $beforeReadOnlyVerify && file_exists($legacyBackup),
        'Dry-run recovery.verify changed legacy recovery state.');
    $invalidRejected = false;
    try {
        $provider->verify($legacyId, str_repeat('0', 64), 'plugin.update', 'plugin', 'demo/demo.php');
    } catch (RuntimeException $error) { $invalidRejected = true; }
    $unknownRejected = false;
    try {
        $provider->verify(str_repeat('a', 32), str_repeat('b', 64), 'plugin.update', 'plugin', 'demo/demo.php');
    } catch (RuntimeException $error) { $unknownRejected = true; }
    $wrongScopeRejected = false;
    try {
        $provider->verify($legacyId, $legacyOriginalSignature, 'plugin.update', 'plugin', 'other/other.php');
    } catch (RuntimeException $error) { $wrongScopeRejected = true; }
    $assert($invalidRejected && $unknownRejected && $wrongScopeRejected
        && $GLOBALS['recovery_runtime_options'] === $beforeReadOnlyVerify && file_exists($legacyBackup),
        'Invalid-signature or unknown-ID verification mutated legacy recovery state.');
    $migrateMethod = $reflection->getMethod('migrate_legacy_recovery_points');
    $migrateMethod->setAccessible(true);
    $migrateMethod->invoke($provider);
    $migratedRoot = $backupRootMethod->invoke($provider);
    $migratedBackup = $migratedRoot . DIRECTORY_SEPARATOR . $legacyId;
    $migratedRecord = get_option('wpconnector_recovery_point_' . $legacyId, array());
    $assert(is_dir($migratedBackup), 'Legacy recovery point was not copied to private external storage.');
    $assert(!file_exists($legacyBackup), 'Legacy webroot recovery copy remained after migration.');
    $assert(($migratedRecord['backup']['root'] ?? null) === 'external-sibling-v1', 'Migrated recovery record did not receive the typed external storage-root ID.');
    $assert(hash_equals($fingerprint, $fingerprintMethod->invoke($provider, $migratedBackup)), 'Migrated legacy recovery bytes changed.');
    $legacyVerifiedAfterMigration = $provider->verify($legacyId, $legacyOriginalSignature, 'plugin.update', 'plugin', 'demo/demo.php');
    $assert(($legacyVerifiedAfterMigration['legacy_signature'] ?? null) === $legacyOriginalSignature, 'Original legacy signature was not retained after migration.');
    $legacyRestore = $provider->restore(array(
        'id' => $legacyId,
        'signature' => $legacyOriginalSignature,
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('rollback_mode' => true));
    $assert(($legacyRestore['readback_verified'] ?? false) === true, 'Legacy recovery point did not restore.');
    $assert(file_get_contents($pluginRoot . '/demo/demo.php') === "legacy-original-bytes\n", 'Legacy recovery restore bytes differ.');

    $restoredLegacyId = bin2hex(random_bytes(16));
    $restoredLegacyBackup = $legacyRoot . DIRECTORY_SEPARATOR . $restoredLegacyId;
    if (!mkdir($restoredLegacyBackup, 0700) || !is_dir($restoredLegacyBackup)) {
        throw new RuntimeException('Could not create consumed legacy backup fixture directory.');
    }
    if (false === file_put_contents($restoredLegacyBackup . '/demo.php', "already-restored-bytes\n") || !is_file($restoredLegacyBackup . '/demo.php')) {
        throw new RuntimeException('Could not write consumed legacy backup fixture.');
    }
    $restoredLegacyRecord = array(
        'id' => $restoredLegacyId,
        'provider' => 'wordpress-connector-protected-copy',
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
        'backup' => array('path' => $restoredLegacyId),
        'fingerprint' => $fingerprintMethod->invoke($provider, $restoredLegacyBackup),
        'created_at' => time() - 10,
        'expires_at' => time() + DAY_IN_SECONDS,
        'state' => 'restored',
    );
    $restoredLegacyRecord['signature'] = $signMethod->invoke($provider, $restoredLegacyRecord);
    update_option('wpconnector_recovery_point_' . $restoredLegacyId, $restoredLegacyRecord, false);
    update_option('wpconnector_recovery_point_index', array($restoredLegacyId), false);
    $issueAfterConsumedLegacy = $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
    $assert(!file_exists($restoredLegacyBackup)
        && null === get_option('wpconnector_recovery_point_' . $restoredLegacyId, null)
        && !in_array($restoredLegacyId, get_option('wpconnector_recovery_point_index', array()), true),
        'Authenticated consumed legacy snapshot, metadata and index entry were not safely retired.');
    $assert(!empty($issueAfterConsumedLegacy['verified']), 'A consumed legacy snapshot blocked a new recovery issue.');

    $validLegacyId = bin2hex(random_bytes(16));
    $validLegacyBackup = $legacyRoot . DIRECTORY_SEPARATOR . $validLegacyId;
    if (!mkdir($validLegacyBackup, 0700) || !is_dir($validLegacyBackup)) {
        throw new RuntimeException('Could not create valid legacy rollback fixture.');
    }
    if (false === file_put_contents($validLegacyBackup . '/demo.php', "valid-legacy-rollback\n") || !is_file($validLegacyBackup . '/demo.php')) {
        throw new RuntimeException('Could not write valid legacy rollback fixture.');
    }
    $validLegacyRecord = array(
        'id' => $validLegacyId,
        'provider' => 'wordpress-connector-protected-copy',
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
        'backup' => array('path' => $validLegacyId),
        'fingerprint' => $fingerprintMethod->invoke($provider, $validLegacyBackup),
        'created_at' => time() - 10,
        'expires_at' => time() + DAY_IN_SECONDS,
        'state' => 'issued',
    );
    $validLegacyRecord['signature'] = $signMethod->invoke($provider, $validLegacyRecord);
    update_option('wpconnector_recovery_point_' . $validLegacyId, $validLegacyRecord, false);

    $expiredPeerId = bin2hex(random_bytes(16));
    $expiredPeerBackup = $legacyRoot . DIRECTORY_SEPARATOR . $expiredPeerId;
    if (!mkdir($expiredPeerBackup, 0700) || !is_dir($expiredPeerBackup)) {
        throw new RuntimeException('Could not create expired legacy peer fixture.');
    }
    if (false === file_put_contents($expiredPeerBackup . '/expired.php', "expired-legacy-peer\n") || !is_file($expiredPeerBackup . '/expired.php')) {
        throw new RuntimeException('Could not write expired legacy peer fixture.');
    }
    $expiredPeerRecord = array(
        'id' => $expiredPeerId,
        'provider' => 'wordpress-connector-protected-copy',
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
        'backup' => array('path' => $expiredPeerId),
        'fingerprint' => $fingerprintMethod->invoke($provider, $expiredPeerBackup),
        'created_at' => time() - DAY_IN_SECONDS,
        'expires_at' => time() - 10,
        'state' => 'issued',
    );
    $expiredPeerRecord['signature'] = $signMethod->invoke($provider, $expiredPeerRecord);
    update_option('wpconnector_recovery_point_' . $expiredPeerId, $expiredPeerRecord, false);
    update_option('wpconnector_recovery_point_index', array($validLegacyId, $expiredPeerId), false);
    if (false === file_put_contents($pluginRoot . '/demo/demo.php', "updated-before-legacy-rollback\n") || !is_file($pluginRoot . '/demo/demo.php')) {
        throw new RuntimeException('Could not write updated bytes before legacy rollback.');
    }
    $validLegacyRestore = $provider->restore(array(
        'id' => $validLegacyId,
        'signature' => $validLegacyRecord['signature'],
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
    ), array('rollback_mode' => true));
    $assert(!empty($validLegacyRestore['readback_verified'])
        && file_get_contents($pluginRoot . '/demo/demo.php') === "valid-legacy-rollback\n",
        'Expired legacy peer blocked restore of a valid legacy recovery point.');
    $assert(!file_exists($expiredPeerBackup)
        && null === get_option('wpconnector_recovery_point_' . $expiredPeerId, null),
        'Expired legacy peer was not retired before valid rollback migration.');

    $customThemeRoot = $contentRoot . '/themes/custom';
    $customThemePath = $customThemeRoot . '/extra-theme';
    if (!mkdir($customThemePath, 0700, true) || !is_dir($customThemePath)) {
        throw new RuntimeException('Could not create additional registered theme root fixture.');
    }
    if (false === file_put_contents($customThemePath . '/style.css', "original-custom-theme\n") || !is_file($customThemePath . '/style.css')) {
        throw new RuntimeException('Could not write additional theme fixture.');
    }
    $GLOBALS['recovery_runtime_theme_roots'] = array('extra-theme' => $customThemeRoot);
    $customThemeIssued = $provider->issue(array('action' => 'theme.update', 'type' => 'theme', 'target' => 'extra-theme'), array('dry_run' => false));
    if (false === file_put_contents($customThemePath . '/style.css', "updated-custom-theme\n") || !is_file($customThemePath . '/style.css')) {
        throw new RuntimeException('Could not write updated additional theme fixture.');
    }
    $customThemeRestore = $provider->restore(array(
        'id' => $customThemeIssued['id'],
        'signature' => $customThemeIssued['signature'],
        'action' => 'theme.update',
        'type' => 'theme',
        'target' => 'extra-theme',
    ), array('rollback_mode' => true));
    $assert(!empty($customThemeRestore['readback_verified'])
        && file_get_contents($customThemePath . '/style.css') === "original-custom-theme\n",
        'Additional registered theme root was not restored.');
    $assert(!file_exists($customThemeRoot . '/.wpconnector-restore-' . $customThemeIssued['id']),
        'Successful restore left its quarantine directory in an additional registered theme root.');

    $cleanupMethod = $reflection->getMethod('cleanup_expired');
    $cleanupMethod->setAccessible(true);
    $expiredId = bin2hex(random_bytes(16));
    $expiredBackup = $legacyRoot . DIRECTORY_SEPARATOR . $expiredId;
    if (!mkdir($expiredBackup, 0700) || !is_dir($expiredBackup)) {
        throw new RuntimeException('Could not create expired legacy backup directory.');
    }
    if (false === file_put_contents($expiredBackup . '/old.php', "expired-backup\n") || !is_file($expiredBackup . '/old.php')) {
        throw new RuntimeException('Could not write expired legacy backup fixture.');
    }
    $expiredRecord = array(
        'id' => $expiredId,
        'provider' => 'wordpress-connector-protected-copy',
        'backup' => array('path' => $expiredId),
        'expires_at' => time() - 10,
        'state' => 'issued',
    );
    $expiredRecord['action'] = 'plugin.update';
    $expiredRecord['type'] = 'plugin';
    $expiredRecord['target'] = 'demo/demo.php';
    $expiredRecord['fingerprint'] = $fingerprintMethod->invoke($provider, $expiredBackup);
    $expiredRecord['created_at'] = time();
    $expiredRecord['signature'] = $signMethod->invoke($provider, $expiredRecord);
    update_option('wpconnector_recovery_point_' . $expiredId, $expiredRecord, false);
    update_option('wpconnector_recovery_point_index', array($expiredId), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($expiredBackup), 'Expired legacy backup files remained after cleanup.');
    $assert(null === get_option('wpconnector_recovery_point_' . $expiredId, null), 'Expired legacy registration remained after cleanup.');
    $assert(!in_array($expiredId, get_option('wpconnector_recovery_point_index', array()), true), 'Expired legacy ID remained in the recovery index.');

    $expiredAbsentId = bin2hex(random_bytes(16));
    $expiredAbsentRecord = array(
        'id' => $expiredAbsentId,
        'provider' => 'wordpress-connector-protected-copy',
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
        'backup' => array('path' => $expiredAbsentId),
        'fingerprint' => $fingerprint,
        'created_at' => time() - DAY_IN_SECONDS,
        'expires_at' => time() - 10,
        'state' => 'issued',
    );
    $expiredAbsentRecord['signature'] = $signMethod->invoke($provider, $expiredAbsentRecord);
    update_option('wpconnector_recovery_point_' . $expiredAbsentId, $expiredAbsentRecord, false);
    update_option('wpconnector_recovery_point_index', array($expiredAbsentId), false);
    $afterAbsentCleanup = $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
    $assert(null === get_option('wpconnector_recovery_point_' . $expiredAbsentId, null)
        && !in_array($expiredAbsentId, get_option('wpconnector_recovery_point_index', array()), true),
        'Expired record with an already absent snapshot was not safely retired.');
    $assert(is_array($afterAbsentCleanup) && !empty($afterAbsentCleanup['verified']),
        'A missing expired snapshot prevented issuing the next recovery point.');

    $tamperedExpiredId = bin2hex(random_bytes(16));
    $tamperedExpiredRecord = array(
        'id' => $tamperedExpiredId,
        'provider' => 'wordpress-connector-protected-copy',
        'action' => 'plugin.update',
        'type' => 'plugin',
        'target' => 'demo/demo.php',
        'backup' => array('path' => $tamperedExpiredId, 'root' => 'external-sibling-v1'),
        'fingerprint' => $fingerprint,
        'created_at' => time() - DAY_IN_SECONDS,
        'expires_at' => time() - 10,
        'state' => 'issued',
    );
    $tamperedExpiredRecord['signature'] = $signMethod->invoke($provider, $tamperedExpiredRecord);
    $tamperedExpiredRecord['target'] = 'other/other.php';
    update_option('wpconnector_recovery_point_' . $tamperedExpiredId, $tamperedExpiredRecord, false);
    update_option('wpconnector_recovery_point_index', array($tamperedExpiredId), false);
    $tamperedExpiredRejected = false;
    try {
        $cleanupMethod->invoke($provider);
    } catch (RuntimeException $error) { $tamperedExpiredRejected = true; }
    $assert($tamperedExpiredRejected
        && get_option('wpconnector_recovery_point_' . $tamperedExpiredId, null) === $tamperedExpiredRecord
        && in_array($tamperedExpiredId, get_option('wpconnector_recovery_point_index', array()), true),
        'Cleanup removed metadata/index for a tampered expired record instead of failing closed.');

    $orphanId = bin2hex(random_bytes(16));
    $orphanDirectory = $externalRoot . DIRECTORY_SEPARATOR . $orphanId;
    if (!mkdir($orphanDirectory, 0700) || !is_dir($orphanDirectory)) {
        throw new RuntimeException('Could not create indexed orphan fixture.');
    }
    if (false === file_put_contents($orphanDirectory . '/orphan.php', "orphan-bytes\n") || !is_file($orphanDirectory . '/orphan.php')) {
        throw new RuntimeException('Could not write indexed orphan fixture.');
    }
    update_option('wpconnector_recovery_point_index', array($orphanId), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($orphanDirectory), 'Indexed orphan backup files remained after cleanup.');
    $assert(!in_array($orphanId, get_option('wpconnector_recovery_point_index', array()), true), 'Indexed orphan ID remained after cleanup.');

    $unownedLegacyId = bin2hex(random_bytes(16));
    $unownedLegacyDirectory = $legacyRoot . DIRECTORY_SEPARATOR . $unownedLegacyId;
    if (!mkdir($unownedLegacyDirectory, 0700) || !is_dir($unownedLegacyDirectory)) {
        throw new RuntimeException('Could not create unowned shared legacy fixture directory.');
    }
    if (false === file_put_contents($unownedLegacyDirectory . '/other-site.php', "other-site-recovery-bytes\n") || !is_file($unownedLegacyDirectory . '/other-site.php')) {
        throw new RuntimeException('Could not write unowned shared legacy fixture.');
    }
    update_option('wpconnector_recovery_point_index', array($unownedLegacyId), false);
    $cleanupMethod->invoke($provider);
    $assert(is_dir($unownedLegacyDirectory), 'Cleanup deleted an unowned snapshot from the shared legacy root.');
    $assert(!in_array($unownedLegacyId, get_option('wpconnector_recovery_point_index', array()), true), 'Unowned shared legacy ID remained in the current-site index.');

    $unindexedOrphanId = bin2hex(random_bytes(16));
    $unindexedOrphan = $externalRoot . DIRECTORY_SEPARATOR . $unindexedOrphanId;
    if (!mkdir($unindexedOrphan, 0700) || !is_dir($unindexedOrphan)) {
        throw new RuntimeException('Could not create unindexed orphan inside the resolved safe recovery root.');
    }
    if (false === file_put_contents($unindexedOrphan . '/orphan.php', "unindexed-orphan\n") || !is_file($unindexedOrphan . '/orphan.php')) {
        throw new RuntimeException('Could not write unindexed orphan fixture inside the resolved safe recovery root.');
    }
    update_option('wpconnector_recovery_point_index', array(), false);
    $cleanupMethod->invoke($provider);
    $assert(!file_exists($unindexedOrphan), 'Unindexed orphan recovery files remained after cleanup.');

    $crashFailures = array();
    $runCrashRecovery = static function (string $case, string $mode = 'retry') use (&$provider, $fixture, $externalRoot, $removeTree, $assert, $fingerprintMethod, $signMethod): bool {
        $GLOBALS['recovery_runtime_options'] = array();
        $GLOBALS['recovery_migration_fault'] = null;
        $GLOBALS['force_recovery_fallback'] = true;
        $legacyRoot = WP_CONTENT_DIR . '/wpconnector-recovery';
        $removeTree($legacyRoot);
        $removeTree(WP_CONTENT_DIR . '/.wpconnector-recovery');
        $removeTree($externalRoot);
        if (!mkdir($legacyRoot, 0700, true)) throw new RuntimeException('Could not create isolated crash-recovery legacy root.');

        $id = bin2hex(random_bytes(16));
        $source = $legacyRoot . DIRECTORY_SEPARATOR . $id;
        if (!mkdir($source, 0700)) throw new RuntimeException('Could not create isolated crash-recovery source.');
        $originalFiles = array('first.php' => "owned-first-{$case}\n", 'second.php' => "owned-second-{$case}\n");
        foreach ($originalFiles as $name => $bytes) {
            if (false === file_put_contents($source . DIRECTORY_SEPARATOR . $name, $bytes) || !is_file($source . DIRECTORY_SEPARATOR . $name)) {
                throw new RuntimeException('Could not write a two-file crash-recovery source fixture.');
            }
        }
        $fingerprint = $fingerprintMethod->invoke($provider, $source);
        $legacyRecord = array(
            'id' => $id,
            'provider' => 'wordpress-connector-protected-copy',
            'action' => 'plugin.update',
            'type' => 'plugin',
            'target' => 'demo/demo.php',
            'backup' => array('path' => $id),
            'fingerprint' => $fingerprint,
            'created_at' => time(),
            'expires_at' => time() + ('expire-after-commit' === $mode ? 2 : DAY_IN_SECONDS),
            'state' => 'issued',
        );
        $legacyRecord['signature'] = $signMethod->invoke($provider, $legacyRecord);
        $originalSignature = $legacyRecord['signature'];
        update_option('wpconnector_recovery_point_' . $id, $legacyRecord, false);
        update_option('wpconnector_recovery_point_index', array($id), false);

        $fallbackParent = $fixture . '/migration-fallback-' . $case;
        $removeTree($fallbackParent);
        if (!mkdir($fallbackParent, 0700, true)) throw new RuntimeException('Could not create isolated fallback parent.');
        $GLOBALS['fallback_temp_root'] = $fallbackParent;
        $preferredBlocker = $externalRoot;
        if (false === file_put_contents($preferredBlocker, 'block preferred root during recovery migration')) {
            throw new RuntimeException('Could not block the preferred root for crash recovery migration.');
        }
        $siteIdentity = 'https://recovery-runtime.example.test/wordpress';
        $fallbackRoot = $fallbackParent . DIRECTORY_SEPARATOR . 'wpconnector-recovery-' . hash('sha256', $siteIdentity);
        $externalCopy = $fallbackRoot . DIRECTORY_SEPARATOR . $id;
        $markerByCase = array(
            'A' => 'INJECTED_BEFORE_TYPED_RECORD_COMMIT',
            'B' => 'INJECTED_BEFORE_FIRST_LEGACY_DELETE',
            'C' => 'INJECTED_AFTER_ONE_LEGACY_FILE_DELETE',
        );
        $faultKindByCase = array(
            'A' => 'before_typed_record_commit',
            'B' => 'before_first_legacy_delete',
            'C' => 'after_one_legacy_file_delete',
        );
        if ('partial-copy' === $mode) {
            if (!mkdir($externalCopy, 0700, true) || !copy($source . '/first.php', $externalCopy . '/first.php')) {
                throw new RuntimeException('Could not create a partial-copy crash fixture.');
            }
            $sourceFingerprint = $fingerprintMethod->invoke($provider, $source);
            $issue = null;
            $partialError = null;
            try {
                $issue = $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
            } catch (RuntimeException $error) {
                $partialError = $error->getMessage();
            }
            $record = get_option('wpconnector_recovery_point_' . $id, null);
            $partialRecovered = is_array($issue) && !empty($issue['verified']) && !file_exists($source)
                && is_array($record) && ($record['backup']['root'] ?? null) === 'external-temporary-v1'
                && ($record['backup']['root_path'] ?? null) === realpath($fallbackRoot)
                && ($record['legacy_signature'] ?? null) === $originalSignature
                && hash_equals($sourceFingerprint, $fingerprintMethod->invoke($provider, $externalCopy))
                && is_array($record['migration_manifest'] ?? null);
            if ($partialRecovered) {
                $provider->verify($id, $originalSignature, 'plugin.update', 'plugin', 'demo/demo.php');
                $restore = $provider->restore(array('id' => $id, 'signature' => $originalSignature, 'action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('rollback_mode' => true));
                $partialRecovered = !empty($restore['readback_verified']);
            }
            echo ($partialRecovered ? 'PASS' : 'FAIL') . ' crash-recovery-partial-copy'
                . ($partialError ? ': ' . $partialError : '') . "\n";
            $GLOBALS['recovery_migration_fault'] = null;
            $GLOBALS['force_recovery_fallback'] = false;
            return $partialRecovered;
        }
        $GLOBALS['recovery_migration_fault'] = array('kind' => $faultKindByCase[$case], 'id' => $id, 'source' => $source, 'deleted' => 0);
        $injected = false;
        try {
            $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== $markerByCase[$case]) throw $error;
            $injected = true;
        } finally {
            $faultTripped = !empty($GLOBALS['recovery_migration_fault']['tripped']);
            $GLOBALS['recovery_migration_fault'] = null;
        }
        $assert($injected && $faultTripped, 'The exact requested migration crash point was not injected for case ' . $case . '.');
        $assert(is_dir($externalCopy) && hash_equals($fingerprint, $fingerprintMethod->invoke($provider, $externalCopy)),
            'The fallback copy was not complete and exact after the injected crash in case ' . $case . '.');
        $sourceAfterCrash = is_dir($source) ? array_values(array_diff(scandir($source), array('.', '..'))) : array();
        sort($sourceAfterCrash);
        $committedMetadata = get_option('wpconnector_recovery_point_' . $id, null);
        $copyStatBefore = stat($externalCopy);

        if ('expire-after-commit' === $mode) {
            $expiredRecord = get_option('wpconnector_recovery_point_' . $id, null);
            if (!is_array($expiredRecord) || !isset($expiredRecord['legacy_signature'], $expiredRecord['migration_manifest'])) {
                throw new RuntimeException('Case B did not retain authenticated typed migration metadata before expiry.');
            }
            sleep(3);
            $expiredIssue = null;
            $expiredError = null;
            try {
                $expiredIssue = $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
            } catch (RuntimeException $error) {
                $expiredError = $error->getMessage();
            }
            $expiredCleanupPassed = is_array($expiredIssue) && !empty($expiredIssue['verified'])
                && !file_exists($source) && !is_link($source)
                && !file_exists($externalCopy) && !is_link($externalCopy)
                && null === get_option('wpconnector_recovery_point_' . $id, null)
                && in_array($expiredIssue['id'], get_option('wpconnector_recovery_point_index', array()), true);
            echo ($expiredCleanupPassed ? 'PASS' : 'FAIL') . ' crash-recovery-B-expire-cleanup'
                . ($expiredError ? ': ' . $expiredError : '') . "\n";
            $GLOBALS['recovery_migration_fault'] = null;
            $GLOBALS['force_recovery_fallback'] = false;
            return $expiredCleanupPassed;
        }

        if (in_array($mode, array('tamper-bytes', 'tamper-unknown-link'), true)) {
            if ('tamper-bytes' === $mode) {
                if (false === file_put_contents($source . '/first.php', "changed-after-signed-migration\n")) {
                    throw new RuntimeException('Could not alter the owned B crash-recovery source fixture.');
                }
            } else {
                if (!symlink($fixture . '/outside-owned-fixture', $source . '/unknown-link.php')) {
                    throw new RuntimeException('Could not add the C crash-recovery unknown symlink.');
                }
            }
            $tamperedSourceBefore = array();
            foreach (new DirectoryIterator($source) as $entry) {
                if (!$entry->isDot()) $tamperedSourceBefore[$entry->getFilename()] = $entry->isLink() ? 'link' : hash_file('sha256', $entry->getPathname());
            }
            ksort($tamperedSourceBefore);
            $tamperedSourceBefore = serialize($tamperedSourceBefore);
            $metadataBefore = serialize(get_option('wpconnector_recovery_point_' . $id, null));
            $indexBefore = serialize(get_option('wpconnector_recovery_point_index', array()));
            $externalBefore = hash('sha256', (string) file_get_contents($externalCopy . '/first.php') . (string) file_get_contents($externalCopy . '/second.php'));
            $copyInodeBefore = fileinode($externalCopy . '/first.php');
            $rejected = false;
            try {
                $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
            } catch (RuntimeException $error) {
                $rejected = in_array($error->getMessage(), array(
                    'Recovery migration source contains unknown or changed content.',
                    'Recovery migration manifest refuses a symbolic link.',
                ), true);
                if (!$rejected) throw $error;
            }
            $tamperedSourceAfter = array();
            foreach (new DirectoryIterator($source) as $entry) {
                if (!$entry->isDot()) $tamperedSourceAfter[$entry->getFilename()] = $entry->isLink() ? 'link' : hash_file('sha256', $entry->getPathname());
            }
            ksort($tamperedSourceAfter);
            $tamperPassed = $rejected && serialize($tamperedSourceAfter) === $tamperedSourceBefore
                && serialize(get_option('wpconnector_recovery_point_' . $id, null)) === $metadataBefore
                && serialize(get_option('wpconnector_recovery_point_index', array())) === $indexBefore
                && hash_equals($externalBefore, hash('sha256', (string) file_get_contents($externalCopy . '/first.php') . (string) file_get_contents($externalCopy . '/second.php')))
                && $copyInodeBefore === fileinode($externalCopy . '/first.php');
            echo ($tamperPassed ? 'PASS' : 'FAIL') . ' crash-recovery-' . $case . '-' . $mode . ($rejected ? '' : ': tampered source was accepted') . "\n";
            $GLOBALS['recovery_migration_fault'] = null;
            $GLOBALS['force_recovery_fallback'] = false;
            return $tamperPassed;
        }

        if ('direct' === $mode) {
            if ('A' === $case) {
                if (!unlink($preferredBlocker)) throw new RuntimeException('Could not restore the preferred root before direct case A rollback.');
                $provider = new \Webactueel\WordPressConnector\Adapters\RecoveryPointProvider();
            }
            $directRestore = null;
            $directError = null;
            try {
                $directRestore = $provider->restore(array('id' => $id, 'signature' => $originalSignature, 'action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('rollback_mode' => true));
            } catch (RuntimeException $error) {
                $directError = $error->getMessage();
            }
            $directReadback = is_array($directRestore) && !empty($directRestore['readback_verified']);
            $sourceGoneAfterDirect = !file_exists($source) && !is_link($source);
            $copyStableAfterDirect = is_dir($externalCopy) && hash_equals($fingerprint, $fingerprintMethod->invoke($provider, $externalCopy))
                && $copyStatBefore['ino'] === stat($externalCopy)['ino'];
            $restoredRecord = get_option('wpconnector_recovery_point_' . $id, null);
            $restoredStateExact = is_array($restoredRecord) && 'restored' === ($restoredRecord['state'] ?? null)
                && ($restoredRecord['backup']['root'] ?? null) === 'external-temporary-v1'
                && ($restoredRecord['backup']['root_path'] ?? null) === realpath($fallbackRoot)
                && ($restoredRecord['legacy_signature'] ?? null) === $originalSignature
                && is_array($restoredRecord['migration_manifest'] ?? null)
                && hash_equals($fingerprint, $fingerprintMethod->invoke($provider, WP_PLUGIN_DIR . '/demo'));
            $consumedOriginalRejected = false;
            if ($directReadback) {
                try {
                    $provider->verify($id, $originalSignature, 'plugin.update', 'plugin', 'demo/demo.php');
                } catch (RuntimeException $error) {
                    $consumedOriginalRejected = 'Recovery point signature, scope or expiry is invalid.' === $error->getMessage();
                    if (!$consumedOriginalRejected) throw $error;
                }
            }
            $laterIssue = null;
            $newIssueVerified = false;
            $laterIssueError = null;
            if ($directReadback) {
                try {
                    $laterIssue = $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
                    $newIssueVerified = is_array($laterIssue) && !empty($laterIssue['verified']);
                    if ($newIssueVerified) $provider->verify($laterIssue['id'], $laterIssue['signature'], 'plugin.update', 'plugin', 'demo/demo.php');
                } catch (RuntimeException $error) {
                    $laterIssueError = $error->getMessage();
                }
            }
            $directPassed = $directReadback && $sourceGoneAfterDirect && $copyStableAfterDirect && $restoredStateExact
                && $consumedOriginalRejected && is_array($laterIssue) && $newIssueVerified && null === $laterIssueError;
            echo ($directPassed ? 'PASS' : 'FAIL') . ' crash-recovery-direct-' . $case
                . ($directError ? ': rollback=' . $directError : '')
                . ($laterIssueError ? ': later-issue=' . $laterIssueError : '') . "\n";
            $GLOBALS['recovery_migration_fault'] = null;
            $GLOBALS['force_recovery_fallback'] = false;
            return $directPassed;
        }

        if ('A' === $case && !unlink($preferredBlocker)) throw new RuntimeException('Could not restore preferred root after case A crash.');
        $provider = new \Webactueel\WordPressConnector\Adapters\RecoveryPointProvider();
        $retryResult = null;
        $retryError = null;
        try {
            $retryResult = $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
        } catch (RuntimeException $error) {
            $knownOldHeadFailures = array(
                'recovery_migration_failed: a duplicate external recovery snapshot makes the destination ambiguous.',
                'recovery_migration_failed: legacy recovery bytes failed fingerprint verification.',
                'Recovery backup ID exists in more than one external root.',
            );
            if (!in_array($error->getMessage(), $knownOldHeadFailures, true)) throw $error;
            $retryError = $error->getMessage();
        }

        $recordAfterRetry = get_option('wpconnector_recovery_point_' . $id, null);
        $signatureAccepted = false;
        try {
            $provider->verify($id, $originalSignature, 'plugin.update', 'plugin', 'demo/demo.php');
            $signatureAccepted = true;
        } catch (RuntimeException $error) {
            if ('Recovery point was not issued by this WordPress site.' !== $error->getMessage()
                && 'Recovery point signature, scope or expiry is invalid.' !== $error->getMessage()
                && 'Recovery backup ID exists in more than one external root.' !== $error->getMessage()) throw $error;
        }

        $sourceRemoved = !file_exists($source) && !is_link($source);
        $sameMetadata = is_array($committedMetadata) && is_array($recordAfterRetry)
            && serialize($committedMetadata) === serialize($recordAfterRetry);
        $copyStatAfter = is_dir($externalCopy) ? stat($externalCopy) : false;
        $copyStable = is_array($copyStatAfter) && $copyStatBefore['ino'] === $copyStatAfter['ino']
            && hash_equals($fingerprint, $fingerprintMethod->invoke($provider, $externalCopy));
        $casePassed = null !== $retryResult && !empty($retryResult['verified']) && $signatureAccepted && $sourceRemoved;
        if ('A' === $case) {
            $casePassed = $casePassed && ($recordAfterRetry['backup']['root'] ?? null) === 'external-temporary-v1'
                && ($recordAfterRetry['backup']['root_path'] ?? null) === realpath($fallbackRoot)
                && is_array($recordAfterRetry['migration_manifest'] ?? null) && $copyStable;
        } else {
            $casePassed = $casePassed && $sameMetadata
                && ($recordAfterRetry['legacy_signature'] ?? null) === $originalSignature
                && is_array($committedMetadata['migration_manifest'] ?? null)
                && ($recordAfterRetry['backup']['root_path'] ?? null) === ($committedMetadata['backup']['root_path'] ?? null)
                && $copyStable;
        }
        if ('C' === $case) {
            $casePassed = $casePassed && 1 === count($sourceAfterCrash);
        }
        if ($casePassed) {
            $restore = $provider->restore(array('id' => $id, 'signature' => $originalSignature, 'action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('rollback_mode' => true));
            $casePassed = !empty($restore['readback_verified']);
        }
        echo ($casePassed ? 'PASS' : 'FAIL') . ' crash-recovery-' . $case . ($retryError ? ': ' . $retryError : '') . "\n";
        $GLOBALS['recovery_migration_fault'] = null;
        $GLOBALS['force_recovery_fallback'] = false;
        return $casePassed;
    };
    foreach (array('A', 'B', 'C') as $crashCase) {
        if (!$runCrashRecovery($crashCase)) $crashFailures[] = $crashCase;
    }
    foreach (array(array('A', 'direct'), array('B', 'direct'), array('B', 'tamper-bytes'), array('C', 'tamper-unknown-link'), array('B', 'expire-after-commit'), array('A', 'partial-copy')) as $extraCase) {
        if (!$runCrashRecovery($extraCase[0], $extraCase[1])) $crashFailures[] = $extraCase[0] . '-' . $extraCase[1];
    }

    foreach (array('wrong-bytes', 'symlink') as $unsafeCopyCase) {
        $GLOBALS['recovery_runtime_options'] = array();
        $GLOBALS['force_recovery_fallback'] = true;
        $GLOBALS['fallback_temp_root'] = $fixture . '/negative-fallback-' . $unsafeCopyCase;
        $removeTree($legacyRoot);
        $removeTree($externalRoot);
        $fallbackParent = $GLOBALS['fallback_temp_root'];
        if (!mkdir($legacyRoot, 0700, true) || !mkdir($fallbackParent, 0700, true) || !mkdir($externalRoot, 0700, true)) {
            throw new RuntimeException('Could not create isolated unsafe-copy rejection roots.');
        }
        $id = bin2hex(random_bytes(16));
        $source = $legacyRoot . DIRECTORY_SEPARATOR . $id;
        if (!mkdir($source, 0700) || false === file_put_contents($source . '/owned.php', "owned-legacy-bytes\n")) {
            throw new RuntimeException('Could not create signed unsafe-copy source fixture.');
        }
        $record = array(
            'id' => $id,
            'provider' => 'wordpress-connector-protected-copy',
            'action' => 'plugin.update',
            'type' => 'plugin',
            'target' => 'demo/demo.php',
            'backup' => array('path' => $id),
            'fingerprint' => $fingerprintMethod->invoke($provider, $source),
            'created_at' => time(),
            'expires_at' => time() + DAY_IN_SECONDS,
            'state' => 'issued',
        );
        $record['signature'] = $signMethod->invoke($provider, $record);
        update_option('wpconnector_recovery_point_' . $id, $record, false);
        update_option('wpconnector_recovery_point_index', array($id), false);
        $fallbackRoot = $fallbackParent . DIRECTORY_SEPARATOR . 'wpconnector-recovery-' . hash('sha256', 'https://recovery-runtime.example.test/wordpress');
        $fallbackCopy = $fallbackRoot . DIRECTORY_SEPARATOR . $id;
        if (!mkdir($fallbackRoot, 0700, true) || !mkdir($fallbackCopy, 0700)
            || false === file_put_contents($fallbackCopy . '/owned.php', "owned-legacy-bytes\n")) {
            throw new RuntimeException('Could not create the first valid external migration copy.');
        }
        $fallbackCopyFingerprint = $fingerprintMethod->invoke($provider, $fallbackCopy);
        if (!hash_equals($record['fingerprint'], $fallbackCopyFingerprint)) {
            throw new RuntimeException('First external migration copy did not match its signed source.');
        }
        $fallbackCopyInode = fileinode($fallbackCopy . '/owned.php');
        $unsafePath = $externalRoot . DIRECTORY_SEPARATOR . $id;
        if ('symlink' === $unsafeCopyCase) {
            if (!symlink($source, $unsafePath)) throw new RuntimeException('Could not create unsafe external migration symlink.');
        } else {
            if (!mkdir($unsafePath, 0700) || false === file_put_contents($unsafePath . '/owned.php', "tampered-bytes\n")) {
                throw new RuntimeException('Could not create tampered external migration copy.');
            }
        }
        $optionsBefore = serialize($GLOBALS['recovery_runtime_options']);
        $rejected = false;
        try {
            $provider->issue(array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'demo/demo.php'), array('dry_run' => false));
        } catch (RuntimeException $error) {
            $rejected = in_array($error->getMessage(), array(
                'recovery_migration_failed: an existing external copy is unsafe or ambiguous.',
                'recovery_migration_failed: an existing external copy does not match the signed legacy fingerprint.',
                'recovery_migration_failed: multiple existing external copies make migration ambiguous.',
                'A recovery storage entry is not a regular directory.',
            ), true);
            if (!$rejected) throw $error;
        }
        $assert($rejected && is_dir($source) && hash_equals($record['fingerprint'], $fingerprintMethod->invoke($provider, $source))
            && hash_equals($fallbackCopyFingerprint, $fingerprintMethod->invoke($provider, $fallbackCopy))
            && $fallbackCopyInode === fileinode($fallbackCopy . '/owned.php')
            && serialize($GLOBALS['recovery_runtime_options']) === $optionsBefore,
            'Unsafe second external migration copy was not rejected without changing signed source metadata (' . $unsafeCopyCase . ').');
        echo 'PASS crash-recovery-negative-' . $unsafeCopyCase . "\n";
    }
    $GLOBALS['force_recovery_fallback'] = false;
    $GLOBALS['fallback_temp_root'] = null;
    $assert(array() === $crashFailures, 'Legacy migration crash-recovery regression cases failed: ' . implode(',', $crashFailures) . '.');

    echo "PASS: CLI subdirectory recovery stays outside webroot; legacy restore, consumed-record migration, expired/orphan cleanup and shared legacy ownership preserve file/record/index consistency.\n";
} finally {
    $removeTree($fixture);
    if (isset($externalRoot) && is_dir($externalRoot)) $removeTree($externalRoot);
    if (is_dir($contentRoot . '/.wpconnector-recovery')) $removeTree($contentRoot . '/wpconnector-recovery');
}
