<?php
// wp eval-file executes this in an eval context; strict_types cannot be declared.

// Executed inside an isolated WP-CLI WordPress + official Yoast SEO runtime.
// No network actions, paid providers, WooCommerce products or site settings.
use Webactueel\WordPressConnector\Adapters\YoastNativeAbilitiesAdapter;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Security\Policy;

$nativeChecks = array(
    'wp_abilities_api' => function_exists('wp_get_ability'),
    'yoast_active' => defined('WPSEO_VERSION'),
    'advanced_metadata_capability' => current_user_can('wpseo_edit_advanced_metadata'),
);
foreach ($nativeChecks as $name => $available) {
    echo 'Yoast native preflight ' . $name . ': ' . ($available ? 'available' : 'unavailable') . PHP_EOL;
}
if (in_array(false, $nativeChecks, true)) {
    throw new RuntimeException('Official Yoast Abilities or required capabilities are unavailable.');
}
if (! is_object(wp_get_ability('yoast-seo/get-post-seo-data')) ||
    ! is_object(wp_get_ability('yoast-seo/update-post-seo-data'))) {
    throw new RuntimeException('Official Yoast SEO post Abilities are not registered.');
}
Policy::setPublicRepositoryContext(false);
$id = wp_insert_post(array('post_title'=>'Native Yoast Connector Test',
    'post_content'=>'An isolated SEO metadata runtime test.',
    'post_status'=>'publish','post_type'=>'post'),true);
if (is_wp_error($id) || ! is_int($id) || $id < 1) {
    throw new RuntimeException('Could not create disposable Yoast SEO test post.');
}
try {
    $registry = new Registry();
    (new YoastNativeAbilitiesAdapter())->register($registry);
    $original = $registry->execute('yoast.native.post.inspect',array('post_id'=>$id));
    $fields = array(
        'seo_title'=>'Native Yoast Connector Runtime Title',
        'meta_description'=>'SEO metadata is edited through the official Yoast Abilities API.',
    );
    $preview = $registry->execute('yoast.native.post.update',
        array('post_id'=>$id,'fields'=>$fields),array('dry_run'=>true));
    if ($preview['_current_fingerprint'] !== $original['fingerprint']) {
        throw new RuntimeException('Yoast runtime fingerprint changed during dry-run.');
    }
    $result = $registry->execute('yoast.native.post.update',
        array('post_id'=>$id,'fields'=>$fields),array('dry_run'=>false));
    if (true !== ($result['readback_verified'] ?? null) ||
        ! isset($result['_rollback'])) {
        throw new RuntimeException('Official Yoast Ability write was not verified.');
    }
    $fresh = $registry->execute('yoast.native.post.inspect',array('post_id'=>$id));
    foreach ($fields as $key=>$value) {
        if ($fresh['fields'][$key] !== $value) {
            throw new RuntimeException('Yoast native runtime readback failed for ' . $key);
        }
    }
    $restore = $registry->execute('yoast.native.post.restore',
        $result['_rollback']['payload'],array('rollback_mode'=>true));
    $afterRestore = $registry->execute('yoast.native.post.inspect',array('post_id'=>$id));
    if (! $restore['restored'] || $afterRestore['fields'] !== $original['fields']) {
        throw new RuntimeException('Official Yoast Ability rollback did not restore metadata.');
    }
    // A real native snippet write must also restore through the central
    // Runner's exact signed-action binding, not an arbitrary snapshot replay.
    (new Webactueel\WordPressConnector\Adapters\YoastSnippetAdapter())->register($registry);
    $beforeSnippet = $registry->execute('yoast.snippet.inspect', array('id' => $id));
    $requestId = 'management-exec-' . str_repeat('a', 32);
    $snapshots = new Webactueel\WordPressConnector\Runtime\SnapshotStore();
    $runner = new Webactueel\WordPressConnector\Runtime\Runner(
        $registry, $snapshots, new Webactueel\WordPressConnector\Runtime\ProcessedStore()
    );
    $batch = $runner->run(Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
        'version' => 1, 'request_id' => $requestId, 'action' => 'connector.batch',
        'payload' => array('operations' => array(array(
            'action' => 'yoast.snippet.update',
            'expected_fingerprint' => $beforeSnippet['fingerprint'],
            'payload' => array('id' => $id, 'fields' => array('title' => 'Central Yoast recovery test')),
        ))),
        'dry_run' => false, 'confirm' => true,
    )), array('management_execution' => true));
    if (($batch['data']['rollback_request_id'] ?? null) !== $requestId) {
        throw new RuntimeException('Central Yoast write failed to retain an exact rollback snapshot.');
    }
    $ctx = array('management_rollback' => true, 'management_rollback_action' => 'yoast.snippet.update',
        'dry_run' => false, 'confirm' => true);
    try {
        $runner->rollback(array('request_id' => $requestId),
            array_replace($ctx, array('management_rollback_action' => 'site.identity.update')));
        throw new LogicException('Cross-action rollback was incorrectly accepted.');
    } catch (RuntimeException $expected) {
        // The snapshot belongs to the SEO action, not the settings action.
    }
    $rollback = $runner->rollback(array('request_id' => $requestId), $ctx);
    $afterSnippet = $registry->execute('yoast.snippet.inspect', array('id' => $id));
    if (($rollback['result']['restored'] ?? false) !== true || $afterSnippet['fields'] !== $beforeSnippet['fields']) {
        throw new RuntimeException('The central Yoast restore did not verify the original snippet.');
    }
    echo "Central signed-action Yoast snippet restore and cross-action restriction OK\n";
    echo "Official Yoast SEO native Abilities WordPress runtime, edit, readback and rollback OK\n";
} finally {
    wp_delete_post($id,true);
}
