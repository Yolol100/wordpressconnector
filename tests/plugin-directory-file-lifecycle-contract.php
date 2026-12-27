<?php
declare(strict_types=1);

require_once __DIR__ . '/fixtures/wordpress-escape-fixture.php';

$base = dirname(__DIR__);
$root = sys_get_temp_dir() . '/wpconn-private-ops-' . bin2hex(random_bytes(6)) . '/';
mkdir($root . 'wp-content/themes/fixture/assets', 0700, true);
mkdir($root . 'wp-admin/includes', 0700, true);
mkdir($root . 'wp-includes', 0700, true);
file_put_contents($root . 'index.php', "<?php\n");
file_put_contents($root . 'wp-admin/includes/file.php', "<?php\n");
file_put_contents($root . 'wp-admin/includes/plugin.php', "<?php\n");
file_put_contents($root . 'wp-admin/includes/plugin-install.php', "<?php\n");
file_put_contents($root . 'wp-admin/includes/update.php', "<?php\n");
file_put_contents($root . 'wp-admin/includes/class-wp-upgrader.php', "<?php\n");
define('ABSPATH', $root);
define('WP_CONTENT_DIR', $root . 'wp-content');
define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
define('DAY_IN_SECONDS', 86400);
define('FS_CHMOD_FILE', 0644);
mkdir(WP_PLUGIN_DIR . '/sample', 0700, true);
file_put_contents(WP_PLUGIN_DIR . '/sample/sample.php', "<?php\n// recovery fixture\n");
$GLOBALS['wpconn_options'] = array();
function get_theme_root($stylesheet = ''): string { return WP_CONTENT_DIR . '/themes'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function site_url($path = '/'): string { return 'https://plugin-lifecycle-fixture.example.test' . $path; }
function trailingslashit($path): string { return rtrim((string) $path, "/\\") . DIRECTORY_SEPARATOR; }
function wp_mkdir_p($path): bool { return is_dir($path) || mkdir($path, 0755, true); }
function wp_salt($scheme = 'auth'): string { return 'wordpress-connector-recovery-fixture-secret'; }
function wp_json_encode($value, $flags = 0, $depth = 512) { return json_encode($value, $flags, $depth); }
function apply_filters($tag, $value, ...$args) { return 'wpconnector_recovery_storage_is_private' === $tag ? true : $value; }
function get_option($name, $default = false) { return $GLOBALS['wpconn_options'][$name] ?? $default; }
function update_option($name, $value, $autoload = null): bool { $GLOBALS['wpconn_options'][$name] = $value; return true; }
function delete_option($name): bool { unset($GLOBALS['wpconn_options'][$name]); return true; }

class WP_Filesystem_Base
{
    public array $writeBehaviors = array();
    public int $writeCalls = 0;
    public bool $failRecoveryReadback = false;
    public string $chmodBehavior = '';
    public string $deleteBehavior = '';
    public int $deleteCalls = 0;
    public function chmod($path, $mode = false, $recursive = false): bool {
        if ($recursive) return false;
        if ('false' === $this->chmodBehavior) return false;
        if ('throw' === $this->chmodBehavior) throw new RuntimeException('Injected permission failure.');
        if (in_array($this->chmodBehavior, array('replace_true', 'replace_same_true'), true)) {
            // Keep the original inode alive at a different path, then put
            // another writer's bytes at the original target.
            $bytes = 'replace_same_true' === $this->chmodBehavior ? file_get_contents($path) : 'replacement from another writer';
            if (! rename($path, $path . '.original') || false === file_put_contents($path, $bytes)) {
                throw new LogicException('Could not set up replacement race fixture.');
            }
            return true;
        }
        if ('remove_true' === $this->chmodBehavior) {
            unlink($path);
            return true;
        }
        if ('corrupt_true' === $this->chmodBehavior) {
            file_put_contents($path, 'corrupted fixture bytes');
            return true;
        }
        return chmod($path, $mode);
    }
    public function mkdir($path, $chmod = false, $chown = false, $chgrp = false): bool {
        return is_dir($path) || mkdir($path, is_int($chmod) && $chmod > 0 ? $chmod : 0755, true);
    }
    public function copy($source, $destination, $overwrite = false, $mode = false): bool {
        if (file_exists($destination) && ! $overwrite) return false;
        return copy($source, $destination);
    }
    public function move($source, $destination, $overwrite = false): bool {
        if (file_exists($destination) && ! $overwrite) return false;
        return rename($source, $destination);
    }
    public function delete($path, $recursive = false, $type = false): bool {
        ++$this->deleteCalls;
        if ($recursive || 'false' === $this->deleteBehavior) return false;
        if ('true_without_delete' === $this->deleteBehavior) return true;
        if ('throw' === $this->deleteBehavior) throw new RuntimeException('Injected cleanup failure.');
        $deleted = unlink($path);
        if ('false_after_delete' === $this->deleteBehavior) return false;
        if ('throw_after_delete' === $this->deleteBehavior) throw new RuntimeException('Injected failure after cleanup.');
        return $deleted;
    }
    // Mirror WordPress's direct filesystem reader. The adapter must verify
    // successful writes and recovery using the same backend that wrote them.
    public function get_contents($path) {
        if ($this->failRecoveryReadback && $this->writeCalls === 2) throw new RuntimeException('Injected recovery readback failure: private fixture detail.');
        return @file_get_contents($path);
    }
    public function put_contents($path, $content, $mode = false): bool {
        ++$this->writeCalls;
        $behavior = array_shift($this->writeBehaviors);
        if ('partial_false' === $behavior || 'partial_throw' === $behavior) {
            file_put_contents($path, substr($content, 0, max(1, (int) (strlen($content) / 2))));
            if ('partial_throw' === $behavior) throw new RuntimeException('Injected write failure.');
            return false;
        }
        if ('corrupt_true' === $behavior) {
            file_put_contents($path, 'corrupted fixture bytes');
            return true;
        }
        if ('false' === $behavior) return false;
        if ('throw' === $behavior) throw new RuntimeException('Injected filesystem failure.');
        if ('complete_throw' === $behavior) {
            file_put_contents($path, $content);
            throw new RuntimeException('Injected exception after complete recovery write.');
        }
        if ('complete_false' === $behavior) {
            file_put_contents($path, $content);
            return false;
        }
        return false !== file_put_contents($path, $content);
    }
}

class WP_Filesystem_Direct extends WP_Filesystem_Base {
    public function __construct($arg = null) {}
}
$GLOBALS['wp_filesystem'] = new WP_Filesystem_Base();
$GLOBALS['wpconn_file_edits_allowed'] = true;
$GLOBALS['wpconn_file_permissions'] = true;
function get_filesystem_method($args = array(), $context = ''): string { return 'direct'; }
function WP_Filesystem($credentials = false, $context = ''): bool {
    if (isset($GLOBALS['wpconn_create_race_target'])) {
        file_put_contents($GLOBALS['wpconn_create_race_target'], 'concurrent upload bytes');
        unset($GLOBALS['wpconn_create_race_target']);
    }
    return true;
}
function current_user_can($cap): bool { return $GLOBALS['wpconn_file_permissions']; }
function wp_is_file_mod_allowed($context): bool { return $GLOBALS['wpconn_file_edits_allowed']; }
function sanitize_text_field($s): string { return trim(strip_tags((string) $s)); }
function sanitize_key($s): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
// Standalone contract lacks WordPress bootstrap; all URL fixtures are ASCII.
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function is_multisite(): bool { return false; }
$GLOBALS['wpconn_plugins'] = array(
    'wordpressconnector/wordpressconnector.php' => array('Name'=>'WordPress Connector','Version'=>'1.19.8'),
    'hello-dolly/hello.php'=>array('Name'=>'Hello Dolly','Version'=>'1.7.2'),
    'sample/sample.php'=>array('Name'=>'Sample','Version'=>'1.0.0'),
);
$GLOBALS['wpconn_active'] = array('wordpressconnector/wordpressconnector.php' => true);
$GLOBALS['wpconn_activation_hooks'] = array();
// Representative hook side effects outside WordPress's activation flag.
$GLOBALS['wpconn_lifecycle_hook_effects'] = array();
$GLOBALS['wpconn_plugin_download_link'] = 'https://downloads.wordpress.org/plugin/new-plugin.2.4.zip';
function is_plugin_active($file): bool { return ! empty($GLOBALS['wpconn_active'][$file]); }
function is_plugin_active_for_network($file): bool { return false; }
function get_plugins(): array { return $GLOBALS['wpconn_plugins']; }
function wp_clean_plugins_cache($clear = false): void {}
function activate_plugin($file, $redirect = '', $network = false, $silent = false) {
    if (array_key_exists('wpconn_activation_result', $GLOBALS)) return $GLOBALS['wpconn_activation_result'];
    if (! $silent) {
        $GLOBALS['wpconn_activation_hooks'][] = $file;
        $GLOBALS['wpconn_lifecycle_hook_effects'][] = array('activation', $file);
    }
    $GLOBALS['wpconn_active'][$file] = true;
    return null;
}
function deactivate_plugins($file, $silent = false, $network = false): void {
    if (!$silent && is_plugin_active($file)) $GLOBALS['wpconn_lifecycle_hook_effects'][] = array('deactivation', $file);
    unset($GLOBALS['wpconn_active'][$file]);
}
function delete_plugins($files) {
    if (array_key_exists('wpconn_delete_result', $GLOBALS)) return $GLOBALS['wpconn_delete_result'];
    foreach ($files as $file) unset($GLOBALS['wpconn_plugins'][$file]);
    return true;
}
$GLOBALS['wpconn_offer_version'] = '1.1.0';
$GLOBALS['wpconn_offer_after_refresh'] = null;
$GLOBALS['wpconn_plugin_upgrade_calls'] = 0;
$GLOBALS['wpconn_update_plugins_calls'] = 0;
function wp_update_plugins(): void {
    ++$GLOBALS['wpconn_update_plugins_calls'];
    if (null !== $GLOBALS['wpconn_offer_after_refresh']) {
        $GLOBALS['wpconn_offer_version'] = $GLOBALS['wpconn_offer_after_refresh'];
        $GLOBALS['wpconn_offer_after_refresh'] = null;
    }
}
class Automatic_Upgrader_Skin {}
class Plugin_Upgrader {
    public function __construct($skin) {}
    public function install($url) {
        if (array_key_exists('wpconn_install_result', $GLOBALS)) return $GLOBALS['wpconn_install_result'];
        $GLOBALS['wpconn_plugins']['new-plugin/new-plugin.php']=array('Name'=>'New Plugin','Version'=>'2.4');
        return true;
    }
    public function upgrade($file) {
        ++$GLOBALS['wpconn_plugin_upgrade_calls'];
        if (array_key_exists('wpconn_upgrade_result', $GLOBALS)) return $GLOBALS['wpconn_upgrade_result'];
        $GLOBALS['wpconn_plugins'][$file]['Version']='2.0.0';
        return true;
    }
}
function get_site_transient($key) {
    if ($key !== 'update_plugins') return false;
    return (object) array('last_checked'=>1760710000,
        'response'=>array('sample/sample.php'=>(object) array('new_version'=>$GLOBALS['wpconn_offer_version'])));
}
function plugins_api($action, $args = array()) {
    if (!empty($GLOBALS['wpconn_directory_error'])) return new WP_Error();
    if ($action === 'plugin_information') return (object) array('slug'=>'new-plugin', 'download_link'=>$GLOBALS['wpconn_plugin_download_link']);
    if ($action !== 'query_plugins') return new WP_Error();
    return (object) array(
        'info'=>array('results'=>3),
        'plugins'=>array(
            (object) array('slug'=>'sample','name'=>'Sample','version'=>'1.1.0',
                'short_description'=>'Simple plugin',
                'requires'=>'6.4','requires_php'=>'7.4','tested'=>'7.1.3','active_installs'=>600),
            (object) array('slug'=>'malicious/../../','name'=>'Reject','version'=>'1.0'),
            (object) array('slug'=>'new-plugin','name'=>'New Plugin','version'=>'2.4',
                'short_description'=>'New supported plugin'),
        ),
    );
}
class WP_Error { public function get_error_message(): string { return 'qa_private_provider_detail_758e'; } }
function is_wp_error($value): bool { return $value instanceof WP_Error; }

// Use the canonical production bootstrap file manifest so provider classes cannot
// silently drift out of the files loaded by wordpressconnector.php.
$bootstrap = file_get_contents($base . '/plugin/wordpressconnector/wordpressconnector.php');
if (! is_string($bootstrap) || ! preg_match('/\\$wpconnector_files\\s*=\\s*array\\((.*?)\\n\\);/s', $bootstrap, $manifest)) {
    throw new RuntimeException('Could not read the production WordPress Connector autoload manifest.');
}
if (! preg_match_all("/'([^']+)'/", $manifest[1], $autoloadFiles) || empty($autoloadFiles[1])) {
    throw new RuntimeException('Production WordPress Connector autoload manifest is empty.');
}
foreach ($autoloadFiles[1] as $file) {
    require_once $base . '/plugin/wordpressconnector/' . $file;
}
use Webactueel\WordPressConnector\Adapters\FilesystemAdapter;
use Webactueel\WordPressConnector\Adapters\SystemAdapter;
use Webactueel\WordPressConnector\Runtime\Diagnostics;
use Webactueel\WordPressConnector\Security\FilesystemPolicy;
$fail = static function(callable $fn, string $label): void {
    try { $fn(); } catch (RuntimeException $e) { return; }
    throw new RuntimeException('Unsafe request accepted: ' . $label);
};
$system = new SystemAdapter();
$list = $system->pluginList();
$items = array();
foreach ($list['plugins'] as $p) $items[$p['file']] = $p;
if (count($items)!==3 || $items['sample/sample.php']['update_available'] !== true ||
    $items['sample/sample.php']['available_version'] !== '1.1.0' ||
    $items['hello-dolly/hello.php']['can_delete'] !== true ||
    $items['wordpressconnector/wordpressconnector.php']['can_delete'] !== false) {
    throw new RuntimeException('Private installed-plugin status failed.');
}
$results = $system->pluginDirectorySearch(array('search'=>'sample', 'page'=>1));
if (count($results['plugins']) !== 2 || !$results['plugins'][0]['already_installed'] ||
    $results['plugins'][1]['already_installed'] ||
    $results['plugins'][1]['directory_url'] !== 'https://wordpress.org/plugins/new-plugin/' ||
    $results['results_total'] !== 3) {
    throw new RuntimeException('WordPress.org plugin directory search returned invalid data.');
}
$fail(static function()use($system){$system->pluginDirectorySearch(array('search'=>'x'));},'short search');
$fail(static function()use($system){$system->pluginDirectorySearch(array('search'=>'theme','token'=>'test'));},'unknown query');
$fail(static function()use($system){$system->pluginDirectorySearch(array('search'=>'theme','per_page'=>1000));},'unbounded query');
$fail(static function()use($system){$system->pluginDirectorySearch(array('search'=>'theme','page'=>0));},'invalid page');

// Errors from external providers may contain paths, tokens or private data.
$providerFailure = static function(callable $fn, string $expected): void {
    try { $fn(); }
    catch (RuntimeException $e) {
        if ($expected === $e->getMessage()) return;
        throw new LogicException('Incorrect provider failure diagnostic for ' . $expected);
    }
    throw new LogicException('Provider failure incorrectly reported as success.');
};
$GLOBALS['wpconn_directory_error'] = true;
$providerFailure(static function() use($system) { $system->pluginDirectorySearch(array('search'=>'sample')); }, 'WordPress.org plugin directory could not be queried.');
$providerFailure(static function() use($system) { $system->pluginInstall(array('slug'=>'new-plugin'), array('dry_run'=>true)); }, 'Official WordPress.org plugin package not found.');
unset($GLOBALS['wpconn_directory_error']);
$GLOBALS['wpconn_activation_result'] = new WP_Error();
$providerFailure(static function() use($system) { $system->pluginActivate(array('file'=>'hello-dolly/hello.php'), array('dry_run'=>false)); }, 'Plugin activation failed; check plugin requirements or security restrictions.');
unset($GLOBALS['wpconn_activation_result']);
if (is_plugin_active('hello-dolly/hello.php')) throw new LogicException('Failed activation changed state.');
$GLOBALS['wpconn_delete_result'] = new WP_Error();
$providerFailure(static function() use($system) { $system->pluginDelete(array('file'=>'hello-dolly/hello.php'), array('dry_run'=>false)); }, 'WordPress could not complete plugin deletion; filesystem credentials or server permission may be required.');
unset($GLOBALS['wpconn_delete_result']);
if (!isset(get_plugins()['hello-dolly/hello.php'])) throw new LogicException('Failed deletion changed state.');
$GLOBALS['wpconn_install_result'] = new WP_Error();
$providerFailure(static function() use($system) { $system->pluginInstall(array('slug'=>'new-plugin'), array('dry_run'=>false)); }, 'WordPress plugin installation failed; check filesystem permissions or existing destination.');
unset($GLOBALS['wpconn_install_result']);
$providerFailure(static function() use($system) { $system->pluginUpdate(array('file'=>'sample/sample.php'), array('dry_run'=>false)); }, 'Recovery point reference is malformed.');
if (0 !== $GLOBALS['wpconn_update_plugins_calls'] || 0 !== $GLOBALS['wpconn_plugin_upgrade_calls']
    || '1.0.0' !== get_plugins()['sample/sample.php']['Version']) {
    throw new LogicException('Plugin update reached the WordPress updater without a verified recovery point.');
}

$hook_effects_before = $GLOBALS['wpconn_lifecycle_hook_effects'];
$activate = $system->pluginActivate(array('file'=>'hello-dolly/hello.php'),array('dry_run'=>false));
if (!in_array('hello-dolly/hello.php', $GLOBALS['wpconn_activation_hooks'], true)) {
    throw new RuntimeException('Normal plugin activation skipped WordPress activation hooks.');
}
if (!is_plugin_active('hello-dolly/hello.php') || empty($activate['readback_verified'])) {
    throw new RuntimeException('Plugin activation lacked readback proof.');
}
$hooks_before_noop = $GLOBALS['wpconn_activation_hooks'];
$noop_activation = $system->pluginActivate(array('file'=>'hello-dolly/hello.php'),array('dry_run'=>false));
if (false !== ($noop_activation['changed'] ?? null) || isset($noop_activation['_rollback'])
    || $hooks_before_noop !== $GLOBALS['wpconn_activation_hooks']) {
    throw new LogicException('An already-active plugin ran activation hooks or advertised unsafe deactivation rollback.');
}
if ('plugin.deactivate' !== ($activate['_rollback']['action'] ?? null)) {
    throw new LogicException('Native activation did not describe its inverse operation.');
}
$deactivate = $system->pluginDeactivate($activate['_rollback']['payload'],array('dry_run'=>false));
if (is_plugin_active('hello-dolly/hello.php') || empty($deactivate['readback_verified'])) {
    throw new RuntimeException('Plugin deactivation lacked readback proof.');
}
// A successful inverse operation restores the boolean but cannot undo effects
// emitted by either hook. It is not a sufficient central recovery checkpoint.
if (array_merge($hook_effects_before, array(
    array('activation', 'hello-dolly/hello.php'),
    array('deactivation', 'hello-dolly/hello.php'),
)) !== $GLOBALS['wpconn_lifecycle_hook_effects']
    || 'plugin.activate' !== ($deactivate['_rollback']['action'] ?? null)) {
    throw new LogicException('The inverse activation flag obscured irreversible hook side effects.');
}
$restored_active = $system->pluginActivate($deactivate['_rollback']['payload'],array('dry_run'=>false));
if (true !== ($restored_active['readback_verified'] ?? null) || !is_plugin_active('hello-dolly/hello.php')
    || array_merge($hook_effects_before, array(
        array('activation', 'hello-dolly/hello.php'),
        array('deactivation', 'hello-dolly/hello.php'),
        array('activation', 'hello-dolly/hello.php'),
    )) !== $GLOBALS['wpconn_lifecycle_hook_effects']) {
    throw new LogicException('Reactivating a deactivated plugin did not prove the hook side effects were reversed.');
}
// Preserve the original inactive fixture state for the subsequent native tests.
$system->pluginDeactivate($restored_active['_rollback']['payload'],array('dry_run'=>false));
echo "PASS: native plugin inverse actions restore activation flags, not activation/deactivation hook effects\n";
$fail(static function() use($system) {
    $system->pluginDeactivate(array('file'=>'wordpressconnector/wordpressconnector.php'),array('dry_run'=>false));
},'remote connector self-deactivation');
$fail(static function() use($system) {
    $system->pluginUpdate(array('file'=>'wordpressconnector/wordpressconnector.php'),array('dry_run'=>false));
},'unverified connector self-upgrade');
$fail(static function() use($system) {
    $system->pluginDelete(array('file'=>'wordpressconnector/wordpressconnector.php'),array('dry_run'=>false));
},'connector self-deletion');
$fail(static function() use($system) {
    $system->pluginInstall(array('slug'=>'../new-plugin'),array('dry_run'=>true));
},'sanitized slug substitution');
foreach (array(
    'https://attacker.example/plugin/new-plugin.zip',
    'http://downloads.wordpress.org/plugin/new-plugin.zip',
    'https://downloads.wordpress.org/plugin/unrelated.zip',
    'https://downloads.wordpress.org/plugin/new-plugin.zip?redirect=attacker',
    'https://downloads.wordpress.org@attacker.example/plugin/new-plugin.zip',
    'https://downloads.wordpress.org/plugin/../new-plugin.zip',
) as $untrusted) {
    $GLOBALS['wpconn_plugin_download_link'] = $untrusted;
    $fail(static function() use($system) {
        $system->pluginInstall(array('slug'=>'new-plugin'),array('dry_run'=>true));
    },'plugin source from filter: ' . $untrusted);
}
$GLOBALS['wpconn_plugin_download_link'] = 'https://downloads.wordpress.org/plugin/new-plugin.2.4.zip';
// Both plugin and theme directory packages must match the requested slug,
 // not merely share a plausible domain.
$origin = new ReflectionMethod(SystemAdapter::class, 'official_directory_package_url');
if (PHP_VERSION_ID < 80100) { $origin->setAccessible(true); }
$officialTheme = 'https://downloads.wordpress.org/theme/qa-theme.1.2.3.zip';
if ($origin->invoke($system, $officialTheme, 'qa-theme', 'theme') !== $officialTheme) {
    throw new RuntimeException('Canonical WordPress theme package was rejected.');
}
$fail(static function() use ($origin, $system) {
    $origin->invoke($system, 'https://downloads.wordpress.org/plugin/qa-theme.zip', 'qa-theme', 'theme');
}, 'WordPress theme package path changed to plugin');
$fail(static function() use ($origin, $system) {
    $origin->invoke($system, 'https://downloads.wordpress.org/theme/another-theme.zip', 'qa-theme', 'theme');
}, 'Theme package identity substitution');
$preview = $system->pluginInstall(array('slug'=>'new-plugin'),array('dry_run'=>true));
if (($preview['verified_package_origin'] ?? '') !== 'downloads.wordpress.org') {
    throw new RuntimeException('Official plugin source not validated in dry-run.');
}
$installed = $system->pluginInstall(array('slug'=>'new-plugin'),array('dry_run'=>false));
if (empty($installed['readback_verified']) ||
    !isset(get_plugins()['new-plugin/new-plugin.php'])) {
    throw new RuntimeException('WordPress.org plugin install was not verified.');
}
$preview = $system->pluginUpdate(array(
    'file'=>'sample/sample.php', 'expected_target_version'=>'1.1.0',
), array('dry_run'=>true));
if (($preview['available_version'] ?? null) !== '1.1.0'
    || ($preview['from_version'] ?? null) !== '1.0.0') {
    throw new RuntimeException('Pinned plugin preview did not disclose available and installed versions.');
}
// A pinned native updater cannot be used for a downgrade or no-op release.
foreach (array('1.0.0', '0.9.0') as $oldTarget) {
    try {
        $system->pluginUpdate(array('file'=>'sample/sample.php',
            'expected_target_version'=>$oldTarget), array('dry_run'=>true));
        throw new RuntimeException('Pinned downgrade/no-op update was accepted.');
    } catch (RuntimeException $error) {
        if (strpos($error->getMessage(), 'must be newer') === false) {
            throw $error;
        }
    }
}
$beforeCalls = $GLOBALS['wpconn_plugin_upgrade_calls'];
$fail(static function() use ($system) {
    $system->pluginUpdate(array('file'=>'sample/sample.php', 'expected_target_version'=>'2.0.0'),array('dry_run'=>true));
}, 'plugin dry-run mismatched target version');
$fail(static function() use ($system) {
    $system->pluginUpdate(array('file'=>'sample/sample.php', 'expected_target_version'=>'bad/version'),array('dry_run'=>true));
}, 'plugin invalid target version');
$fail(static function() use ($system) {
    $system->pluginUpdate(array('file'=>'sample/sample.php', 'unexpected'=>'extra'),array('dry_run'=>true));
}, 'plugin unexpected update argument');
$recoveryPoint = (new \Webactueel\WordPressConnector\Adapters\RecoveryPointProvider())->issue(
    array('action' => 'plugin.update', 'type' => 'plugin', 'target' => 'sample/sample.php'),
    array('dry_run' => false)
);
$recoveryReference = array(
    'recovery_point_id' => $recoveryPoint['id'],
    'recovery_point_signature' => $recoveryPoint['signature'],
);
$GLOBALS['wpconn_offer_after_refresh'] = '2.1.0';
$changedOfferPayload = array_merge(array('file' => 'sample/sample.php', 'expected_target_version' => '1.1.0'), $recoveryReference);
$fail(static function() use ($system, $changedOfferPayload) {
    $system->pluginUpdate($changedOfferPayload, array('dry_run' => false));
}, 'plugin offer changed after preview');
if ($beforeCalls !== $GLOBALS['wpconn_plugin_upgrade_calls']
    || get_plugins()['sample/sample.php']['Version'] !== '1.0.0') {
    throw new RuntimeException('Plugin with changed offer was upgraded despite the pinned target.');
}
$GLOBALS['wpconn_offer_version'] = '2.0.0';
$successPayload = array_merge(array('file' => 'sample/sample.php', 'expected_target_version' => '2.0.0'), $recoveryReference);
$updated = $system->pluginUpdate($successPayload, array('dry_run' => false));
if ($updated['version'] !== '2.0.0' || empty($updated['readback_verified'])) {
    throw new RuntimeException('Pinned plugin update was not verified.');
}
$GLOBALS['wpconn_plugins']['sample/sample.php']['Version']='1.0.0';
$GLOBALS['wpconn_offer_version'] = '1.1.0';
$mismatchPayload = array_merge(array('file' => 'sample/sample.php', 'expected_target_version' => '1.1.0'), $recoveryReference);
$fail(static function() use ($system, $mismatchPayload) {
    $system->pluginUpdate($mismatchPayload, array('dry_run' => false));
}, 'plugin install version mismatch after native updater');
if (get_plugins()['sample/sample.php']['Version'] !== '2.0.0') {
    throw new RuntimeException('Unexpected plugin update result was not observable for reconciliation.');
}
$deletedPlugin = $system->pluginDelete(array('file'=>'hello-dolly/hello.php'),array('dry_run'=>false));
if (isset(get_plugins()['hello-dolly/hello.php']) || empty($deletedPlugin['readback_verified'])) {
    throw new RuntimeException('Plugin deletion did not verify target absence.');
}

$fs = new FilesystemAdapter();
$path = 'wp-content/themes/fixture/assets/new-block.html';
$content = '<div>Public demo HTML asset</div>';
$plan = $fs->createText(array('path'=>$path,'content'=>$content),array('dry_run'=>true));
if (file_exists($root . $path) || !isset($plan['_current_fingerprint'])) {
    throw new RuntimeException('Filesystem create dry-run changed the target.');
}
if (empty($plan['requires_active_content_acknowledgement'])) {
    throw new RuntimeException('HTML preview failed to warn about active browser content.');
}
$fail(static function() use($fs,$path,$content) {
    $fs->createText(array('path'=>$path,'content'=>$content),array('dry_run'=>false));
}, 'HTML asset creation without active content acknowledgement');
$created = $fs->createText(array('path'=>$path,'content'=>$content,'acknowledge_active_content'=>true),array('dry_run'=>false));
if (!is_file($root . $path) || file_get_contents($root.$path)!==$content ||
    $created['_rollback']['action'] !== 'filesystem.delete_text') {
    throw new RuntimeException('File was not created and verified.');
}
$fail(static function()use($fs,$path,$content) {
    $fs->createText(array('path'=>$path,'content'=>$content,'acknowledge_active_content'=>true),array('dry_run'=>false));
}, 'overwrite by create');
// Simulate a different writer creating the target after path validation,
// but before the exclusive local open. Even a strict PHP error handler
// must see a bounded Connector failure, with no overwrite or cleanup of
// the other writer's file.
$racePath = 'wp-content/themes/fixture/assets/concurrent.html';
$GLOBALS['wpconn_create_race_target'] = $root . $racePath;
$deleteCallsBeforeRace = $GLOBALS['wp_filesystem']->deleteCalls;
$raceMessage = '';
set_error_handler(static function ($severity, $message) {
    throw new ErrorException($message, 0, $severity);
});
try {
    try {
        $fs->createText(array('path'=>$racePath,'content'=>$content,'acknowledge_active_content'=>true),array('dry_run'=>false));
    } catch (RuntimeException $error) {
        $raceMessage = $error->getMessage();
    }
} finally {
    restore_error_handler();
    unset($GLOBALS['wpconn_create_race_target']);
}
if ('New file could not be created exclusively; target may now exist or filesystem permissions may block it.' !== $raceMessage
    || 'concurrent upload bytes' !== file_get_contents($root . $racePath)
    || $deleteCallsBeforeRace !== $GLOBALS['wp_filesystem']->deleteCalls) {
    throw new LogicException('Exclusive create race overwrote or cleaned up a competing writer, or leaked a native failure.');
}
unlink($root . $racePath);

// A successful chmod result is not proof the newly created path still
// exists. A disappeared file must produce the connector's bounded readback
// failure, not a native PHP warning containing a local path.
$missingReadbackPath = 'wp-content/themes/fixture/assets/disappeared.html';
$GLOBALS['wp_filesystem']->chmodBehavior = 'remove_true';
$missingReadbackMessage = '';
set_error_handler(static function ($severity, $message) {
    throw new ErrorException($message, 0, $severity);
});
try {
    try {
        $fs->createText(array('path'=>$missingReadbackPath,'content'=>$content,'acknowledge_active_content'=>true),array('dry_run'=>false));
    } catch (RuntimeException $error) {
        $missingReadbackMessage = $error->getMessage();
    }
} finally {
    restore_error_handler();
    $GLOBALS['wp_filesystem']->chmodBehavior = '';
}
if ('New file readback failed; incomplete file was removed.' !== $missingReadbackMessage
    || file_exists($root . $missingReadbackPath) || is_link($root . $missingReadbackPath)) {
    throw new LogicException('Disappeared create readback leaked a native warning or reported success.');
}

// A different writer can replace the target after exclusive creation.
foreach (array('replace_true'=>'replacement from another writer', 'replace_same_true'=>$content) as $mode => $expectedReplacement) {
    $replacedPath = 'wp-content/themes/fixture/assets/replaced.html';
    $GLOBALS['wp_filesystem']->chmodBehavior = $mode;
    $deleteCallsBeforeReplacement = $GLOBALS['wp_filesystem']->deleteCalls;
    $replacementMessage = '';
    try {
        try {
            $fs->createText(array('path'=>$replacedPath,'content'=>$content,'acknowledge_active_content'=>true),array('dry_run'=>false));
        } catch (RuntimeException $error) {
            $replacementMessage = $error->getMessage();
        }
        if (false === strpos($replacementMessage, 'manual recovery required')
            || ! is_file($root . $replacedPath)
            || file_get_contents($root . $replacedPath) !== $expectedReplacement
            || file_get_contents($root . $replacedPath . '.original') !== $content
            || $deleteCallsBeforeReplacement !== $GLOBALS['wp_filesystem']->deleteCalls) {
            throw new LogicException('Failed-create cleanup removed or accepted a replacement file.');
        }
    } finally {
        $GLOBALS['wp_filesystem']->chmodBehavior = '';
        foreach (array($root . $replacedPath, $root . $replacedPath . '.original') as $fixturePath) {
            if (is_file($fixturePath)) unlink($fixturePath);
        }
    }
}

// Exact text limit, empty files and oversized before-images must preserve
// the same content, fingerprints and no-write preview semantics.
$boundaryPath = 'wp-content/themes/fixture/assets/boundary.html';
foreach (array('', str_repeat('a', 131072)) as $boundaryContent) {
    file_put_contents($root . $boundaryPath, $boundaryContent);
    $boundaryRead = $fs->readText(array('path'=>$boundaryPath));
    $boundaryWrite = $fs->writeText(array('path'=>$boundaryPath,'content'=>$content),array('dry_run'=>true));
    $boundaryDelete = $fs->deleteText(array('path'=>$boundaryPath),array('dry_run'=>true));
    $expectedHash = hash('sha256', $boundaryContent);
    if ($boundaryRead['content'] !== $boundaryContent
        || $boundaryRead['file']['sha256'] !== $expectedHash
        || $boundaryWrite['before']['sha256'] !== $expectedHash
        || $boundaryDelete['before']['sha256'] !== $expectedHash
        || file_get_contents($root . $boundaryPath) !== $boundaryContent) {
        throw new LogicException('Exact size boundary or empty-file semantics changed.');
    }
}
$oversized = str_repeat('b', 131073);
file_put_contents($root . $boundaryPath, $oversized);
$providerFailure(static function() use ($fs,$boundaryPath) {
    $fs->readText(array('path'=>$boundaryPath));
}, 'Text file exceeds the connector read limit.');
$providerFailure(static function() use ($fs,$boundaryPath,$content) {
    $fs->writeText(array('path'=>$boundaryPath,'content'=>$content),array('dry_run'=>true));
}, 'Existing file exceeds the connector write limit.');
$providerFailure(static function() use ($fs,$boundaryPath) {
    $fs->deleteText(array('path'=>$boundaryPath),array('dry_run'=>true));
}, 'Existing file is unreadable or exceeds safe text limit.');
if ($oversized !== file_get_contents($root . $boundaryPath)) {
    throw new LogicException('Oversized before-image was modified.');
}
unlink($root . $boundaryPath);

// A failed create must not be reported as cleaned up without actual readback.
$failurePath = 'wp-content/themes/fixture/assets/failing-create.html';
$failureCases = array(
    array('false', '', true, 'permissions'),
    array('throw', '', true, 'permissions'),
    array('false', 'false', false, 'manual recovery required'),
    array('false', 'true_without_delete', false, 'manual recovery required'),
    array('false', 'throw', false, 'manual recovery required'),
    array('false', 'false_after_delete', true, 'permissions'),
    array('false', 'throw_after_delete', true, 'permissions'),
    array('corrupt_true', '', true, 'readback'),
);
foreach ($failureCases as $case) {
    list($chmodBehavior, $deleteBehavior, $absent, $expectedMessage) = $case;
    $GLOBALS['wp_filesystem']->chmodBehavior = $chmodBehavior;
    $GLOBALS['wp_filesystem']->deleteBehavior = $deleteBehavior;
    $GLOBALS['wp_filesystem']->deleteCalls = 0;
    $message = '';
    try {
        $fs->createText(array('path'=>$failurePath,'content'=>$content,'acknowledge_active_content'=>true),array('dry_run'=>false));
    } catch (RuntimeException $error) {
        $message = $error->getMessage();
    }
    clearstatcache(true, $root.$failurePath);
    if ('' === $message || false === strpos($message, $expectedMessage)
        || $absent === file_exists($root.$failurePath)
        || 1 !== $GLOBALS['wp_filesystem']->deleteCalls
        || (!$absent && false !== strpos($message, 'file was removed'))) {
        throw new LogicException('Create failure/cleanup readback did not match case: ' . $chmodBehavior . '/' . $deleteBehavior);
    }
    if (file_exists($root.$failurePath)) {
        unlink($root.$failurePath);
    }
}
$GLOBALS['wp_filesystem']->chmodBehavior = '';
$GLOBALS['wp_filesystem']->deleteBehavior = '';
$replacement = '<div>Updated QA content, rollback required</div>';
$writePlan = $fs->writeText(array('path'=>$path,'content'=>$replacement),array('dry_run'=>true));
if (empty($writePlan['requires_active_content_acknowledgement']) ||
    file_get_contents($root.$path) !== $content) {
    throw new RuntimeException('Browser-active replacement preview mutated the target or hid its risk.');
}
$fail(static function()use($fs,$path,$replacement,$content) {
    $fs->writeText(array('path'=>$path,'content'=>$replacement,
        'expected_sha256'=>hash('sha256',$content)),array('dry_run'=>false));
}, 'HTML replacement without active-content acknowledgement');
$fail(static function()use($fs,$path,$replacement) {
    $fs->writeText(array('path'=>$path,'content'=>$replacement,
        'expected_sha256'=>str_repeat('0',64),'acknowledge_active_content'=>true),array('dry_run'=>false));
}, 'HTML replacement with stale fingerprint');
$fail(static function()use($fs,$path) {
    $fs->writeText(array('path'=>$path,'content'=>'{"api_key":"real-production-credential"}'),
        array('dry_run'=>true));
}, 'embedded secret in replacement content');
$GLOBALS['wpconn_file_edits_allowed'] = false;
$fail(static function()use($fs,$path,$replacement,$content) {
    $fs->writeText(array('path'=>$path,'content'=>$replacement,
        'expected_sha256'=>hash('sha256',$content),'acknowledge_active_content'=>true),
        array('dry_run'=>false));
}, 'WordPress file modification policy for replacement');
$GLOBALS['wpconn_file_edits_allowed'] = true;
$written = $fs->writeText(array('path'=>$path,'content'=>$replacement,
    'expected_sha256'=>hash('sha256',$content),'acknowledge_active_content'=>true),
    array('dry_run'=>false));
if (true !== ($written['readback_verified'] ?? null) || isset($writePlan['readback_verified']) ||
    ($written['fingerprint'] ?? null) !== $fs->readText(array('path'=>$path))['fingerprint'] ||
    file_get_contents($root.$path) !== $replacement ||
    ($written['after']['sha256'] ?? '') !== hash('sha256',$replacement) ||
    ($written['_rollback']['payload']['acknowledge_active_content'] ?? null) !== true) {
    throw new RuntimeException('Confirmed active-content replacement did not persist or preserve rollback acknowledgement.');
}
$restoredWrite = $fs->writeText($written['_rollback']['payload'],array('dry_run'=>false));
if (true !== ($restoredWrite['readback_verified'] ?? null) ||
    ($restoredWrite['fingerprint'] ?? null) !== $fs->readText(array('path'=>$path))['fingerprint'] ||
    file_get_contents($root.$path) !== $content ||
    ($restoredWrite['after']['sha256'] ?? '') !== hash('sha256',$content)) {
    throw new RuntimeException('Browser-active replacement rollback did not restore original bytes.');
}
// A failing filesystem write may already have truncated or changed the file.
// Recover once, verify actual bytes, and keep the requested operation failed.
$writeCases = array(
    array('partial_false', null, true),
    array('corrupt_true', null, true),
    array('partial_throw', null, true),
    array('partial_false', 'complete_false', true),
    array('partial_false', 'complete_throw', true),
    array('partial_false', 'false', false),
    array('partial_false', 'corrupt_true', false),
    array('partial_false', 'throw', false),
);
$expectedDiagnostics = array(
    'partial_false' => 'filesystem_unavailable',
    'corrupt_true' => 'persistence_unverified',
    'partial_throw' => 'unknown_failure',
);
foreach ($writeCases as $writeCase) {
    list($initialFailure, $recoveryBehavior, $recoveryExpected) = $writeCase;
    file_put_contents($root.$path, $content);
    $GLOBALS['wp_filesystem']->writeBehaviors = array($initialFailure, $recoveryBehavior);
    $GLOBALS['wp_filesystem']->writeCalls = 0;
    $failureMessage = '';
    try {
        $fs->writeText(array('path'=>$path, 'content'=>$replacement,
            'expected_sha256'=>hash('sha256',$content), 'acknowledge_active_content'=>true),
            array('dry_run'=>false));
    } catch (RuntimeException $error) {
        $failureMessage = $error->getMessage();
    }
    $restored = file_get_contents($root.$path) === $content;
    if ('' === $failureMessage || $restored !== $recoveryExpected ||
        $GLOBALS['wp_filesystem']->writeCalls !== 2) {
        throw new RuntimeException('Failed replacement did not attempt and verify one recovery: ' . $initialFailure . '/' . (string) $recoveryBehavior);
    }
    $expectedMessage = $recoveryExpected ? 'original file restored and verified' : 'manual recovery required';
    if (strpos($failureMessage, $expectedMessage) === false) {
        throw new RuntimeException('Failed replacement reported an incorrect recovery outcome: ' . $initialFailure . '/' . (string) $recoveryBehavior);
    }
    $diagnostic = Diagnostics::classify($failureMessage, true);
    if ($diagnostic['code'] !== $expectedDiagnostics[$initialFailure] || ! $diagnostic['reconcile_before_retry']) {
        throw new RuntimeException('Filesystem recovery hid the original failure diagnostic: ' . $initialFailure);
    }
}
// If verification itself throws, no claim of verified rollback is valid.
// Preserve the initial write failure as the causal error and flag manual
// reconciliation without exposing the backend's private diagnostic.
file_put_contents($root.$path, $content);
$GLOBALS['wp_filesystem']->writeBehaviors = array('partial_false', null);
$GLOBALS['wp_filesystem']->writeCalls = 0;
$GLOBALS['wp_filesystem']->failRecoveryReadback = true;
try {
    $caught = null;
    try {
        $fs->writeText(array('path'=>$path, 'content'=>$replacement,
            'expected_sha256'=>hash('sha256',$content), 'acknowledge_active_content'=>true),
            array('dry_run'=>false));
    } catch (RuntimeException $error) {
        $caught = $error;
    }
    if (!$caught || strpos($caught->getMessage(), 'manual recovery required') === false ||
        strpos($caught->getMessage(), 'private fixture detail') !== false ||
        !($caught->getPrevious() instanceof RuntimeException) ||
        strpos($caught->getPrevious()->getMessage(), 'could not write the target file') === false ||
        $GLOBALS['wp_filesystem']->writeCalls !== 2 || file_get_contents($root.$path) !== $content) {
        throw new RuntimeException('Recovery readback exception lost initial failure or misreported verification.');
    }
    $diagnostic = Diagnostics::classify($caught->getMessage(), true);
    if ($diagnostic['code'] !== 'filesystem_unavailable' || !$diagnostic['reconcile_before_retry']) {
        throw new RuntimeException('Unverified recovery lost reconciliation diagnostic.');
    }
} finally {
    $GLOBALS['wp_filesystem']->failRecoveryReadback = false;
}
$GLOBALS['wp_filesystem']->writeBehaviors = array();
file_put_contents($root.$path, $content);
if (FilesystemPolicy::affectsBrowserExecution('wp-content/plugins/sample/main.php')) {
    throw new RuntimeException('PHP must retain its separate parser/capability safety path.');
}

$deletePlan = $fs->deleteText(array('path'=>$path),array('dry_run'=>true));
if (empty($deletePlan['requires_active_content_acknowledgement'])) {
    throw new RuntimeException('HTML deletion preview did not declare browser-active asset.');
}
$fail(static function() use($fs,$path,$content) {
    $fs->deleteText(array('path'=>$path,'expected_sha256'=>hash('sha256',$content)),array('dry_run'=>false));
},'HTML deletion without active-content acknowledgement');
if (!is_file($root.$path) || $deletePlan['before']['sha256'] !== hash('sha256',$content)) {
    throw new RuntimeException('Deletion plan missing original fingerprint.');
}
$fail(static function()use($fs,$path) {
    $fs->deleteText(array('path'=>$path,'expected_sha256'=>str_repeat('0',64),'acknowledge_active_content'=>true),array('dry_run'=>false));
},'delete with stale SHA');
$deleted = $fs->deleteText(array(
    'path'=>$path,'expected_sha256'=>hash('sha256',$content),'acknowledge_active_content'=>true),array('dry_run'=>false));
if (file_exists($root.$path) || $deleted['_rollback']['action']!=='filesystem.create_text' ||
    $deleted['_rollback']['payload']['content'] !== $content) {
    throw new RuntimeException('Deletion readback or rollback failed.');
}
if (($deleted['_rollback']['payload']['acknowledge_active_content'] ?? null) !== true) {
    throw new RuntimeException('Browser-active restore does not preserve approved acknowledgement.');
}
$fs->createText($deleted['_rollback']['payload'],array('dry_run'=>false));
if (file_get_contents($root.$path)!==$content) throw new RuntimeException('Deletion rollback failed.');
$GLOBALS['wpconn_file_edits_allowed'] = false;
$fail(static function()use($fs,$path,$content) {
    $fs->deleteText(array('path'=>$path,'expected_sha256'=>hash('sha256',$content),'acknowledge_active_content'=>true),array('dry_run'=>false));
},'server file modification policy');
$GLOBALS['wpconn_file_edits_allowed'] = true;
$GLOBALS['wpconn_file_permissions'] = false;
$fail(static function()use($fs,$path) {
    $fs->deleteText(array('path'=>$path),array('dry_run'=>true));
},'WordPress edit capability');
$GLOBALS['wpconn_file_permissions'] = true;
foreach (array(
    'wp-config.php',
    'wp-admin/index.html',
    'wp-content/plugins/wordpressconnector/assets/new.js',
    'wp-content/themes/fixture/functions.php',
    'wp-content/themes/fixture/style.css',
    'wp-content/themes/fixture/theme.json',
    'wp-content/themes/fixture/.htaccess',
    'wp-content/uploads/test.html',
    'wp-content/themes/fixture/assets/../evil.html',
) as $unsafe) {
    $fail(static function() use($unsafe) {
        FilesystemPolicy::assertLifecycleText($unsafe);
    },$unsafe);
}
if (!FilesystemPolicy::affectsBrowserExecution($path) ||
    !FilesystemPolicy::affectsBrowserExecution('wp-content/themes/fixture/assets/app.js') ||
    !FilesystemPolicy::affectsBrowserExecution('wp-content/themes/fixture/assets/styles.css') ||
    FilesystemPolicy::affectsBrowserExecution('wp-content/themes/fixture/assets/notes.txt')) {
    throw new RuntimeException('Active browser code classification is incorrect.');
}
if (FilesystemPolicy::assertLifecycleText($path)!==$path) {
    throw new RuntimeException('Safe file lifecycle path rejected.');
}
$removeFixtureTree = null;
$removeFixtureTree = static function (string $path) use (&$removeFixtureTree): void {
    if (is_dir($path) && ! is_link($path)) {
        foreach (scandir($path) ?: array() as $entry) {
            if ('.' === $entry || '..' === $entry) continue;
            $removeFixtureTree($path . DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($path);
        return;
    }
    @unlink($path);
};
$removeFixtureTree($root);
echo "Private plugin directory, update status, and safe file lifecycle contracts OK\n";
