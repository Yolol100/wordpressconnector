<?php

if (! function_exists('rest_get_server') || ! function_exists('register_rest_route')) {
    throw new RuntimeException('WordPress REST server unavailable.');
}
$runtimeReads = 0;
$runtimePermissions = 0;
$registerFixtures = static function () use (&$runtimeReads, &$runtimePermissions): void {
    $read = static function () use (&$runtimeReads) { ++$runtimeReads; return array('secret' => 'never'); };
    $permission = static function () use (&$runtimePermissions) { ++$runtimePermissions; return true; };
    register_rest_route('connector-fixture/v1', '/catalog', array(
        array('methods' => \WP_REST_Server::READABLE, 'callback' => $read, 'permission_callback' => $permission),
        array('methods' => \WP_REST_Server::CREATABLE, 'callback' => $read, 'permission_callback' => $permission),
    ));
    register_rest_route('connector-fixture/v1', '/customer-credentials', array(
        'methods' => 'GET',
        'callback' => static function () use (&$runtimeReads) { ++$runtimeReads; return array('secret' => 'never'); },
        'permission_callback' => static function () use (&$runtimePermissions) { ++$runtimePermissions; return true; },
    ));
};
if (did_action('rest_api_init')) {
    $registerFixtures();
} else {
    add_action('rest_api_init', $registerFixtures);
}
rest_get_server();

$adapter = new \Webactueel\WordPressConnector\Adapters\DiscoveryAdapter();
$catalog = $adapter->restCatalog(array('namespace' => 'connector-fixture/v1'), array());
if (true !== ($catalog['available'] ?? false) || 1 !== ($catalog['total'] ?? 0) ||
    '/connector-fixture/v1/catalog' !== ($catalog['routes'][0]['route_pattern'] ?? '') ||
    true !== in_array('GET', $catalog['routes'][0]['advertised_methods'] ?? array(), true) ||
    true !== in_array('POST', $catalog['routes'][0]['advertised_methods'] ?? array(), true)) {
    throw new RuntimeException('Live WordPress route discovery failed.');
}
if ($runtimeReads !== 0 || $runtimePermissions !== 0 || ! empty($catalog['execution_enabled'])) {
    throw new RuntimeException('REST inventory invoked a provider callback or permission check.');
}
$repeat = $adapter->restCatalog(array('namespace' => 'connector-fixture/v1'), array());
if ($repeat !== $catalog) {
    throw new RuntimeException('REST inventory is not deterministic within runtime.');
}
echo 'REST discovery runtime OK (' . get_bloginfo('version') . ").\n";


// Exercise native auto-update readiness against actual WordPress option
// persistence, not mocked get_site_option(). Restrict synthetic writes to
// the disposable GitHub-hosted WordPress runtime installed by ci.yml.
$runtimeRoot = getenv('RUNNER_TEMP');
if (! defined('WP_CLI') || ! WP_CLI || 'true' !== getenv('GITHUB_ACTIONS')
    || ! is_string($runtimeRoot) || '' === $runtimeRoot
    || false === realpath($runtimeRoot . '/wordpress')
    || realpath(ABSPATH) !== realpath($runtimeRoot . '/wordpress')
    || 'http://wordpress.test' !== home_url()
    || is_multisite() || ! current_user_can('manage_options')) {
    throw new RuntimeException('Native update readiness runtime requires the isolated CI WordPress administrator fixture.');
}
$readiness = new \Webactueel\WordPressConnector\Adapters\ConnectionReadinessAdapter();
$optionName = 'auto_update_plugins';
$absent = new stdClass();
$original = get_site_option($optionName, $absent);
$networkRequests = 0;
$denyRemote = static function () use (&$networkRequests) {
    ++$networkRequests;
    throw new RuntimeException('Readiness inspection attempted an external HTTP request.');
};
add_filter('pre_http_request', $denyRemote, 10, 0);
try {
    foreach (array(
        array(array(), false),
        array(array('another-plugin/another-plugin.php'), false),
        array(array('wordpressconnector/wordpressconnector.php', 'another-plugin/another-plugin.php'), true),
        array('invalid-stored-value', null),
    ) as $case) {
        update_site_option($optionName, $case[0]);
        if (get_site_option($optionName, $absent) !== $case[0]) {
            throw new RuntimeException('Synthetic native auto-update option failed database readback.');
        }
        $result = $readiness->inspect();
        $native = $result['management']['connector_auto_update'] ?? array();
        if (! array_key_exists('native_opt_in_recorded', $native)
            || $native['native_opt_in_recorded'] !== $case[1]
            || ($native['background_execution_verified'] ?? null) !== false
            || ($result['read_only'] ?? null) !== true
            || ($result['management']['site_write_verified'] ?? null) !== false
            || ($result['recovery']['staging_restore_verified'] ?? null) !== false
            || ($result['high_risk_changes_cleared'] ?? null) !== false
            || get_site_option($optionName, $absent) !== $case[0]) {
            throw new RuntimeException('Native auto-update readiness failed persisted preference or read-only evidence contract.');
        }
    }
} finally {
    remove_filter('pre_http_request', $denyRemote, 10);
    if ($original === $absent) {
        delete_site_option($optionName);
    } else {
        update_site_option($optionName, $original);
    }
    if (get_site_option($optionName, $absent) !== $original) {
        throw new RuntimeException('Failed to restore the original native auto-update option.');
    }
}
if (0 !== $networkRequests) {
    throw new RuntimeException('Native update readiness was not network-independent.');
}
echo "Native auto-update readiness persisted-option and restoration runtime OK.\n";

// Use the actual Core downloader and registered Connector filter. Only the
// provider responses are synthetic; never install this test-only ZIP.
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
if (! class_exists('ZipArchive') || ! defined('WPCONNECTOR_VERSION')
    || ! is_plugin_active('wordpressconnector/wordpressconnector.php')) {
    throw new RuntimeException('Native download runtime prerequisites missing.');
}
$nativeFile = 'wordpressconnector/wordpressconnector.php';
$installedHash = hash_file('sha256', WP_PLUGIN_DIR . '/' . $nativeFile);
$versionParts = explode('.', WPCONNECTOR_VERSION);
$versionParts[2] = (string) ((int) $versionParts[2] + 1);
$nextVersion = implode('.', $versionParts);
$trustedBody = "<?php\n/**\n * Plugin Name: WordPress Connector\n * Version: {$nextVersion}\n */\n";
$repoApi = 'https://api.github.com/repos/Yolol100/wordpressconnector';
$commit = str_repeat('a', 40);
$tree = str_repeat('b', 40);
$assetRoot = 'https://github.com/Yolol100/wordpressconnector/releases/download/v' . $nextVersion . '/';
$packageUrl = $assetRoot . 'wordpressconnector.zip';
$checksumUrl = $packageUrl . '.sha256';
$sourceResponses = array(
    $repoApi . '/compare/' . $commit . '...main?per_page=1' => array('status' => 'ahead', 'merge_base_commit' => array('sha' => $commit)),
    $repoApi . '/git/commits/' . $commit => array('tree' => array('sha' => $tree)),
    $repoApi . '/git/trees/' . $tree . '?recursive=1' => array('truncated' => false, 'tree' => array(array(
        'path' => 'plugin/wordpressconnector/wordpressconnector.php', 'mode' => '100644', 'type' => 'blob',
        'sha' => sha1('blob ' . strlen($trustedBody) . "\0" . $trustedBody),
    ))),
);
$upgrader = new Plugin_Upgrader(new Automatic_Upgrader_Skin());
foreach (array('valid', 'damaged_stream', 'different_source') as $case) {
    $fixture = wp_tempnam('connector-runtime-test.zip');
    if (! is_string($fixture) || '' === $fixture) {
        throw new RuntimeException('Cannot allocate synthetic ZIP fixture.');
    }
    $downloads = array();
    $seen = array();
    $fixtureError = '';
    $mock = null;
    try {
        $zip = new ZipArchive();
        $body = 'different_source' === $case ? $trustedBody . "// Unexpected source bytes.\n" : $trustedBody;
        if (true !== $zip->open($fixture, ZipArchive::CREATE | ZipArchive::OVERWRITE)
            || ! $zip->addFromString($nativeFile, $body) || ! $zip->close()) {
            throw new RuntimeException('Cannot build synthetic ZIP fixture.');
        }
        $bytes = file_get_contents($fixture);
        if (! is_string($bytes) || '' === $bytes) {
            throw new RuntimeException('Cannot read synthetic ZIP fixture.');
        }
        $digest = hash('sha256', $bytes);
        $checksum = $digest . "  wordpressconnector.zip\n";
        $release = array('tag_name' => 'v' . $nextVersion, 'draft' => false, 'prerelease' => false, 'target_commitish' => $commit,
            'assets' => array(
                array('name' => 'wordpressconnector.zip', 'browser_download_url' => $packageUrl, 'digest' => 'sha256:' . $digest),
                array('name' => 'wordpressconnector.zip.sha256', 'browser_download_url' => $checksumUrl, 'digest' => 'sha256:' . hash('sha256', $checksum)),
                array('name' => 'wordpressconnector.spdx.json', 'browser_download_url' => $assetRoot . 'wordpressconnector.spdx.json'),
            ));
        $responses = array($repoApi . '/releases/latest' => wp_json_encode($release), $checksumUrl => $checksum);
        foreach ($sourceResponses as $url => $value) {
            $responses[$url] = wp_json_encode($value);
        }
        $mock = static function ($preempt, $args, $url) use ($responses, $packageUrl, $bytes, $case, &$downloads, &$seen, &$fixtureError) {
            $seen[] = $url;
            $target = null;
            if (false !== $preempt) {
                $fixtureError = 'prior_http_filter';
                return new WP_Error('fixture_prior_http_filter');
            }
            if ($url === $packageUrl) {
                $target = $args['filename'] ?? null;
                if (true !== ($args['stream'] ?? null) || true !== ($args['sslverify'] ?? null)
                    || 20971521 !== ($args['limit_response_size'] ?? null)) {
                    $fixtureError = 'stream_arguments';
                    return new WP_Error('fixture_stream_contract');
                }
                if (! is_string($target) || '' === $target) {
                    $fixtureError = 'stream_filename';
                    return new WP_Error('fixture_stream_filename');
                }
                clearstatcache(true, $target);
                if (! is_file($target) || is_link($target)) {
                    $fixtureError = 'stream_target';
                    return new WP_Error('fixture_stream_target');
                }
                $downloads[] = $target;
                $wire = 'damaged_stream' === $case ? $bytes . 'damaged' : $bytes;
                if (strlen($wire) !== file_put_contents($target, $wire)) {
                    $fixtureError = 'stream_write';
                    return new WP_Error('fixture_stream_write');
                }
                // A pre_http_request fixture replaces the transport, so
                // reproduce completed streaming and invalidate cached file stats.
                clearstatcache(true, $target);
                if (strlen($wire) !== filesize($target) || hash('sha256', $wire) !== hash_file('sha256', $target)) {
                    $fixtureError = 'stream_readback';
                    return new WP_Error('fixture_stream_readback');
                }
                $responseBody = '';
            } elseif (array_key_exists($url, $responses)) {
                $responseBody = $responses[$url];
            } else {
                $fixtureError = 'unexpected_http';
                return new WP_Error('fixture_unexpected_http');
            }
            return array('response' => array('code' => 200, 'message' => 'OK'), 'headers' => array(), 'body' => $responseBody, 'cookies' => array(), 'filename' => $target);
        };
        add_filter('pre_http_request', $mock, 10, 3);
        $result = $upgrader->download_package($packageUrl, true, array('plugin' => $nativeFile, 'type' => 'plugin', 'action' => 'update'));
        $expectedUrls = array($repoApi . '/releases/latest', $checksumUrl, $packageUrl);
        if ('damaged_stream' !== $case) {
            $expectedUrls = array_merge($expectedUrls, array_keys($sourceResponses));
        }
        if ('' !== $fixtureError || $seen !== $expectedUrls || 1 !== count($downloads)) {
            // Log only synthetic endpoint labels, never arbitrary URLs or response bodies.
            $knownUrls = array_merge(array($repoApi . '/releases/latest', $checksumUrl, $packageUrl), array_keys($sourceResponses));
            $labels = array('release', 'checksum', 'package', 'compare', 'commit', 'tree');
            $trace = array_map(static function ($url) use ($knownUrls, $labels) {
                $index = array_search($url, $knownUrls, true);
                return false === $index ? 'unexpected' : $labels[$index];
            }, $seen);
            $resultLabel = is_wp_error($result)
                ? ('wordpressconnector_update_integrity' === $result->get_error_code() ? 'integrity_error' : 'other_error')
                : (is_string($result) ? 'path' : 'other');
            throw new RuntimeException('Unexpected native download HTTP fixture path: ' . $case
                . '; fixture=' . ('' === $fixtureError ? 'none' : $fixtureError)
                . '; trace=' . implode(',', $trace) . '; downloads=' . count($downloads) . '; result=' . $resultLabel);
        }
        if ('valid' === $case) {
            if ($result !== $downloads[0] || ! is_file($result) || hash_file('sha256', $result) !== $digest) {
                throw new RuntimeException('Core did not receive the verified canonical ZIP.');
            }
        } elseif (! is_wp_error($result) || 'wordpressconnector_update_integrity' !== $result->get_error_code()
            || file_exists($downloads[0])) {
            throw new RuntimeException('Core accepted an invalid ZIP or retained a failed download: ' . $case);
        }
    } finally {
        if (null !== $mock) {
            remove_filter('pre_http_request', $mock, 10);
        }
        foreach (array_merge(array($fixture), $downloads) as $tempFile) {
            if (is_file($tempFile) && ! unlink($tempFile)) {
                throw new RuntimeException('Native download fixture cleanup failed.');
            }
        }
    }
}
if ($installedHash !== hash_file('sha256', WP_PLUGIN_DIR . '/' . $nativeFile) || ! is_plugin_active($nativeFile)) {
    throw new RuntimeException('Download-only runtime changed the installed Connector.');
}
echo "Native Core download runtime OK: canonical, corrupt stream, mismatched source; no installation.\n";
