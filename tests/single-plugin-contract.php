<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $content = file_get_contents($root . '/' . $relative);
    if (false === $content) {
        fwrite(STDERR, "Unable to read {$relative}.\n");
        exit(1);
    }
    return $content;
};
$main=$read('plugin/wordpressconnector/wordpressconnector.php');
$plugin=$read('plugin/wordpressconnector/includes/class-plugin.php');
$elementor=$read('plugin/wordpressconnector/includes/Adapters/class-elementoradapter.php');
$elementor.=$read('plugin/wordpressconnector/includes/Adapters/trait-elementoradapteractions.php');
$capabilities=$read('plugin/wordpressconnector/includes/Adapters/ElementorCapabilitiesAdapter.php');
$forms=$read('plugin/wordpressconnector/includes/Adapters/class-elementorformsadapter.php');
$export=$read('plugin/wordpressconnector/includes/Admin/ElementorJsonExport.php');
$export.=$read('plugin/wordpressconnector/includes/Admin/trait-elementorjsonexportmethods.php');
$import=$read('plugin/wordpressconnector/includes/Admin/ElementorJsonImport.php');
$import.=$read('plugin/wordpressconnector/includes/Admin/trait-elementorjsonimportmethods.php');
$settings=$read('plugin/wordpressconnector/includes/Admin/class-settings.php');
$settings.=$read('plugin/wordpressconnector/includes/Admin/trait-settingsmethods.php');
$adminUi=$read('plugin/wordpressconnector/assets/admin-ui.js');
$catalog=$read('docs/ACTION-CATALOG.md');
$normalizedExport=preg_replace('/\s+/','',$export);
$normalizedImport=preg_replace('/\s+/','',$import);
$normalizedCapabilities=preg_replace('/\s+/','',$capabilities);
$normalizedForms=preg_replace('/\s+/','',$forms);
if(!is_string($normalizedExport)||!is_string($normalizedImport)||!is_string($normalizedCapabilities)||!is_string($normalizedForms)) {
    exit(1);
}
foreach(array('includes/Security/GitHubOidc.php','includes/Adapters/AbilitiesAdapter.php','includes/Adapters/class-cachemaintenanceadapter.php','includes/Adapters/class-codesnippetsadapter.php','includes/Adapters/ElementorCapabilitiesAdapter.php','includes/Adapters/class-elementorformsadapter.php','includes/Admin/ElementorJsonExport.php','includes/Admin/ElementorJsonImport.php','includes/Adapters/class-yoastadapter.php') as $relative) {
    if(strpos($main,$relative)===false) {
        fwrite(STDERR,"Main plugin bootstrap is missing {$relative}.\n");
        exit(1);
    }
}
foreach(array('AbilitiesAdapter','CacheMaintenanceAdapter','CodeSnippetsAdapter','ElementorCapabilitiesAdapter','ElementorFormsAdapter','ElementorJsonExport','ElementorJsonImport','YoastAdapter') as $class) {
    if(strpos($plugin,'new '.$class.'()')===false) {
        fwrite(STDERR,"Plugin registry is missing {$class}.\n");
        exit(1);
    }
}
if(preg_match("/update_post_meta\\([^;]*['_\"]_elementor_data['\"]/s",$elementor)||preg_match("/update_post_meta\\([^;]*['_\"]_elementor_data['\"]/s",$forms)||preg_match("/update_post_meta\\s*\\([^;]*['_\"]_elementor_data['\"]/s",$import)) {
    fwrite(STDERR,"Direct _elementor_data writes are forbidden.\n");
    exit(1);
}
foreach(array('->save(','get_elements_data','get_db_document_settings','assert_document_readback') as $needle) {
    if(strpos($elementor,$needle)===false) {
        fwrite(STDERR,"Elementor document API/readback contract is missing: {$needle}.\n");
        exit(1);
    }
}
foreach(array('maintenance.cache_capabilities','maintenance.cache_flush','code_snippets.patch','code_snippets.restore_code','custom_css.patch','elementor.capabilities','elementor.inventory','elementor.form_capabilities','elementor.form_inspect','elementor.form_upsert','wordpress.abilities','yoast.inspect','yoast.update','yoast.site_representation.inspect','yoast.site_representation.update') as $action) {
    if(strpos($catalog,'`'.$action.'`')===false) {
        fwrite(STDERR,"Action catalog is missing {$action}.\n");
        exit(1);
    }
}
foreach(array("register('elementor.inventory'",'missing_widgets','widget_source','next_offset') as $needle) {
    if(strpos($normalizedCapabilities,str_replace(' ','',$needle))===false) {
        fwrite(STDERR,"Elementor inventory contract is missing: {$needle}.\n");
        exit(1);
    }
}
foreach(array("register('elementor.form_capabilities'","register('elementor.form_inspect'","register('elementor.form_upsert'",'schema_fingerprint','submit_action_choice_keys','atomic_props_schema','restore_snapshot') as $needle) {
    if(strpos($normalizedForms,str_replace(' ','',$needle))===false) {
        fwrite(STDERR,"Elementor forms contract is missing: {$needle}.\n");
        exit(1);
    }
}
foreach(array("privateconstPOST_TYPES=array('page','post','elementor_library')","add_filter('page_row_actions'","add_filter('post_row_actions'","current_user_can('edit_post'",'check_admin_referer',"isset(\$actions['export-template'])",'get_export_data','elementor/template_library/sources/local/export/elements','elementor/template_library/export/build_snapshots','ExportElementor+SiteParts','BUNDLE_FORMAT') as $needle) {
    if(strpos($normalizedExport,str_replace(' ','',$needle))===false) {
        fwrite(STDERR,"Elementor JSON export contract is missing: {$needle}.\n");
        exit(1);
    }
}
foreach(array('ImportElementorJSON','replaceDocument','createDocument','CreatenewdraftfromJSON','elementor_library','MAX_BYTES') as $needle) {
    if(strpos($normalizedImport,$needle)===false) {
        fwrite(STDERR,"Elementor JSON import contract is missing: {$needle}.\n");
        exit(1);
    }
}
if(strpos($settings,'WPCONNECTOR_SITE_URL')!==false||strpos($settings,'WPCONNECTOR_REST_APPLICATION_PASSWORD')!==false||strpos($settings,'register_setting(')!==false||strpos($settings,'renderCheckbox')!==false) {
    fwrite(STDERR,"Manual connector credentials, repository configuration or checkboxes must not be stored in WordPress settings.\n");
    exit(1);
}
foreach(array('wpconnector-admin-root','wrap wpconnector-admin',"wp_localize_script( 'wpconnector-admin-ui', 'WPConnectorAdminUI', \$config )") as $needle) {
    if(strpos($settings,$needle)===false) {
        fwrite(STDERR,"React admin mount/localization contract is missing: {$needle}.\n");
        exit(1);
    }
}
foreach(array('wp.element','wp.components','wp.dataviews','DataViews') as $needle) {
    if(strpos($adminUi,$needle)===false) {
        fwrite(STDERR,"WordPress-native React UI contract is missing: {$needle}.\n");
        exit(1);
    }
}
if(strpos($settings,'Legacy Elementor JSON Bridge detected.')!==false || strpos($adminUi,'Legacy Elementor JSON Bridge detected.')!==false) {
    fwrite(STDERR,"Legacy bridge warning must not be rendered by the React admin UI.\n");
    exit(1);
}
if(strpos($settings,'WP Agent')!==false) {
    fwrite(STDERR,"Retired WP Agent preference remains in connector settings.\n");
    exit(1);
}
echo "single-plugin zero-config contract OK\n";
