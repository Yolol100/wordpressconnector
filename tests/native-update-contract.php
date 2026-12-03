<?php

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Runtime {
    final class Registry
    {
        public $actions = array();
        public function register(string $name, $handler, array $options = array()): void
        {
            $this->actions[$name] = $options;
        }
    }
}

namespace {
    $GLOBALS['native_hooks'] = array();
    $GLOBALS['test_release_version'] = '0.0.0';
    $GLOBALS['test_release_status'] = 200;
    $GLOBALS['release_calls'] = 0;
    $GLOBALS['download_calls'] = 0;
    $GLOBALS['notice_actions'] = array();
    $GLOBALS['wp_site_transients'] = array();
    $GLOBALS['test_can_update_plugins'] = true;

    class WP_Error
    {
        private $message;
        public function __construct(string $code = 'failed', string $message = '') { $this->message = $message; }
        public function get_error_message(): string { return $this->message; }
    }
    function add_filter(string $name, $callback, int $priority = 10, int $args = 1): void
    {
        $GLOBALS['native_hooks'][$name] = array('callback' => $callback, 'args' => $args);
    }
    function add_action(string $name, $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $GLOBALS['notice_actions'][$name] = array('callback' => $callback, 'priority' => $priority);
    }
    function get_site_transient($name) { return $GLOBALS['wp_site_transients'][$name] ?? false; }
    function set_site_transient($name, $value, $expiration = 0): bool {
        $GLOBALS['wp_site_transients'][$name] = $value;
        return true;
    }
    function current_user_can($capability): bool { return $GLOBALS['test_can_update_plugins']; }
    function admin_url($path): string { return 'https://example.com/wp-admin/' . $path; }
    function wp_nonce_url($url, $action): string { return $url . '&_wpnonce=fixture'; }
    function esc_url($url): string { return $url; }
    function esc_html__($text, $domain): string { return $text; }
    function __($text, $domain = ''): string { return $text; }
    function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
    function wp_create_nonce(string $action): string { return 'fixture-' . $action; }
    function wp_verify_nonce(string $nonce, string $action) { return hash_equals(wp_create_nonce($action), $nonce) ? 1 : false; }
    function wp_unslash($value) { return stripslashes($value); }
    function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    function wp_safe_remote_get(string $url, array $options = array())
    {
        ++$GLOBALS['release_calls'];
        if (isset($GLOBALS['test_http_failure']) && false !== strpos($url, $GLOBALS['test_http_failure'])) {
            return new WP_Error('synthetic_transport_failure', 'qa_private_release_transport_diagnostic_758e');
        }
        if (false !== strpos($url, '/releases/latest')) {
            $tag = 'v' . $GLOBALS['test_release_version'];
            $prefix = 'https://github.com/Yolol100/wordpressconnector/releases/download/' . $tag . '/';
            $checksum = str_repeat('a', 64) . "  wordpressconnector.zip\n";
            return array('code' => $GLOBALS['test_release_status'], 'body' => json_encode(array(
                'tag_name' => $tag, 'draft' => false, 'prerelease' => false,
                'assets' => array(
                    array('name' => 'wordpressconnector.zip', 'browser_download_url' => $prefix . 'wordpressconnector.zip', 'digest' => 'sha256:' . str_repeat('a', 64)),
                    array('name' => 'wordpressconnector.zip.sha256', 'browser_download_url' => $prefix . 'wordpressconnector.zip.sha256', 'digest' => 'sha256:' . hash('sha256', $checksum)),
                    array('name' => 'wordpressconnector.spdx.json', 'browser_download_url' => $prefix . 'wordpressconnector.spdx.json'),
                ),
            )));
        }
        if (false !== strpos($url, '.sha256')) {
            return array('code' => 200, 'body' => str_repeat('a', 64) . "  wordpressconnector.zip\n");
        }
        if (preg_match('#^https://github\\.com/Yolol100/wordpressconnector/releases/download/v[0-9]+\\.[0-9]+\\.[0-9]+/wordpressconnector\\.zip$#', $url)) {
            ++$GLOBALS['download_calls'];
            if (true !== ($options['stream'] ?? null)
                || ! is_string($options['filename'] ?? null)
                || ! is_file($options['filename'])
                || ($options['limit_response_size'] ?? 0) !== 20971521
                || true !== ($options['sslverify'] ?? null)) {
                throw new \RuntimeException('The native update must require bounded verified HTTP streaming.');
            }
            return new WP_Error('test_no_download', 'Synthetic bounded stream refuses downloads.');
        }
        return new WP_Error('unexpected_url', 'Unexpected request.');
    }
    function wp_remote_retrieve_response_code(array $response): int { return (int) $response['code']; }
    function wp_remote_retrieve_body(array $response): string { return (string) $response['body']; }
    require_once __DIR__ . '/fixtures/direct-file-delete-fixture.php';
    $GLOBALS['native_update_temp_files'] = array();
    function wp_tempnam(string $filename) {
        $path = tempnam(sys_get_temp_dir(), 'connector-native-');
        if (is_string($path)) $GLOBALS['native_update_temp_files'][] = $path;
        return $path;
    }

    $root = dirname(__DIR__);
    $bootstrap = (string) file_get_contents($root . '/plugin/wordpressconnector/wordpressconnector.php');
    if (false === strpos($bootstrap, 'Update URI: https://github.com/Yolol100/wordpressconnector')
        || ! preg_match('/Version:\s*(\d+\.\d+\.\d+)/', $bootstrap, $version)) {
        throw new \RuntimeException('Native Update URI or plugin version missing.');
    }
    define('WPCONNECTOR_VERSION', $version[1]);
    $newVersionParts = explode('.', $version[1]);
    $newVersionParts[2] = (string) ((int) $newVersionParts[2] + 1);
    $newerVersion = implode('.', $newVersionParts);
    $GLOBALS['test_release_version'] = $newerVersion;
    require_once $root . '/plugin/wordpressconnector/includes/Adapters/class-connectorupdateadapter.php';
    $adapter = new \Webactueel\WordPressConnector\Adapters\ConnectorUpdateAdapter();
    $registry = new \Webactueel\WordPressConnector\Runtime\Registry();
    $adapter->register($registry);

    foreach (array('connector.update.check', 'connector.update.apply') as $action) {
        if (! isset($registry->actions[$action])) throw new \RuntimeException('Existing action missing: ' . $action);
    }
    foreach (array('update_plugins_github.com', 'upgrader_pre_download') as $name) {
        if (! isset($GLOBALS['native_hooks'][$name]) || 4 !== $GLOBALS['native_hooks'][$name]['args']) {
            throw new \RuntimeException('Native update hook missing: ' . $name);
        }
    }

    $uri = 'https://github.com/Yolol100/wordpressconnector';
    $plugin = 'wordpressconnector/wordpressconnector.php';
    $meta = array('UpdateURI' => $uri, 'Version' => $version[1]);
    $update = $adapter->nativeUpdateOffer(false, $meta, $plugin, array('nl_NL'));
    if (! is_array($update) || $update['version'] !== $newerVersion || $update['slug'] !== 'wordpressconnector'
        || ! isset($update['package']) || false === strpos($update['package'], '/v' . $newerVersion . '/wordpressconnector.zip')
        || $update['autoupdate'] !== false) {
        throw new \RuntimeException('Canonical native update was not offered.');
    }
    $calls = $GLOBALS['release_calls'];
    if (false !== $adapter->nativeUpdateOffer(false, $meta, 'some-other-plugin/main.php', array())
        || false !== $adapter->nativeUpdateOffer(false, array('UpdateURI' => 'https://other.example/plugin', 'Version' => '1.0'), $plugin, array())
        || $calls !== $GLOBALS['release_calls']) {
        throw new \RuntimeException('Native updater affected an unrelated plugin.');
    }
    $equal = $adapter->nativeUpdateOffer(false, array('UpdateURI' => $uri, 'Version' => $newerVersion), $plugin, array());
    if (! is_array($equal) || $equal['version'] !== $newerVersion || $equal['id'] !== $uri
        || '' !== $equal['package'] || false !== $equal['autoupdate']) {
        throw new \RuntimeException('Equal-version metadata must preserve Core opt-in without an installable package.');
    }
    // WordPress Core routes equal versions into no_update, which is used
    // by WP_Plugins_List_Table to recognize update-supported plugins.
    if (version_compare($equal['version'], $newerVersion, '>')) {
        throw new \RuntimeException('Equal release would be treated as an upgrade.');
    }
    $GLOBALS['test_release_version'] = '1.18.9';
    if (false !== $adapter->nativeUpdateOffer(false, $meta, $plugin, array())) {
        throw new \RuntimeException('Native updater offered a downgrade.');
    }
    $GLOBALS['test_release_status'] = 503;
    if (false !== $adapter->nativeUpdateOffer(false, $meta, $plugin, array())) {
        throw new \RuntimeException('Failed release source did not fail closed.');
    }
    $GLOBALS['test_release_version'] = $newerVersion;
    $GLOBALS['test_release_status'] = 200;

    $hook = array('plugin' => $plugin, 'type' => 'plugin', 'action' => 'update');
    if (false !== $adapter->verifiedNativeDownload(false, $update['package'], null, array('plugin' => 'other/file.php'))) {
        throw new \RuntimeException('Native downloader intercepted another plugin.');
    }
    if (! is_wp_error($adapter->verifiedNativeDownload('/tmp/foreign.zip', $update['package'], null, $hook))) {
        throw new \RuntimeException('Native updater trusted another pre-download handler.');
    }
    if (! is_wp_error($adapter->verifiedNativeDownload(false, 'https://evil.example/package.zip', null, $hook))
        || 0 !== $GLOBALS['download_calls']) {
        throw new \RuntimeException('Native updater allowed an untrusted ZIP URI.');
    }
    if (! is_wp_error($adapter->verifiedNativeDownload(false, $update['package'], null, $hook))
        || 1 !== $GLOBALS['download_calls']) {
        throw new \RuntimeException('Verified-download failure did not stop the update.');
    }

    // WordPress Plugin_Upgrader::bulk_upgrade() omits type/action in hook_extra.
    // The connector still MUST verify its own ZIP before the bulk installer runs.
    $bulkHook = array('plugin' => $plugin, 'temp_backup' => array('slug' => 'wordpressconnector'));
    if (! is_wp_error($adapter->verifiedNativeDownload(false, 'https://evil.example/package.zip', null, $bulkHook))
        || 1 !== $GLOBALS['download_calls']) {
        throw new \RuntimeException('Bulk update skipped the connector package authenticity check.');
    }
    if (! is_wp_error($adapter->verifiedNativeDownload(false, $update['package'], null, $bulkHook))
        || 2 !== $GLOBALS['download_calls']) {
        throw new \RuntimeException('Bulk updater bypassed the verified ZIP download or failed open.');
    }
    foreach (array(array('type' => 'theme'), array('action' => 'install')) as $conflict) {
        if (false !== $adapter->verifiedNativeDownload(false, $update['package'], null, array_merge($bulkHook, $conflict))
            || 2 !== $GLOBALS['download_calls']) {
            throw new \RuntimeException('Conflicting update target incorrectly accepted.');
        }
    }

    // A new GitHub release must appear in the native Plugins update transient
    // even when WordPress Core's hourly update check has not run.
    $GLOBALS['wp_site_transients']['update_plugins'] = (object) array(
        'last_checked' => time(),
        'response' => array('other/keep.php' => (object) array('id' => 'https://other.example')),
        'no_update' => array('other/nochange.php' => (object) array('id' => 'other')),
        'checked' => array($plugin => $version[1]),
    );
    $priorCalls = $GLOBALS['release_calls'];
    if (! $adapter->refreshNativeUpdateNotice()) {
        throw new \RuntimeException('Targeted update notice refresh did not complete.');
    }
    $notice = $GLOBALS['wp_site_transients']['update_plugins'];
    $new = $notice->response[$plugin] ?? null;
    if (! is_object($new) || $new->new_version !== $newerVersion ||
        $new->plugin !== $plugin || $new->id !== $uri ||
        ! isset($notice->response['other/keep.php']) ||
        ! isset($notice->no_update['other/nochange.php']) ||
        $notice->last_checked !== $GLOBALS['wp_site_transients']['update_plugins']->last_checked) {
        throw new \RuntimeException('Native update notice missing or another plugin was changed.');
    }
    $callsAfter = $GLOBALS['release_calls'];
    $adapter->refreshNativeUpdateNotice();
    if ($GLOBALS['release_calls'] !== $callsAfter || $callsAfter !== $priorCalls + 1) {
        throw new \RuntimeException('Bounded update notice polling made repeated GitHub API calls.');
    }
    $list = $adapter->pluginActionLinks(array('deactivate' => 'keep'));
    if (!isset($list['deactivate'], $list['wpconnector-refresh']) ||
        strpos($list['wpconnector-refresh'], 'wpconnector_check_updates') === false) {
        throw new \RuntimeException('Manual GitHub release refresh missing from Plugins row.');
    }
    $GLOBALS['test_can_update_plugins'] = false;
    if (false !== $adapter->refreshNativeUpdateNotice(true) ||
        count($adapter->pluginActionLinks(array())) !== 0) {
        throw new \RuntimeException('Unprivileged visitor can trigger an update check.');
    }
    $GLOBALS['test_can_update_plugins'] = true;
    // An equal/older GitHub release clears only a previous connector offer.
    $GLOBALS['test_release_version'] = $version[1];
    if (! $adapter->refreshNativeUpdateNotice(true) ||
        isset($GLOBALS['wp_site_transients']['update_plugins']->response[$plugin]) ||
        ! isset($GLOBALS['wp_site_transients']['update_plugins']->response['other/keep.php'])) {
        throw new \RuntimeException('Installed version did not clear its own stale native update.');
    }
    $current = $GLOBALS['wp_site_transients']['update_plugins']->no_update[$plugin] ?? null;
    if (! is_object($current) || $current->new_version !== $version[1] || $current->plugin !== $plugin
        || $current->id !== $uri || '' !== $current->package || false !== $current->autoupdate
        || ! isset($GLOBALS['wp_site_transients']['update_plugins']->no_update['other/nochange.php'])) {
        throw new \RuntimeException('Current version is missing safe Core no_update metadata.');
    }
    // The next approved release must replace no_update with a normal offer,
    // without setting automatic update consent or installing anything.
    $GLOBALS['test_release_version'] = $newerVersion;
    if (! $adapter->refreshNativeUpdateNotice(true) ||
        isset($GLOBALS['wp_site_transients']['update_plugins']->no_update[$plugin]) ||
        $GLOBALS['wp_site_transients']['update_plugins']->response[$plugin]->new_version !== $newerVersion ||
        false !== $GLOBALS['wp_site_transients']['update_plugins']->response[$plugin]->autoupdate) {
        throw new \RuntimeException('New release failed to replace current-version metadata safely.');
    }
    $GLOBALS['test_release_version'] = $version[1];
    if (! $adapter->refreshNativeUpdateNotice(true)) {
        throw new \RuntimeException('Current-version refresh failed.');
    }
    $GLOBALS['test_release_version'] = '1.18.9';
    if (! $adapter->refreshNativeUpdateNotice(true) ||
        isset($GLOBALS['wp_site_transients']['update_plugins']->response[$plugin]) ||
        isset($GLOBALS['wp_site_transients']['update_plugins']->no_update[$plugin]) ||
        ! isset($GLOBALS['wp_site_transients']['update_plugins']->no_update['other/nochange.php'])) {
        throw new \RuntimeException('Older release retained stale connector metadata or affected another plugin.');
    }
    // A conflicting update provider must not be silently displaced by the
    // equal-version manual refresh.
    $GLOBALS['test_release_version'] = $version[1];
    $conflicting = (object) array('id' => 'https://other.example/provider');
    $GLOBALS['wp_site_transients']['update_plugins']->response[$plugin] = $conflicting;
    if (! $adapter->refreshNativeUpdateNotice(true) ||
        $GLOBALS['wp_site_transients']['update_plugins']->response[$plugin] !== $conflicting ||
        isset($GLOBALS['wp_site_transients']['update_plugins']->no_update[$plugin])) {
        throw new \RuntimeException('Equal release displaced a conflicting native offer.');
    }
    unset($GLOBALS['wp_site_transients']['update_plugins']->response[$plugin]);
    // Failed release API must not overwrite unrelated or existing update data.
    $GLOBALS['test_release_status'] = 503;
    $beforeFailure = serialize($GLOBALS['wp_site_transients']['update_plugins']);
    if (false !== $adapter->refreshNativeUpdateNotice(true) ||
        serialize($GLOBALS['wp_site_transients']['update_plugins']) !== $beforeFailure) {
        throw new \RuntimeException('GitHub outage changed the native update notices.');
    }
    foreach (array('load-plugins.php', 'load-update-core.php', 'admin_post_wpconnector_check_updates') as $hook) {
        if (!isset($GLOBALS['notice_actions'][$hook])) {
            throw new \RuntimeException('Native Plugins update refresh hook missing: ' . $hook);
        }
    }

    // WordPress action callbacks must return void; direct callers still receive booleans.
    foreach (array('load-plugins.php', 'load-update-core.php') as $hook) {
        $callback = $GLOBALS['notice_actions'][$hook]['callback'];
        if (! is_callable($callback) || null !== call_user_func($callback)) {
            throw new \RuntimeException('Registered WordPress update action must return void: ' . $hook);
        }
        $GLOBALS['test_can_update_plugins'] = false;
        $priorRequests = $GLOBALS['release_calls'];
        if (null !== call_user_func($callback) || $priorRequests !== $GLOBALS['release_calls']) {
            throw new \RuntimeException('WordPress update action must reject an unprivileged caller.');
        }
        $GLOBALS['test_can_update_plugins'] = true;
    }

    // The checked notice must not be spoofable with a crafted plugins.php URL.
    foreach (array(
        array('wpconnector_update_checked' => '1'),
        array('wpconnector_update_checked' => '1', 'wpconnector_notice_nonce' => 'invalid'),
        array('wpconnector_update_checked' => '<b>1</b>', 'wpconnector_notice_nonce' => wp_create_nonce('wpconnector_checked_notice')),
    ) as $forgedNotice) {
        $_GET = $forgedNotice;
        ob_start();
        $adapter->checkedNotice();
        $noticeHtml = ob_get_clean();
        if ('' !== $noticeHtml) {
            throw new \RuntimeException('Untrusted or malformed URL created a forged update success notice.');
        }
    }

    $_GET = array(
        'wpconnector_update_checked' => '1',
        'wpconnector_notice_nonce' => wp_create_nonce('wpconnector_checked_notice'),
    );
    ob_start();
    $adapter->checkedNotice();
    $verifiedNotice = ob_get_clean();
    if (false === strpos($verifiedNotice, 'GitHub release checked.')) {
        throw new \RuntimeException('Verified update notice was suppressed.');
    }
    $GLOBALS['test_can_update_plugins'] = false;
    ob_start();
    $adapter->checkedNotice();
    if ('' !== ob_get_clean()) {
        throw new \RuntimeException('Unprivileged visitor saw the protected update notice.');
    }
    $GLOBALS['test_can_update_plugins'] = true;
    unset($_GET['wpconnector_update_checked'], $_GET['wpconnector_notice_nonce']);

    // Transport failures must not expose arbitrary provider diagnostics through the connector.
    $GLOBALS['test_http_failure'] = '/releases/latest';
    try {
        $adapter->check();
        throw new \RuntimeException('Release transport failure was accepted.');
    } catch (\RuntimeException $error) {
        if ('Canonical WordPress Connector release metadata is unavailable.' !== $error->getMessage()) {
            throw $error;
        }
    }
    $GLOBALS['test_http_failure'] = '.sha256';
    $checksum = new \ReflectionMethod($adapter, 'checksum');
    if (PHP_VERSION_ID < 80100) { $checksum->setAccessible(true); }
    try {
        $checksum->invoke($adapter, 'https://github.com/Yolol100/wordpressconnector/releases/download/v'.$newerVersion.'/wordpressconnector.zip.sha256', 'sha256:'.str_repeat('a', 64));
        throw new \RuntimeException('Checksum transport failure was accepted.');
    } catch (\RuntimeException $error) {
        if ('Connector checksum asset could not be downloaded.' !== $error->getMessage()) {
            throw $error;
        }
    }
    unset($GLOBALS['test_http_failure']);

    if (count($GLOBALS['native_update_temp_files']) < 2) {
        throw new RuntimeException('Expected rejected native update download fixtures.');
    }
    foreach ($GLOBALS['native_update_temp_files'] as $path) {
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Rejected native update left temporary package residue.');
        }
    }
    echo "native plugin update offers, single and bulk verified download gates OK\n";
}
