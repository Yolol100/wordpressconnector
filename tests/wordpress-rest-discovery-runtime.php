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
