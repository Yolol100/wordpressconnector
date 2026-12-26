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
// Native WordPress, not a PHP mock: publish the custom item and verify
// get_nav_menu_items sees the exact ID. Exercise durable option rollback.
$registry = new \Webactueel\WordPressConnector\Runtime\Registry();
$core = new \Webactueel\WordPressConnector\Adapters\CoreAdapter();
$core->register($registry);
$processed = new \Webactueel\WordPressConnector\Runtime\ProcessedStore();
$runner = new \Webactueel\WordPressConnector\Runtime\Runner($registry, new \Webactueel\WordPressConnector\Runtime\SnapshotStore(), $processed);
$run = static function ($requestId,$action,$payload) use ($runner) { return $runner->run(\Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
    'version'=>1,'request_id'=>$requestId,'action'=>$action,'payload'=>$payload,'dry_run'=>false,'confirm'=>true)),array('transport'=>'rest','authenticated_user_id'=>get_current_user_id())); };
$unique = bin2hex(random_bytes(6));
$menuId = wp_create_nav_menu('Connector menu regression ' . $unique);
if (!is_int($menuId) || $menuId <= 0) throw new RuntimeException('Cannot create disposable menu.');
$option = 'connector_option_fixture_' . $unique;
$optionNames = array();
try {
    $upsert = $run('menu-'.$unique,'menu.item_upsert',array('menu_id'=>$menuId,'title'=>'Visible custom link','description'=>'Literal \\ backslash','url'=>'https://example.test/'));
    $itemId = $upsert['data']['item_id'] ?? 0;
    $items = wp_get_nav_menu_items($menuId);
    if (true !== ($upsert['ok'] ?? false) || !is_int($itemId) || $itemId <= 0 || !is_array($items)
        || count($items) !== 1 || (int)$items[0]->ID !== $itemId || get_post_status($itemId) !== 'publish' || get_post($itemId)->post_content !== 'Literal \\ backslash'
        || ($processed->get('menu-'.$unique)['actor'] ?? null) !== get_current_user_id()) {
        throw new RuntimeException('Native menu visibility/actor regression.');
    }
    foreach (array('temporary', 123, false, '') as $index => $value) {
        $optionName = $option . '_' . $index;
        $optionNames[] = $optionName;
        $applyId = 'option-' . $unique . '-' . $index;
        $apply = $run($applyId,'option.update',array('name'=>$optionName,'value'=>$value));
        $undo = $run('undo-'.$unique.'-'.$index,'connector.rollback',array('request_id'=>$applyId));
        $missing = new stdClass();
        if (true !== ($apply['ok'] ?? false) || true !== ($undo['ok'] ?? false) || get_option($optionName,$missing) !== $missing) {
            throw new RuntimeException('Native scalar option absence rollback regression.');
        }
    }
} finally {
    wp_delete_nav_menu($menuId);
    foreach ($optionNames as $optionName) delete_option($optionName);
}
echo "Native menu publish and absent-option rollback runtime OK.\n";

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


// The download-only assertions above run on the complete compatibility matrix.
// Exercise Core's current automatic-updater and fatal rollback implementation
// only on the latest pinned WordPress runtime (including its actual HTTP scrape).
if ('7.1.5' !== get_bloginfo('version')) {
    return;
}
if ('wordpress' !== DB_NAME || '127.0.0.1:3306' !== DB_HOST
    || realpath(WP_PLUGIN_DIR) !== realpath(ABSPATH . 'wp-content/plugins')
    || realpath(WP_PLUGIN_DIR . '/wordpressconnector') !== WP_PLUGIN_DIR . '/wordpressconnector'
    || 'direct' !== get_filesystem_method() || ! function_exists('proc_open')
    || ! function_exists('curl_init')) {
    throw new RuntimeException('Automatic installation test requires the exact disposable CI filesystem and database.');
}
global $wpdb;
if ('wordpress' !== $wpdb->get_var('SELECT DATABASE()')) {
    throw new RuntimeException('Unexpected database for isolated recovery test.');
}

$pluginRoot = WP_PLUGIN_DIR . '/wordpressconnector';
$readTree = static function () use ($pluginRoot): array {
    $files = array();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pluginRoot, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $entry) {
        if ($entry->isLink() || ! $entry->isFile()) {
            throw new RuntimeException('Unexpected nonregular fixture entry.');
        }
        $relative = substr($entry->getPathname(), strlen($pluginRoot) + 1);
        if (! preg_match('#^[A-Za-z0-9._/-]+$#D', $relative)) {
            throw new RuntimeException('Unexpected fixture file path.');
        }
        $body = file_get_contents($entry->getPathname());
        if (! is_string($body)) {
            throw new RuntimeException('Cannot read disposable plugin tree.');
        }
        $files[$relative] = $body;
    }
    ksort($files);
    return $files;
};
$baseline = $readTree();
$manifest = static function (array $files): array {
    return array_map(static function ($bytes) { return hash('sha256', $bytes); }, $files);
};
$baselineManifest = $manifest($baseline);
$descriptionBefore = get_option('blogdescription');
$work = $runtimeRoot . '/connector-native-recovery-' . bin2hex(random_bytes(8));
if (! mkdir($work, 0700)) {
    throw new RuntimeException('Cannot allocate isolated recovery artifacts.');
}
$dump = $work . '/baseline.sql';
$recoveredDump = $work . '/recovered.sql';
$router = $work . '/router.php';
$log = $work . '/process.log';
$server = null;
$snapshotReady = false;
$restoreNeeded = false;
$httpMock = null;
$originalAutoUpdate = null;
$originalAutoUpdateCaptured = false;
$cronContext = static function () { return true; };
$blockRemote = static function () { return new WP_Error('fixture_external_http_blocked'); };
$run = static function (array $command, string $label, ?string $input = null, ?string $output = null, ?array $env = null) use ($log): void {
    $process = proc_open($command, array(
        0 => array('file', $input ?? '/dev/null', 'r'),
        1 => array('file', $output ?? $log, null === $output ? 'a' : 'w'),
        2 => array('file', $log, 'a')
    ), $pipes, null, $env);
    $status = is_resource($process) ? proc_close($process) : -1;
    if (0 !== $status) {
        throw new RuntimeException('Isolated subprocess failed: ' . $label . ' (exit ' . $status . ')');
    }
};
$identity = $work . '/database-identity.txt';
$export = null;
$import = null;
try {
    // Use the native MySQL 8.4 tools inside the existing CI service, not
    // the runner's potentially missing or incompatible host dump client.
    // Bind that service independently to the exact database WordPress uses.
    if ('root' !== DB_USER || 'root' !== DB_PASSWORD) {
        throw new RuntimeException('Unexpected disposable database credentials.');
    }
    $run(array('docker', 'ps', '--no-trunc', '--filter', 'publish=3306',
        '--filter', 'status=running', '--format', '{{.ID}}'),
        'identify_mysql_service', null, $identity);
    $service = trim((string) file_get_contents($identity));
    if (! preg_match('/^[a-f0-9]{64}$/D', $service)) {
        throw new RuntimeException('Cannot uniquely identify the existing MySQL CI service.');
    }
    $run(array('docker', 'inspect', '--format', '{{.Config.Image}}|{{json .NetworkSettings.Ports}}', $service),
        'verify_mysql_service', null, $identity);
    $identityParts = explode('|', trim((string) file_get_contents($identity)), 2);
    $ports = json_decode($identityParts[1] ?? '', true);
    if ('mirror.gcr.io/library/mysql@sha256:2eefa37102820b382a2655dd5f0d3c237dc9e7101881cf8606f0552b134676ac' !== ($identityParts[0] ?? '') || ! is_array($ports)
        || ! in_array('3306', array_column($ports['3306/tcp'] ?? array(), 'HostPort'), true)) {
        throw new RuntimeException('MySQL service image digest or mapped port differs from the pinned disposable fixture.');
    }
    $mysqlEnv = array_merge(getenv(), array('MYSQL_PWD' => DB_PASSWORD));
    $docker = array('docker', 'exec', '-i', '--env', 'MYSQL_PWD', $service);
    $connection = array('--user=' . DB_USER, '--protocol=TCP', '--host=127.0.0.1', '--port=3306');
    $mysql = array_merge($docker, array('mysql'), $connection);
    $run(array_merge($mysql, array('--batch', '--skip-column-names', '--execute=SELECT @@server_uuid', DB_NAME)),
        'verify_mysql_server_uuid', null, $identity, $mysqlEnv);
    $uuid = trim((string) file_get_contents($identity));
    if ('' === $uuid || $uuid !== $wpdb->get_var('SELECT @@server_uuid')) {
        throw new RuntimeException('Docker service does not match the live disposable WordPress database.');
    }
    $export = static function (string $file) use ($run, $docker, $connection, $mysqlEnv): void {
        $run(array_merge($docker, array('mysqldump'), $connection,
            array('--skip-comments', '--skip-dump-date', '--order-by-primary', '--skip-extended-insert',
                '--no-tablespaces', '--set-gtid-purged=OFF', DB_NAME)),
            'database_export', null, $file, $mysqlEnv);
        clearstatcache(true, $file);
        if (! is_file($file) || filesize($file) < 1) {
            throw new RuntimeException('Database snapshot was not created.');
        }
    };
    $import = static function (string $file) use ($run, $mysql, $mysqlEnv): void {
        $run(array_merge($mysql, array(DB_NAME)), 'database_restore', $file, null, $mysqlEnv);
    };
    // Compare the entire logical database independently of dump serialization.
    // MySQL's dump text may differ after import even when schema and rows match.
    // Capture every table's full DDL (including counters) and every typed value
    // with an explicit NULL marker and byte-encoded values, in stable order.
    $query = static function (string $sql) use ($run, $mysql, $mysqlEnv, $identity): string {
        $run(array_merge($mysql, array('--batch', '--raw', '--skip-column-names', '--execute=' . $sql, DB_NAME)),
            'database_state_query', null, $identity, $mysqlEnv);
        $data = file_get_contents($identity);
        if (! is_string($data)) {
            throw new RuntimeException('Cannot read independent database state query.');
        }
        return $data;
    };
    $databaseState = static function () use ($query): array {
        // This fixture contains only ordinary WordPress tables. Refuse an
        // unsupported object instead of silently omitting it from the proof.
        if ("0\n" !== $query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE<>'BASE TABLE'")
            || "0\n" !== $query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()")
            || "0\n" !== $query("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()")
            || "0\n" !== $query("SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()")) {
            throw new RuntimeException('Unexpected non-table database object in disposable fixture.');
        }
        $tables = explode("\n", rtrim($query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME"), "\n"));
        if (count($tables) < 1 || count($tables) > 100) {
            throw new RuntimeException('Unexpected disposable table count.');
        }
        $state = array('database' => hash('sha256', $query('SHOW CREATE DATABASE ' . DB_NAME)), 'tables' => array());
        foreach ($tables as $table) {
            if (! preg_match('/^[A-Za-z0-9_]+$/D', $table)) {
                throw new RuntimeException('Unexpected table identifier.');
            }
            $columns = explode("\n", rtrim($query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . $table . "' ORDER BY ORDINAL_POSITION"), "\n"));
            if (count($columns) < 1 || count($columns) > 100) {
                throw new RuntimeException('Unexpected disposable column count.');
            }
            $expressions = array();
            foreach ($columns as $column) {
                if (! preg_match('/^[A-Za-z0-9_]+$/D', $column)) {
                    throw new RuntimeException('Unexpected column identifier.');
                }
                $expressions[] = "IF(\x60" . $column . "\x60 IS NULL,'N',CONCAT('V',HEX(CAST(\x60" . $column . "\x60 AS BINARY))))";
            }
            $ddl = $query('SHOW CREATE TABLE ' . "\x60" . $table . "\x60");
            $rows = $query('SELECT ' . implode(',', $expressions) . ' FROM ' . "\x60" . $table . "\x60"
                . ' ORDER BY ' . implode(',', range(1, count($columns))));
            // Separately identify the dynamic next-ID counter in the table
            // options. Keep the exact DDL hash too; never ignore other DDL.
            $ddlParts = explode("\n) ENGINE=", $ddl, 2);
            if (2 !== count($ddlParts)) {
                throw new RuntimeException('Unexpected SHOW CREATE TABLE format.');
            }
            $counter = null;
            $normalizedOptions = $ddlParts[1];
            if (preg_match('/\bAUTO_INCREMENT\b/', $ddlParts[0])) {
                $counter = preg_match('/(?:^| )AUTO_INCREMENT=([0-9]+)(?: |$)/', $normalizedOptions, $match) ? $match[1] : '1';
                if (! preg_match('/^[1-9][0-9]{0,19}$/D', $counter)) {
                    throw new RuntimeException('Unexpected auto-increment counter.');
                }
                $normalizedOptions = preg_replace('/ AUTO_INCREMENT=[0-9]+(?= |$)/', '', $normalizedOptions);
            }
            // The import may make inherited column character sets explicit
            // in SHOW CREATE TABLE. Only canonicalize that redundant spelling
            // after reading the actual effective character set and collation
            // independently for EVERY column. Keep all other DDL significant.
            if (! preg_match('/\bDEFAULT CHARSET=([A-Za-z0-9_]+)\b/', $normalizedOptions, $charsetMatch)) {
                throw new RuntimeException('Unexpected table default character set.');
            }
            $defaultCharset = $charsetMatch[1];
            $columnMetadata = $query("SELECT COLUMN_NAME,COALESCE(CHARACTER_SET_NAME,'-'),COALESCE(COLLATION_NAME,'-')"
                . " FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . $table . "' ORDER BY ORDINAL_POSITION");
            $effective = array();
            foreach (explode("\n", rtrim($columnMetadata, "\n")) as $metadataLine) {
                $fields = explode("\t", $metadataLine);
                if (3 !== count($fields) || ! in_array($fields[0], $columns, true)
                    || ! preg_match('/^[A-Za-z0-9_-]+$/D', $fields[1]) || ! preg_match('/^[A-Za-z0-9_-]+$/D', $fields[2])) {
                    throw new RuntimeException('Unexpected effective column charset metadata.');
                }
                $effective[$fields[0]] = array($fields[1], $fields[2]);
            }
            if (array_keys($effective) !== $columns) {
                throw new RuntimeException('Effective charset metadata does not cover every column.');
            }
            $normalizedLines = explode("\n", $ddlParts[0]);
            foreach ($normalizedLines as &$line) {
                if (! preg_match('/^  \x60([A-Za-z0-9_]+)\x60 /', $line, $columnMatch)) {
                    continue;
                }
                $encoding = $effective[$columnMatch[1]] ?? array();
                if ($defaultCharset === ($encoding[0] ?? null) && '-' !== ($encoding[1] ?? '-')) {
                    $redundant = ' CHARACTER SET ' . $defaultCharset . ' COLLATE ' . $encoding[1];
                    $line = str_replace($redundant, ' COLLATE ' . $encoding[1], $line);
                }
            }
            unset($line);
            $state['tables'][$table] = array('ddl' => hash('sha256', $ddl), 'ddl_text' => $ddl,
                'schema' => hash('sha256', implode("\n", $normalizedLines) . "\n) ENGINE=" . $normalizedOptions),
                'column_encoding' => hash('sha256', $columnMetadata),
                'counter' => $counter, 'rows' => substr_count($rows, "\n"), 'data' => hash('sha256', $rows));
        }
        return $state;
    };
    $semanticDatabase = static function (array $state): array {
        foreach ($state['tables'] as &$tableState) {
            // The exact raw DDL is retained for reporting and diagnosis.
            // Effective schema, encoding, counters, rows and values are the gate.
            unset($tableState['ddl'], $tableState['ddl_text']);
        }
        unset($tableState);
        return $state;
    };
    // Independent full SQL snapshot before changing opt-in or plugin files.
    $export($dump);
    $beforeDatabase = $databaseState();
    $optionsTable = $wpdb->options;
    if (! preg_match('/^[A-Za-z0-9_]+$/D', $optionsTable)) {
        throw new RuntimeException('Unexpected fixture options table.');
    }
    $criticalRows = static function () use ($query, $optionsTable): string {
        return $query("SELECT option_name,HEX(CAST(option_value AS BINARY)) FROM " . "\x60" . $optionsTable . "\x60"
            . " WHERE option_name IN ('active_plugins','blogdescription') ORDER BY option_name");
    };
    $beforeCriticalRows = $criticalRows();
    if (2 !== substr_count($beforeCriticalRows, "\n")) {
        throw new RuntimeException('Expected exactly two original critical option rows.');
    }
    $snapshotReady = true;
    $dumpHash = hash_file('sha256', $dump);
    if (! is_string($dumpHash)) {
        throw new RuntimeException('Cannot hash database snapshot.');
    }
    $restoreNeeded = true;
    // Real loopback on a fresh PHP process, using the existing disposable site.
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (false === $socket) {
        throw new RuntimeException('Cannot allocate local scrape socket.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    if (! is_string($address) || ! preg_match('#^127\.0\.0\.1:[0-9]+$#D', $address)) {
        throw new RuntimeException('Unexpected loopback address.');
    }
    $routerBody = "<?php\nif (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);\n"
        . "if (!defined('WP_HTTP_BLOCK_EXTERNAL')) define('WP_HTTP_BLOCK_EXTERNAL', true);\nrequire "
        . var_export(ABSPATH . 'index.php', true) . ";\n";
    if (strlen($routerBody) !== file_put_contents($router, $routerBody)) {
        throw new RuntimeException('Cannot create disposable loopback router.');
    }
    $server = proc_open(array(PHP_BINARY, '-S', $address, '-t', ABSPATH, $router),
        array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $log, 'a'), 2 => array('file', $log, 'a')), $pipes);
    if (! is_resource($server)) {
        throw new RuntimeException('Cannot launch local WordPress HTTP process.');
    }
    $ready = false;
    for ($i = 0; $i < 50; ++$i) {
        $probe = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (! $ready || ! proc_get_status($server)['running']) {
        throw new RuntimeException('Local WordPress HTTP process not ready.');
    }

    require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
    // Simulate only the cron invocation context; keep Core opt-in and policy checks.
    add_filter('wp_doing_cron', $cronContext);
    add_filter('pre_http_request', $blockRemote, 100, 0);
    $auto = new WP_Automatic_Updater();
    // Exercise the Connector's REAL Update URI / transient offer, then hand
    // that exact WordPress object to Core's automatic updater. The release is
    // synthetic and metadata-only: no package is downloaded or installed.
    $updateAdapter = new \Webactueel\WordPressConnector\Adapters\ConnectorUpdateAdapter();
    $autoReleaseVersion = $nextVersion;
    $originalAutoUpdate = get_site_option('auto_update_plugins', $absent);
    $originalAutoUpdateCaptured = true;
    $originalUpdateTransient = get_site_transient('update_plugins');
    $originalUpdateTransientSerialized = serialize($originalUpdateTransient);
    $originalRefreshTransient = get_site_transient('wpconnector_github_update_notice_v1');
    $originalRefreshTransientSerialized = serialize($originalRefreshTransient);
    $originalReleaseRequests = 0;
    $autoReleaseMock = static function ($preempt, $args, $url) use ($repoApi, &$autoReleaseVersion, &$originalReleaseRequests) {
        if ($url !== $repoApi . '/releases/latest') {
            return $preempt;
        }
        ++$originalReleaseRequests;
        $root = 'https://github.com/Yolol100/wordpressconnector/releases/download/v' . $autoReleaseVersion . '/';
        $checksum = str_repeat('a', 64) . "  wordpressconnector.zip\n";
        $metadata = array(
            'tag_name' => 'v' . $autoReleaseVersion,
            'draft' => false,
            'prerelease' => false,
            'assets' => array(
                array('name' => 'wordpressconnector.zip', 'browser_download_url' => $root . 'wordpressconnector.zip', 'digest' => 'sha256:' . str_repeat('a', 64)),
                array('name' => 'wordpressconnector.zip.sha256', 'browser_download_url' => $root . 'wordpressconnector.zip.sha256', 'digest' => 'sha256:' . hash('sha256', $checksum)),
                array('name' => 'wordpressconnector.spdx.json', 'browser_download_url' => $root . 'wordpressconnector.spdx.json'),
            ),
        );
        return array('headers' => array(), 'body' => wp_json_encode($metadata),
            'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
    };
    remove_filter('pre_http_request', $blockRemote, 100);
    add_filter('pre_http_request', $autoReleaseMock, 10, 3);
    try {
        $seed = (object) array(
            'last_checked' => time(),
            'response' => array('other/keep.php' => (object) array('id' => 'https://other.example')),
            'no_update' => array('other/nochange.php' => (object) array('id' => 'https://other.example')),
            'checked' => array($nativeFile => WPCONNECTOR_VERSION),
        );
        set_site_transient('update_plugins', $seed);
        $filteredOffer = apply_filters('update_plugins_github.com', false,
            array('UpdateURI' => 'https://github.com/Yolol100/wordpressconnector', 'Version' => WPCONNECTOR_VERSION),
            $nativeFile, array('en_US'));
        if (! is_array($filteredOffer) || $filteredOffer['version'] !== $nextVersion
            || $filteredOffer['package'] !== $packageUrl || false !== $filteredOffer['autoupdate']) {
            throw new RuntimeException('WordPress Update URI hook did not return the canonical Connector release.');
        }
        if (! $updateAdapter->refreshNativeUpdateNotice(true)) {
            throw new RuntimeException('Connector native GitHub update check did not produce a result.');
        }
        $updates = get_site_transient('update_plugins');
        $offer = is_object($updates) ? ($updates->response[$nativeFile] ?? null) : null;
        if (! is_object($offer) || $offer->new_version !== $nextVersion || $offer->plugin !== $nativeFile
            || $offer->id !== 'https://github.com/Yolol100/wordpressconnector'
            || $offer->package !== $packageUrl || false !== $offer->autoupdate
            || ! isset($updates->response['other/keep.php']) || ! isset($updates->no_update['other/nochange.php'])) {
            throw new RuntimeException('WordPress Core did not receive the exact verified Connector update offer.');
        }
        update_site_option('auto_update_plugins', array());
        if ($auto->should_update('plugin', $offer, WP_PLUGIN_DIR)) {
            throw new RuntimeException('Core ignored native opt-out for the real Connector offer.');
        }
        update_site_option('auto_update_plugins', array($nativeFile));
        if (! $auto->should_update('plugin', $offer, WP_PLUGIN_DIR)) {
            throw new RuntimeException('Core did not honor the Connector per-plugin auto-update opt-in.');
        }
        if (get_site_option('auto_update_plugins', $absent) !== array($nativeFile) || false !== $offer->autoupdate) {
            throw new RuntimeException('Connector forced automatic updates or changed the owner opt-in.');
        }
        // An equal-version no_update entry keeps the Core opt-in toggle visible,
        // but never supplies an installable package or forces a background run.
        $autoReleaseVersion = WPCONNECTOR_VERSION;
        if (! $updateAdapter->refreshNativeUpdateNotice(true)) {
            throw new RuntimeException('Equal-version native update refresh failed.');
        }
        $updates = get_site_transient('update_plugins');
        $equal = is_object($updates) ? ($updates->no_update[$nativeFile] ?? null) : null;
        if (! is_object($equal) || $equal->new_version !== WPCONNECTOR_VERSION || $equal->plugin !== $nativeFile
            || '' !== $equal->package || false !== $equal->autoupdate
            || isset($updates->response[$nativeFile])) {
            throw new RuntimeException('Equal-version Core opt-in metadata was not safely preserved.');
        }
        $equalFilterOffer = apply_filters('update_plugins_github.com', false,
            array('UpdateURI' => 'https://github.com/Yolol100/wordpressconnector', 'Version' => WPCONNECTOR_VERSION),
            $nativeFile, array('en_US'));
        if (! is_array($equalFilterOffer) || $equalFilterOffer['version'] !== WPCONNECTOR_VERSION
            || '' !== $equalFilterOffer['package'] || false !== $equalFilterOffer['autoupdate']) {
            throw new RuntimeException('Equal-version Update URI metadata hid or forced the per-plugin auto-update control.');
        }
        if ($originalReleaseRequests < 4) {
            throw new RuntimeException('Connector update check did not query the canonical release for both states.');
        }
    } finally {
        remove_filter('pre_http_request', $autoReleaseMock, 10);
        add_filter('pre_http_request', $blockRemote, 100, 0);
        if (get_site_option('auto_update_plugins', $absent) !== array($nativeFile)) {
            throw new RuntimeException('Native auto-update opt-in was not retained for the following Core install/rollback test.');
        }
        foreach (array(
            'update_plugins' => $originalUpdateTransient,
            'wpconnector_github_update_notice_v1' => $originalRefreshTransient,
        ) as $transientName => $value) {
            if (false === $value) {
                delete_site_transient($transientName);
            } else {
                set_site_transient($transientName, $value);
            }
        }
        if (serialize(get_site_transient('update_plugins')) !== $originalUpdateTransientSerialized
            || serialize(get_site_transient('wpconnector_github_update_notice_v1')) !== $originalRefreshTransientSerialized) {
            throw new RuntimeException('Native updater integration test failed to restore its original options/transients.');
        }
    }
    echo "Native Connector update offer and WordPress Core per-plugin opt-in runtime OK.\n";
    // Both full ZIPs are explicitly synthetic future versions, never published releases.
    // The failed version throws only during Core's authenticated local scrape.
    foreach (array('fatal', 'healthy') as $scenario) {
        $candidate = $baseline;
        $body = str_replace('Version: ' . WPCONNECTOR_VERSION, 'Version: ' . $nextVersion, $candidate['wordpressconnector.php'], $headerCount);
        $body = str_replace("define( 'WPCONNECTOR_VERSION', '" . WPCONNECTOR_VERSION . "' );",
            "define( 'WPCONNECTOR_VERSION', '" . $nextVersion . "' );", $body, $constantCount);
        if (1 !== $headerCount || 1 !== $constantCount) {
            throw new RuntimeException('Synthetic version replacement not exact.');
        }
        $body .= "\nif (defined('WP_SANDBOX_SCRAPING') && WP_SANDBOX_SCRAPING) {\n"
            . ('fatal' === $scenario
                ? "    throw new \\RuntimeException('Connector isolated CI fatal fixture');\n"
                : "    add_action('wp_loaded', static function () { echo 'CONNECTOR_CI_BOOT:' . WPCONNECTOR_VERSION; });\n")
            . "}\n";
        $candidate['wordpressconnector.php'] = $body;
        $zipPath = $work . '/' . $scenario . '.zip';
        $archive = new ZipArchive();
        if (true !== $archive->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            throw new RuntimeException('Cannot build full synthetic update ZIP.');
        }
        $entries = array();
        foreach ($candidate as $relative => $bytes) {
            if (! $archive->addFromString('wordpressconnector/' . $relative, $bytes)) {
                throw new RuntimeException('Cannot add synthetic package file.');
            }
            $entries[] = array('path' => 'plugin/wordpressconnector/' . $relative, 'mode' => '100644', 'type' => 'blob',
                'sha' => sha1('blob ' . strlen($bytes) . "\0" . $bytes));
        }
        if (! $archive->close()) {
            throw new RuntimeException('Cannot close synthetic package.');
        }
        $wire = file_get_contents($zipPath);
        if (! is_string($wire) || '' === $wire) {
            throw new RuntimeException('Cannot read synthetic package.');
        }
        $digest = hash('sha256', $wire);
        $checksum = $digest . "  wordpressconnector.zip\n";
        $release = array('tag_name' => 'v' . $nextVersion, 'draft' => false, 'prerelease' => false, 'target_commitish' => $commit,
            'assets' => array(
                array('name' => 'wordpressconnector.zip', 'browser_download_url' => $packageUrl, 'digest' => 'sha256:' . $digest),
                array('name' => 'wordpressconnector.zip.sha256', 'browser_download_url' => $checksumUrl, 'digest' => 'sha256:' . hash('sha256', $checksum)),
                array('name' => 'wordpressconnector.spdx.json', 'browser_download_url' => $assetRoot . 'wordpressconnector.spdx.json'),
            ));
        $responses = array(
            $repoApi . '/releases/latest' => wp_json_encode($release), $checksumUrl => $checksum,
            $repoApi . '/compare/' . $commit . '...main?per_page=1' => wp_json_encode(array('status' => 'ahead', 'merge_base_commit' => array('sha' => $commit))),
            $repoApi . '/git/commits/' . $commit => wp_json_encode(array('tree' => array('sha' => $tree))),
            $repoApi . '/git/trees/' . $tree . '?recursive=1' => wp_json_encode(array('truncated' => false, 'tree' => $entries)),
        );
        $scrape = null;
        $downloadCount = 0;
        $httpMock = static function ($pre, $args, $url) use ($responses, $packageUrl, $wire, $address, $nextVersion, &$scrape, &$downloadCount) {
            if (false !== $pre) {
                return $pre;
            }
            $filename = null;
            if ($url === $packageUrl) {
                $filename = $args['filename'] ?? null;
                if (true !== ($args['stream'] ?? null) || true !== ($args['sslverify'] ?? null)
                    || 20971521 !== ($args['limit_response_size'] ?? null)
                    || ! is_string($filename) || ! is_file($filename) || is_link($filename)
                    || strlen($wire) !== file_put_contents($filename, $wire)) {
                    return new WP_Error('fixture_stream_contract');
                }
                clearstatcache(true, $filename);
                ++$downloadCount;
                $responseBody = '';
            } elseif (array_key_exists($url, $responses)) {
                $responseBody = $responses[$url];
            } else {
                $parts = wp_parse_url($url);
                if (($parts['scheme'] ?? '') !== 'http' || ($parts['host'] ?? '') !== 'wordpress.test'
                    || '/' !== ($parts['path'] ?? '') || ! isset($parts['query'])) {
                    return $pre; // The later deny-all filter blocks unrelated requests.
                }
                parse_str($parts['query'], $query);
                $key = $query['wp_scrape_key'] ?? '';
                $nonce = $query['wp_scrape_nonce'] ?? '';
                if (! is_string($key) || ! preg_match('/^[a-f0-9]{32}$/D', $key)
                    || ! is_string($nonce) || ! ctype_digit($nonce) || count($query) !== 2) {
                    return new WP_Error('fixture_scrape_arguments');
                }
                $curl = curl_init('http://' . $address . '/?' . http_build_query($query));
                curl_setopt_array($curl, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROXY => '', CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 20,
                    CURLOPT_HTTPHEADER => array('Host: wordpress.test')));
                $responseBody = curl_exec($curl);
                curl_close($curl);
                if (! is_string($responseBody)) {
                    return new WP_Error('fixture_loopback_transport');
                }
                $start = '###### wp_scraping_result_start:' . $key . ' ######';
                $end = '###### wp_scraping_result_end:' . $key . ' ######';
                $a = strpos($responseBody, $start);
                $b = false === $a ? false : strpos($responseBody, $end, $a + strlen($start));
                if (false === $a || false === $b) {
                    return new WP_Error('fixture_scrape_markers_missing');
                }
                $decoded = json_decode(trim(substr($responseBody, $a + strlen($start), $b - $a - strlen($start))), true);
                $scrape = array('healthy' => true === $decoded && false !== strpos($responseBody, 'CONNECTOR_CI_BOOT:' . $nextVersion),
                    'fatal' => is_array($decoded) && isset($decoded['type'])
                        && false !== strpos((string) ($decoded['message'] ?? ''), 'Connector isolated CI fatal fixture'));
            }
            return array('response' => array('code' => 200, 'message' => 'OK'), 'headers' => array(),
                'body' => $responseBody, 'cookies' => array(), 'filename' => $filename);
        };
        // Block unrelated network calls without overriding a completed mock response.
        remove_filter('pre_http_request', $blockRemote, 100);
        $denyUnmatched = static function ($pre) { return false === $pre ? new WP_Error('fixture_external_http_blocked') : $pre; };
        add_filter('pre_http_request', $denyUnmatched, 100, 1);
        add_filter('pre_http_request', $httpMock, 10, 3);
        try {
            set_site_transient('update_plugins', (object) array('last_checked' => time(),
                'checked' => array($nativeFile => WPCONNECTOR_VERSION), 'response' => array($nativeFile => $offer)));
            $result = $auto->update('plugin', clone $offer);
        } finally {
            remove_filter('pre_http_request', $httpMock, 10);
            remove_filter('pre_http_request', $denyUnmatched, 100);
            add_filter('pre_http_request', $blockRemote, 100, 0);
            $httpMock = null;
        }
        if (1 !== $downloadCount || ! is_array($scrape) || ! is_plugin_active($nativeFile)
            || get_option('blogdescription') !== $descriptionBefore || file_exists(ABSPATH . '.maintenance')) {
            throw new RuntimeException('Automatic update did not preserve activation/data or complete the real loopback: ' . $scenario);
        }
        if ('fatal' === $scenario) {
            if (! is_wp_error($result) || ! in_array('plugin_update_fatal_error_rollback_successful', $result->get_error_codes(), true)
                || ! $scrape['fatal'] || $baselineManifest !== $manifest($readTree())) {
                throw new RuntimeException('Core did not restore the full plugin tree after a real fatal bootstrap.');
            }
            echo "Native automatic update: real fatal PHP loopback, Core rollback, all original file hashes and activation OK.\n";
        } else {
            if (true !== $result || ! $scrape['healthy'] || $manifest($candidate) !== $manifest($readTree())) {
                throw new RuntimeException('Core did not install and independently bootstrap the full verified candidate.');
            }
            echo "Native automatic update: actual installation, full file hashes, independent HTTP bootstrap and preserved data OK.\n";
        }
    }
    $changedDescription = 'connector-ci-recovery-' . bin2hex(random_bytes(8));
    update_option('blogdescription', $changedDescription);
    if ($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'blogdescription')) !== $changedDescription) {
        throw new RuntimeException('Recovery test did not create an actual database difference.');
    }
} finally {
    remove_filter('wp_doing_cron', $cronContext);
    remove_filter('pre_http_request', $blockRemote, 100);
    if (null !== $httpMock) {
        remove_filter('pre_http_request', $httpMock, 10);
    }
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    try {
        if ($restoreNeeded) {
            // Recover from the independently captured original files, not Core's temporary backup.
            foreach ($baseline as $relative => $bytes) {
                $target = $pluginRoot . '/' . $relative;
                if (! wp_mkdir_p(dirname($target)) || is_link($target) || strlen($bytes) !== file_put_contents($target, $bytes)) {
                    throw new RuntimeException('Independent plugin file recovery failed.');
                }
            }
            if ($baselineManifest !== $manifest($readTree())) {
                throw new RuntimeException('Independent file tree recovery hash mismatch.');
            }
            if (! $snapshotReady || hash_file('sha256', $dump) !== $dumpHash) {
                throw new RuntimeException('Independent SQL backup integrity mismatch.');
            }
            $import($dump);
            $afterDatabase = $databaseState();
            // SQL imports can reconstruct identical rows but not preserve the
            // exact next-ID counters. Reconcile only an isolated counter drift,
            // never a changed schema or data set. Restore from the captured
            // independent pre-update metadata and read every table back again.
            $reconciledCounters = 0;
            if ($beforeDatabase['database'] === $afterDatabase['database']
                && array_keys($beforeDatabase['tables']) === array_keys($afterDatabase['tables'])) {
                foreach ($beforeDatabase['tables'] as $table => $beforeTable) {
                    $afterTable = $afterDatabase['tables'][$table];
                    if ($beforeTable['schema'] === $afterTable['schema']
                        && $beforeTable['column_encoding'] === $afterTable['column_encoding']
                        && $beforeTable['rows'] === $afterTable['rows']
                        && $beforeTable['data'] === $afterTable['data']
                        && null !== $beforeTable['counter'] && null !== $afterTable['counter']
                        && $beforeTable['counter'] !== $afterTable['counter']) {
                        $query('ALTER TABLE ' . "\x60" . $table . "\x60" . ' AUTO_INCREMENT=' . $beforeTable['counter']);
                        ++$reconciledCounters;
                    }
                }
            }
            if ($reconciledCounters > 0) {
                $afterDatabase = $databaseState();
            }
            $export($recoveredDump);
            echo 'Independent database restore: reconciled ' . $reconciledCounters . " original next-ID counters.\n";
            if ($semanticDatabase($beforeDatabase) !== $semanticDatabase($afterDatabase)) {
                // Emit only bounded fixture table names and mismatch categories,
                // never SQL, row contents, option values or database credentials.
                $differences = array();
                foreach (array_unique(array_merge(array_keys($beforeDatabase['tables']), array_keys($afterDatabase['tables']))) as $table) {
                    $beforeTable = $beforeDatabase['tables'][$table] ?? array();
                    $afterTable = $afterDatabase['tables'][$table] ?? array();
                    $beforeLogical = $beforeTable;
                    $afterLogical = $afterTable;
                    unset($beforeLogical['ddl'], $beforeLogical['ddl_text'], $afterLogical['ddl'], $afterLogical['ddl_text']);
                    if ($beforeLogical !== $afterLogical) {
                        $parts = array();
                        foreach (array('schema', 'column_encoding', 'counter', 'rows', 'data') as $field) {
                            if (($beforeTable[$field] ?? null) !== ($afterTable[$field] ?? null)) {
                                $parts[] = $field;
                            }
                        }
                        $differences[] = $table . ':' . implode(',', $parts);
                        if (1 === count($differences) && isset($beforeTable['ddl_text'], $afterTable['ddl_text'])) {
                            // This is the generated core schema of the isolated
                            // database only, never its rows. Mask string literals.
                            $redact = static function (array $lines): string {
                                $safe = array();
                                foreach (array_slice($lines, 0, 4) as $line) {
                                    $safe[] = substr((string) preg_replace("/'(?:''|[^'])*'/", "'[literal]'", $line), 0, 250);
                                }
                                return wp_json_encode($safe);
                            };
                            $beforeLines = explode("\n", $beforeTable['ddl_text']);
                            $afterLines = explode("\n", $afterTable['ddl_text']);
                            echo 'Isolated schema delta for ' . $table
                                . ': before=' . $redact(array_values(array_diff($beforeLines, $afterLines)))
                                . '; after=' . $redact(array_values(array_diff($afterLines, $beforeLines))) . "\n";
                        }
                    }
                }
                throw new RuntimeException('Independent database schema or row fingerprint mismatch: ' . implode(';', $differences));
            }
            $dumpBytesEqual = $dumpHash === hash_file('sha256', $recoveredDump);
            $rawDdlDifferences = 0;
            foreach ($beforeDatabase['tables'] as $table => $beforeTable) {
                if ($beforeTable['ddl'] !== $afterDatabase['tables'][$table]['ddl']) {
                    ++$rawDdlDifferences;
                }
            }
            echo 'Independent database state: ' . count($beforeDatabase['tables'])
                . ' tables; equivalent DDL, exact effective column encodings, next-ID counters, row count and value fingerprints; raw DDL differences='
                . $rawDdlDifferences . '; SQL re-export bytes ' . ($dumpBytesEqual ? 'identical' : 'different') . ".\n";
            // The updater process predates the restored database and may hold
            // pre-import option/object/connection state. Independently verify
            // the two critical stored rows against their original exact bytes,
            // then load WordPress in a NEW process using the restored files.
            if ($beforeCriticalRows !== $criticalRows()) {
                throw new RuntimeException('Restored critical option row bytes differ from the original database.');
            }
            wp_cache_flush();
            $run(array('wp', '--path=' . ABSPATH, '--skip-themes', '--quiet', 'eval',
                'require_once ABSPATH . "wp-admin/includes/plugin.php";'
                . ' if (!defined("WPCONNECTOR_VERSION") || WPCONNECTOR_VERSION !== ' . var_export(WPCONNECTOR_VERSION, true)
                . ' || !is_plugin_active("wordpressconnector/wordpressconnector.php")) { throw new RuntimeException("Restored plugin bootstrap failed."); }'
                . ' if (!isset(rest_get_server()->get_routes()["/webactueel-wordpress-connector/v1/presence"])) { throw new RuntimeException("Restored REST registration failed."); }'),
                'restored_bootstrap');
            echo "Independent recovery: exact original plugin file hashes, full database schema and row hashes, real database row and fresh WordPress bootstrap OK.\n";
        }
    } finally {
        foreach (array($dump, $recoveredDump, $router, $log, $identity, $work . '/fatal.zip', $work . '/healthy.zip') as $artifact) {
            if (is_file($artifact) && ! unlink($artifact)) {
                throw new RuntimeException('Isolated recovery artifact cleanup failed.');
            }
        }
        if (! rmdir($work)) {
            throw new RuntimeException('Isolated recovery directory cleanup failed.');
        }
        if ($originalAutoUpdateCaptured) {
            if ($originalAutoUpdate === $absent) {
                delete_site_option('auto_update_plugins');
            } else {
                update_site_option('auto_update_plugins', $originalAutoUpdate);
            }
            if (get_site_option('auto_update_plugins', $absent) !== $originalAutoUpdate) {
                throw new RuntimeException('Failed to restore the original native auto-update preference after the Core recovery test.');
            }
        }
    }
}
