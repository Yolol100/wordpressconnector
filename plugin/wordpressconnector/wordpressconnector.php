<?php
/**
 * Plugin Name: WordPress Connector
 * Plugin URI: https://github.com/Yolol100/wordpressconnector
 * Description: Connect WordPress to trusted Webactueel GitHub OIDC runtimes after administrator pairing. Manage WordPress, Elementor, WooCommerce and SEO through guarded native actions; signed releases appear in Plugins as native updates.
 * Version: 1.23.1
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Author: Webactueel
 * License: GPL-2.0-or-later
 * Text Domain: wordpressconnector
 * Update URI: https://github.com/Yolol100/wordpressconnector
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
define( 'WPCONNECTOR_VERSION', '1.23.1' );
define( 'WPCONNECTOR_FILE', __FILE__ );
define( 'WPCONNECTOR_PATH', plugin_dir_path( __FILE__ ) );
$wpconnector_files = array(
	'includes/Support/Json.php',
	'includes/Support/class-fingerprint.php',
	'includes/Support/Input.php',
	'includes/Security/Policy.php',
	'includes/Security/class-filesystempolicy.php',
	'includes/Security/SitePairing.php',
	'includes/Security/GitHubOidc.php',
	'includes/Security/class-nativeoauthserver.php',
	'includes/Security/OAuthResourceServer.php',
	'includes/Security/class-outboundreadprotocol.php',
	'includes/Security/class-outboundlocalauthorization.php',
	'includes/Security/class-outboundmanagementauthorization.php',
	'includes/Security/class-ownerconfig.php',
	'includes/Security/class-outboundmanagementwrite.php',
	'includes/Security/class-outboundmanagementread.php',
	'includes/Security/class-outboundreadclient.php',
	'includes/Security/class-outboundwake.php',
	'includes/Security/class-outboundfilecanary.php',
	'includes/Security/class-outboundreadenrollment.php',
	'includes/Security/ReleaseApproval.php',
	'includes/Runtime/class-request.php',
	'includes/Runtime/class-result.php',
	'includes/Runtime/class-diagnostics.php',
	'includes/Runtime/SnapshotStore.php',
	'includes/Runtime/ProcessedStore.php',
	'includes/Runtime/class-registry.php',
	'includes/Adapters/class-discoveryadapter.php',
	'includes/Adapters/class-administrationinspectadapter.php',
	'includes/Adapters/class-shopmanagementadapter.php',
	'includes/Adapters/class-widgetadapter.php',
	'includes/Adapters/class-connectionreadinessadapter.php',
	'includes/Adapters/AbilitiesAdapter.php',
	'includes/Adapters/class-coreadapter.php',
	'includes/Adapters/class-centraldrafttitleadapter.php',
	'includes/Adapters/class-gutenbergadapter.php',
	'includes/Adapters/class-siteeditoradapter.php',
	'includes/Adapters/ElementorCapabilitiesAdapter.php',
	'includes/Adapters/class-elementoradapter.php',
	'includes/Adapters/class-elementorformsadapter.php',
	'includes/Adapters/WooCommerceAdapter.php',
	'includes/Adapters/class-woocommercesettingsadapter.php',
	'includes/Adapters/class-woocommerceoperationsadapter.php',
	'includes/Adapters/class-woocommercefulfillmentadapter.php',
	'includes/Adapters/class-acfadapter.php',
	'includes/Adapters/class-portfoliostatsadapter.php',
	'includes/Adapters/class-yoastadapter.php',
	'includes/Adapters/class-yoastsnippetadapter.php',
	'includes/Adapters/class-yoasttemplatesettingsadapter.php',
	'includes/Adapters/class-yoastfeaturesettingsadapter.php',
	'includes/Adapters/class-yoastnativeabilitiesadapter.php',
	'includes/Adapters/class-mediaadapter.php',
	'includes/Adapters/class-autoimageattributesadapter.php',
	'includes/Adapters/class-gtranslatesettingsadapter.php',
	'includes/Adapters/class-optimizersettingsadapter.php',
	'includes/Adapters/class-pluginsettingsadapter.php',
	'includes/Adapters/class-cachemaintenanceadapter.php',
	'includes/Adapters/class-codesnippetsadapter.php',
	'includes/Adapters/class-customcssadapter.php',
	'includes/Adapters/class-filesystemadapter.php',
	'includes/Adapters/class-pluginpackageadapter.php',
	'includes/Adapters/class-recoverypointprovider.php',
	'includes/Adapters/ConnectorUpdateAdapter.php',
	'includes/Adapters/class-siteidentityadapter.php',
	'includes/Adapters/SystemAdapter.php',
	'includes/Runtime/Runner.php',
	'includes/REST/AssetStore.php',
	'includes/REST/Controller.php',
	'includes/MCP/Controller.php',
	'includes/Admin/class-settings.php',
	'includes/Admin/class-outboundreadadmin.php',
	'includes/Admin/ElementorJsonExport.php',
	'includes/Admin/ElementorJsonImport.php',
	'includes/CLI/class-command.php',
	'includes/class-plugin.php',
);
foreach ( $wpconnector_files as $wpconnector_file ) {
	require_once WPCONNECTOR_PATH . $wpconnector_file;
}
Plugin::boot();
register_activation_hook(
	WPCONNECTOR_FILE,
	static function ( $network_wide = false ): void {
		if ( \Webactueel\WordPressConnector\Security\NativeOAuthServer::central_only_profile() ) {
			\Webactueel\WordPressConnector\Security\NativeOAuthServer::queue_central_activation( (bool) $network_wide );
			return;
		}
		\Webactueel\WordPressConnector\Security\SitePairing::approveOnActivation( (bool) $network_wide );
	}
);

register_deactivation_hook(
	WPCONNECTOR_FILE,
	array( \Webactueel\WordPressConnector\Security\OutboundReadClient::class, 'stop' )
);
