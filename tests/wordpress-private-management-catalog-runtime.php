<?php
/** Native read-only group probe on the existing, disposable GitHub WP fixture. */
if (!defined('WP_CLI') || !WP_CLI || getenv('GITHUB_ACTIONS') !== 'true' ||
    realpath(ABSPATH) !== realpath(getenv('RUNNER_TEMP') . '/wordpress') ||
    home_url() !== 'http://wordpress.test' || !current_user_can('manage_options')) {
    throw new RuntimeException('Private catalog group probe requires the isolated CI administrator fixture.');
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$registryProperty = new ReflectionProperty(\Webactueel\WordPressConnector\Admin\OutboundReadAdmin::class, 'registry');
$registryProperty->setAccessible(true);
$registry = $registryProperty->getValue();
$catalog = $registry->catalog();
$runner = $registry->descriptor('connector.actions')['handler'][0];
$groups = array();
foreach ($catalog as $action => $descriptor) {
    $groups[explode('.', $action, 2)[0]][$action] = $descriptor;
}
ksort($groups);
if (count($catalog) !== 247 || count($groups) !== 39 || !$runner instanceof \Webactueel\WordPressConnector\Runtime\Runner) {
    throw new RuntimeException('Installed native registry has unexpected action/group accounting.');
}
foreach (array('multisite.site.create','multisite.site.delete','multisite.site.list','multisite.site.update') as $removed) {
    if (isset($catalog[$removed])) throw new RuntimeException('Retired native action exposed: ' . $removed);
}
$nativeRead = static function (string $action, array $payload) use ($runner, $catalog): array {
    if (!isset($catalog[$action]) || $catalog[$action]['mutation'] !== false) {
        throw new RuntimeException('Group read probe is not a native read descriptor: ' . $action);
    }
    return $runner->run(\Webactueel\WordPressConnector\Runtime\Request::fromArray(array(
        'version'=>1,'request_id'=>'ci-catalog-read-' . str_replace('.', '-', $action),
        'action'=>$action,'payload'=>$payload,'dry_run'=>true,'confirm'=>true,
    )));
};
// No read probe may initiate an external HTTP request. This is native fixture
// evidence, not a live site or actual central owner grant proof.
$denyRemote = static fn() => new WP_Error('fixture_no_http', 'External HTTP denied in read-only fixture');
add_filter('pre_http_request', $denyRemote, 99);
try {
    $all = $nativeRead('connector.actions', array());
    if (($all['ok'] ?? false) !== true || array_keys($all['data']['actions'] ?? array()) !== array_keys($catalog)) {
        throw new RuntimeException('Full native catalog discovery failed.');
    }
    echo "NATIVE_CATALOG actions=247 groups=39\n";
    $posts = get_posts(array('post_type'=>'post','post_status'=>'publish','numberposts'=>1,'fields'=>'ids'));
    $postId = isset($posts[0]) ? (int)$posts[0] : 0;
    $mapping = array(
        'acf'=>array('acf.field_groups',array(),function_exists('acf_get_field_groups')),
        'auto_image_attributes'=>array('auto_image_attributes.inspect',array(),defined('IAFF_VERSION_NUM')||function_exists('iaff_get_settings')),
        'code_snippets'=>array('code_snippets.catalog_only.inspect',array(),is_plugin_active('code-snippets/code-snippets.php')&&class_exists('WooCommerce')),
        'comment'=>array('comment.list',array('per_page'=>1),true),
        'connector'=>array('connector.actions',array(),true),
        'core'=>array('core.inspect',array(),true),
        'cron'=>array('cron.list',array(),true),
        'custom_css'=>array('custom_css.inspect',array(),true),
        'elementor'=>array('elementor.capabilities',array(),class_exists('Elementor\\Plugin')),
        'filesystem'=>array('filesystem.inspect',array(),true),
        'gtranslate'=>array('gtranslate.settings.inspect',array(),is_plugin_active('gtranslate/gtranslate.php')),
        'gutenberg'=>array('gutenberg.inspect',array('id'=>$postId),$postId>0),
        'maintenance'=>array('maintenance.cache_capabilities',array(),true),
        'media'=>array('media.list',array('per_page'=>1),true),
        'menu'=>array('menu.list',array(),true),
        'meta'=>array('meta.get',array('object_type'=>'post','object_id'=>$postId,'key'=>'ci_public_metadata'),$postId>0),
        'network_option'=>array('network_option.get',array('name'=>'blogname'),is_multisite()),
        'optimizer'=>array('optimizer.settings.inspect',array('provider'=>'ewww'),function_exists('ewww_image_optimizer_get_option')),
        'option'=>array('option.get',array('name'=>'blogname'),true),
        'plugin'=>array('plugin.list',array(),true),
        'post'=>array('post.list',array('per_page'=>1),true),
        'recovery'=>array('recovery.verify',array(),false), // Separate exact native managed recovery fixture exercises signed-point verification.
        'role'=>array('role.list',array(),true),
        'settings'=>array('settings.inspect',array(),true),
        'shop'=>array('shop.inspect',array('per_page'=>1),class_exists('WooCommerce')),
        'site'=>array('site.identity.inspect',array(),true),
        'site_editor'=>array('site_editor.template.list',array('kind'=>'template'),function_exists('wp_is_block_theme')&&wp_is_block_theme()),
        'system'=>array('system.doctor',array(),true),
        'term'=>array('term.list',array('taxonomy'=>'category','per_page'=>1),true),
        'theme'=>array('theme.list',array(),true),
        'theme_mod'=>array('theme_mod.get',array('name'=>'custom_logo'),true),
        'user'=>array('user.list',array('per_page'=>1),true),
        'widget'=>array('widget.inspect',array(),true),
        'woocommerce'=>array('woocommerce.product.list',array('per_page'=>1),class_exists('WooCommerce')),
        'wordpress'=>array('wordpress.abilities',array(),true),
        'yoast'=>array('yoast.native.capabilities',array(),defined('WPSEO_VERSION')||defined('YOAST_SEO_VERSION')),
    );
    // Strict supplement exercises only previously unavailable native groups.
    // The full 39-group matrix retains its original coverage and accounting.
    $selected = getenv('WPC_CATALOG_SUPPLEMENT') ?: '';
    $supplements = array('providers'=>array('acf','auto_image_attributes','gtranslate','optimizer'),'multisite'=>array('network_option'));
    if ($selected !== '' && !isset($supplements[$selected])) throw new RuntimeException('Unknown catalog supplement.');
    $proof = array('PASS'=>0,'ONBEWEZEN'=>0,'NO_NATIVE_READ'=>0,'FAIL'=>0);
    $missing = array();
    foreach ($groups as $group => $actions) {
        if ($selected !== '' && !in_array($group,$supplements[$selected],true)) continue;
        $read = array_filter($actions, static fn($d) => $d['mutation'] === false);
        if (!$read) {
            ++$proof['NO_NATIVE_READ'];
            echo 'GROUP ' . $group . ' NO_NATIVE_READ declared_mutation_only=' . count($actions) . "\n";
            continue;
        }
        if (!isset($mapping[$group])) throw new RuntimeException('Unaccounted read-capable group: ' . $group);
        list($action,$payload,$available) = $mapping[$group];
        if (!isset($read[$action])) throw new RuntimeException('Mapped group probe is not registered: ' . $action);
        if (!$available) {
            ++$proof['ONBEWEZEN'];
            echo 'GROUP ' . $group . ' ONBEWEZEN ' . $action . ($group==='recovery'?' requires_exact_issued_point_separate_fixture':' provider_or_fixture_unavailable') . "\n";
            continue;
        }
        $result = $nativeRead($action,$payload);
        if (($result['ok'] ?? false) !== true || ($result['action'] ?? '') !== $action || ($result['dry_run'] ?? false) !== true || !is_array($result['data'] ?? null)) {
            ++$proof['FAIL'];
            $missing[] = $group . ':' . $action;
            // Output only error classification, never the data or provider error body.
            echo 'GROUP ' . $group . ' FAIL ' . $action . " native_read_error\n";
            continue;
        }
        if (($result['data']['available'] ?? true) === false) {
            ++$proof['ONBEWEZEN'];
            echo 'GROUP ' . $group . ' ONBEWEZEN ' . $action . " provider_capability_unavailable\n";
            continue;
        }
        ++$proof['PASS'];
        echo 'GROUP ' . $group . ' PASS ' . $action . " native_read\n";
    }
    if ($selected !== '') {
        $expected = count($supplements[$selected]);
        echo 'NATIVE_GROUP_SUPPLEMENT ' . $selected . ' ' . wp_json_encode($proof) . "\n";
        if (array_sum($proof) !== $expected || $proof['PASS'] !== $expected) {
            throw new RuntimeException('Native supplemental read proof incomplete: ' . implode(',',$missing));
        }
    } else {
        if (array_sum($proof) !== 39 || $proof['NO_NATIVE_READ'] !== 3 || count($mapping) !== 36) {
            throw new RuntimeException('Native group proof accounting is incomplete.');
        }
        echo 'NATIVE_GROUP_PROOF ' . wp_json_encode($proof) . "\n";
        if ($missing) throw new RuntimeException('Available native read probes failed: ' . implode(',',$missing));
    }
} finally {
    remove_filter('pre_http_request',$denyRemote,99);
}
