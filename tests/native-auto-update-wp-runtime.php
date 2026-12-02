<?php
/**
 * Integration fixture for disposable GitHub Actions WordPress installations.
 * Never execute against a client or production site.
 */
// wp eval-file wraps this fixture in eval(); strict_types is not legal here.

if (! defined('WP_CLI') || ! WP_CLI || getenv('GITHUB_ACTIONS') !== 'true' ||
    getenv('WPCONNECTOR_QA_DISPOSABLE') !== '1' ||
    wp_get_environment_type() !== 'local' ||
    home_url('/') !== 'http://127.0.0.1:8765/' ||
    realpath(ABSPATH) !== realpath(getenv('RUNNER_TEMP') . '/connector-update-wordpress')) {
    throw new RuntimeException('This test requires the exact disposable CI WordPress instance.');
}
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
$check = static function (bool $ok, string $label): void {
    if (! $ok) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
};
$plugin = 'wordpressconnector/wordpressconnector.php';
$uri = 'https://github.com/Yolol100/wordpressconnector';
$asset = $uri . '/releases/download/v1.20.19/wordpressconnector.zip';
$zip = realpath(getenv('WPCONNECTOR_QA_PACKAGE'));
$check(is_string($zip) && $zip === realpath(getenv('RUNNER_TEMP') . '/candidate/wordpressconnector.zip'), 'exact local candidate ZIP');
$packageDigest = hash_file('sha256', $zip);
$check(hash_equals(getenv('WPCONNECTOR_QA_SHA256'), $packageDigest), 'exact candidate digest');
$checksum = $packageDigest . "  wordpressconnector.zip\n";
$metadata = array(
    'tag_name' => 'v1.20.19',
    'target_commitish' => '32ba65c4ac7ed4d2a62816eaaa3a0b58440aabf2',
    'draft' => false, 'prerelease' => false,
    'assets' => array(
        array('name' => 'wordpressconnector.zip', 'browser_download_url' => $asset, 'digest' => 'sha256:' . $packageDigest),
        array('name' => 'wordpressconnector.zip.sha256', 'browser_download_url' => $asset . '.sha256', 'digest' => 'sha256:' . hash('sha256', $checksum)),
        array('name' => 'wordpressconnector.spdx.json', 'browser_download_url' => dirname($asset) . '/wordpressconnector.spdx.json'),
    ),
);
$downloads = 0;
$corrupt = false;
$fixture = static function ($pre, $args, $url) use ($metadata, $checksum, $asset, $zip, &$downloads, &$corrupt) {
    $response = static function (string $body, array $headers = array()): array {
        return array('headers' => $headers, 'body' => $body, 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
    };
    if ($url === 'https://api.github.com/repos/Yolol100/wordpressconnector/releases/latest') {
        return $response(wp_json_encode($metadata), array('content-type' => 'application/json'));
    }
    if ($url === $asset . '.sha256') {
        return $response($checksum);
    }
    if ($url === $asset) {
        ++$downloads;
        if (empty($args['stream']) || ! is_string($args['filename'] ?? null)) {
            throw new RuntimeException('Core must receive a streamed and verified fixture ZIP.');
        }
        $bytes = file_get_contents($zip) . ($corrupt ? 'deliberately-corrupt-test-suffix' : '');
        if (file_put_contents($args['filename'], $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Fixture stream write failed.');
        }
        $result = $response('', array('content-type' => 'application/zip'));
        $result['filename'] = $args['filename'];
        return $result;
    }
    if (in_array($url, array('https://api.wordpress.org/plugins/update-check/1.1/', 'http://api.wordpress.org/plugins/update-check/1.1/'), true)) {
        return $response('{"plugins":{},"no_update":{},"translations":[]}');
    }
    // Allow only the real, local WordPress fatal-error loopback. No public
    // network calls or any customer-site data are permitted by this fixture.
    $parts = wp_parse_url($url);
    if (($parts['scheme'] ?? '') === 'http' && ($parts['host'] ?? '') === '127.0.0.1' &&
        ($parts['port'] ?? null) === 8765 && ($parts['path'] ?? '') === '/') {
        return $pre;
    }
    return new WP_Error('connector_fixture_network_blocked', 'Non-fixture HTTP request blocked.');
};
add_filter('pre_http_request', $fixture, 10, 3);
$check(is_plugin_active($plugin) && defined('WPCONNECTOR_VERSION'), 'plugin active and loaded');
if (WPCONNECTOR_VERSION === '1.20.19') {
    $check(get_option('connector_update_qa_sentinel') === 'retained', 'database marker survived update in fresh process');
    $check(in_array($plugin, (array) get_site_option('auto_update_plugins', array()), true), 'explicit opt-in survived update');
    delete_site_transient('update_plugins');
    wp_update_plugins();
    $updates = get_site_transient('update_plugins');
    $equal = $updates->no_update[$plugin] ?? null;
    $check(is_object($equal) && $equal->new_version === '1.20.19' && $equal->package === '' &&
        empty($equal->autoupdate) && ! isset($updates->response[$plugin]), 'actual Core equal-version no_update metadata');
    $archive = new ZipArchive();
    $check($archive->open($zip, ZipArchive::RDONLY) === true, 'candidate archive readable');
    $count = 0;
    for ($i = 0; $i < $archive->numFiles; ++$i) {
        $name = $archive->getNameIndex($i);
        $bytes = $archive->getFromIndex($i);
        $check(is_string($name) && strpos($name, 'wordpressconnector/') === 0 && is_string($bytes) &&
            is_file(WP_PLUGIN_DIR . '/' . $name) &&
            hash_equals(hash('sha256', $bytes), hash_file('sha256', WP_PLUGIN_DIR . '/' . $name)), 'installed candidate file matches archive: ' . $name);
        ++$count;
    }
    $archive->close();
    $actual = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(WP_PLUGIN_DIR . '/wordpressconnector', FilesystemIterator::SKIP_DOTS));
    $installedCount = 0;
    foreach ($actual as $entry) {
        if ($entry->isFile() || $entry->isLink()) {
            ++$installedCount;
        }
    }
    $check($installedCount === $count, 'exact installed candidate file set; no stale files');
    $check(isset(rest_get_server()->get_routes()['/webactueel-wordpress-connector/v1/presence']), 'new plugin REST bootstrap');
    echo "FRESH PROCESS ACCEPTANCE PASS\n";
    return;
}
$check(WPCONNECTOR_VERSION === '1.20.10', 'published baseline 1.20.10');
$check(get_filesystem_method(array(), WP_PLUGIN_DIR) === 'direct', 'native direct filesystem available');
if (! defined('DOING_CRON')) {
    define('DOING_CRON', true);
}
$check(wp_doing_cron(), 'WordPress background-update context');
update_option('connector_update_qa_sentinel', 'retained');
$before = hash_file('sha256', WP_PLUGIN_DIR . '/' . $plugin);
$offer = static function () use ($plugin, $check): object {
    delete_site_transient('update_plugins');
    wp_update_plugins();
    $transient = get_site_transient('update_plugins');
    $item = $transient->response[$plugin] ?? null;
    $check(is_object($item) && $item->new_version === '1.20.19' &&
        $item->plugin === $plugin && empty($item->autoupdate), 'actual Core native update offer');
    return $item;
};
$item = $offer();
$updater = new WP_Automatic_Updater();
update_site_option('auto_update_plugins', array());
$check(! $updater->should_update('plugin', $item, WP_PLUGIN_DIR) &&
    $updater->update('plugin', $item) === false && $downloads === 0, 'no update without per-plugin opt-in');
update_site_option('auto_update_plugins', array($plugin));
$check($updater->should_update('plugin', $item, WP_PLUGIN_DIR), 'explicit per-plugin opt-in permits automatic updater');
add_filter('automatic_updater_disabled', '__return_true');
$check(! $updater->should_update('plugin', $item, WP_PLUGIN_DIR) &&
    $updater->update('plugin', $item) === false && $downloads === 0, 'global policy still blocks update');
remove_filter('automatic_updater_disabled', '__return_true');
$corrupt = true;
$bad = $updater->update('plugin', $offer());
$check(is_wp_error($bad) && $downloads === 1, 'corrupted streamed package rejected by native upgrader');
$check(is_plugin_active($plugin) && hash_equals($before, hash_file('sha256', WP_PLUGIN_DIR . '/' . $plugin)), 'corruption left old active plugin intact');
$corrupt = false;
$result = (new WP_Automatic_Updater())->update('plugin', $offer());
$check(! is_wp_error($result) && $result !== false && $downloads === 2, 'actual WordPress automatic updater installed verified candidate');
clearstatcache(true, WP_PLUGIN_DIR . '/' . $plugin);
$installed = get_plugin_data(WP_PLUGIN_DIR . '/' . $plugin, false, false);
$check($installed['Version'] === '1.20.19' && is_plugin_active($plugin), 'candidate installed and active');
$check(get_option('connector_update_qa_sentinel') === 'retained', 'database marker retained');
echo "AUTOMATIC UPGRADE PASS\n";
