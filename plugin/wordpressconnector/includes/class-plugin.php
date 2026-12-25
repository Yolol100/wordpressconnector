<?php
/**
 * Bootstraps and connects WordPress Connector services.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector;

use Webactueel\WordPressConnector\Adapters\AbilitiesAdapter;
use Webactueel\WordPressConnector\Adapters\AdministrationInspectAdapter;
use Webactueel\WordPressConnector\Adapters\ShopManagementAdapter;
use Webactueel\WordPressConnector\Adapters\WidgetAdapter;
use Webactueel\WordPressConnector\Adapters\AcfAdapter;
use Webactueel\WordPressConnector\Adapters\AutoImageAttributesAdapter;
use Webactueel\WordPressConnector\Adapters\ConnectorUpdateAdapter;
use Webactueel\WordPressConnector\Adapters\ConnectionReadinessAdapter;
use Webactueel\WordPressConnector\Adapters\CacheMaintenanceAdapter;
use Webactueel\WordPressConnector\Adapters\CodeSnippetsAdapter;
use Webactueel\WordPressConnector\Adapters\CoreAdapter;
use Webactueel\WordPressConnector\Adapters\CentralDraftTitleAdapter;
use Webactueel\WordPressConnector\Adapters\CustomCssAdapter;
use Webactueel\WordPressConnector\Adapters\DiscoveryAdapter;
use Webactueel\WordPressConnector\Adapters\ElementorAdapter;
use Webactueel\WordPressConnector\Adapters\ElementorCapabilitiesAdapter;
use Webactueel\WordPressConnector\Adapters\ElementorFormsAdapter;
use Webactueel\WordPressConnector\Adapters\FilesystemAdapter;
use Webactueel\WordPressConnector\Adapters\GutenbergAdapter;
use Webactueel\WordPressConnector\Adapters\SiteEditorAdapter;
use Webactueel\WordPressConnector\Adapters\MediaAdapter;
use Webactueel\WordPressConnector\Adapters\PluginPackageAdapter;
use Webactueel\WordPressConnector\Adapters\GTranslateSettingsAdapter;
use Webactueel\WordPressConnector\Adapters\OptimizerSettingsAdapter;
use Webactueel\WordPressConnector\Adapters\PluginSettingsAdapter;
use Webactueel\WordPressConnector\Adapters\PortfolioStatsAdapter;
use Webactueel\WordPressConnector\Adapters\SystemAdapter;
use Webactueel\WordPressConnector\Adapters\SiteIdentityAdapter;
use Webactueel\WordPressConnector\Adapters\WooCommerceAdapter;
use Webactueel\WordPressConnector\Adapters\WooCommerceSettingsAdapter;
use Webactueel\WordPressConnector\Adapters\WooCommerceOperationsAdapter;
use Webactueel\WordPressConnector\Adapters\WooCommerceFulfillmentAdapter;
use Webactueel\WordPressConnector\Adapters\YoastAdapter;
use Webactueel\WordPressConnector\Adapters\YoastSnippetAdapter;
use Webactueel\WordPressConnector\Adapters\YoastTemplateSettingsAdapter;
use Webactueel\WordPressConnector\Adapters\YoastFeatureSettingsAdapter;
use Webactueel\WordPressConnector\Adapters\YoastNativeAbilitiesAdapter;
use Webactueel\WordPressConnector\Admin\ElementorJsonExport;
use Webactueel\WordPressConnector\Admin\ElementorJsonImport;
use Webactueel\WordPressConnector\Admin\Settings;
use Webactueel\WordPressConnector\Admin\OutboundReadAdmin;
use Webactueel\WordPressConnector\CLI\Command;
use Webactueel\WordPressConnector\REST\AssetStore;
use Webactueel\WordPressConnector\REST\Controller;
use Webactueel\WordPressConnector\MCP\Controller as McpController;
use Webactueel\WordPressConnector\Security\OAuthResourceServer;
use Webactueel\WordPressConnector\Security\NativeOAuthServer;
use Webactueel\WordPressConnector\Security\OutboundReadClient;
use Webactueel\WordPressConnector\Security\OutboundFileCanary;
use Webactueel\WordPressConnector\Security\OutboundManagementRead;
use Webactueel\WordPressConnector\Security\ReleaseApproval;
use Webactueel\WordPressConnector\Runtime\ProcessedStore;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Runner;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;

/**
 * Bootstraps and connects WordPress Connector services.
 */
final class Plugin {
	/**
	 * Process the boot operation in the Plugin component.
	 */
	public static function boot(): void {
		OutboundReadClient::register();
		add_action(
			'before_woocommerce_init',
			static function (): void {
				if ( class_exists( 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WPCONNECTOR_FILE, true );
				}
			}
		);

		$registry = new Registry();
		$adapters = array(
			new DiscoveryAdapter(),
			new AdministrationInspectAdapter(),
			new ShopManagementAdapter(),
			new WidgetAdapter(),
			new ConnectionReadinessAdapter(),
			new AbilitiesAdapter(),
			new CoreAdapter(),
			new CentralDraftTitleAdapter(),
			new GutenbergAdapter(),
			new SiteEditorAdapter(),
			new ElementorCapabilitiesAdapter(),
			new ElementorAdapter(),
			new ElementorFormsAdapter(),
			new WooCommerceAdapter(),
			new WooCommerceSettingsAdapter(),
			new WooCommerceOperationsAdapter(),
			new WooCommerceFulfillmentAdapter(),
			new AcfAdapter(),
			new PortfolioStatsAdapter(),
			new YoastAdapter(),
			new YoastSnippetAdapter(),
			new YoastTemplateSettingsAdapter(),
			new YoastFeatureSettingsAdapter(),
			new YoastNativeAbilitiesAdapter(),
			new MediaAdapter(),
			new AutoImageAttributesAdapter(),
			new GTranslateSettingsAdapter(),
			new OptimizerSettingsAdapter(),
			new PluginSettingsAdapter(),
			new CacheMaintenanceAdapter(),
			new CodeSnippetsAdapter(),
			new CustomCssAdapter(),
			new FilesystemAdapter(),
			new PluginPackageAdapter(),
			new ConnectorUpdateAdapter(),
			new SiteIdentityAdapter(),
			new SystemAdapter(),
		);

		foreach ( $adapters as $adapter ) {
			$adapter->register( $registry );
		}

		do_action( 'wpconnector_register_actions', $registry );
		OutboundReadAdmin::register( $registry );

		$runner = new Runner( $registry, new SnapshotStore(), new ProcessedStore() );
		add_action(
			OutboundReadClient::CRON_HOOK,
			static function () use ( $runner ): void {
				OutboundFileCanary::tick( $runner );
			},
			20
		);
		add_action(
			OutboundReadClient::CRON_HOOK,
			static function () use ( $registry, $runner ): void {
				OutboundManagementRead::tick( $registry, $runner );
			},
			30
		);
		OutboundManagementRead::register_wake( $registry, $runner );
		( new Settings( $registry ) )->register();
		( new ElementorJsonExport() )->register();
		( new ElementorJsonImport() )->register();
		$rest_controller = new Controller( $runner, new AssetStore() );
		$rest_controller->register();
		( new NativeOAuthServer() )->register();
		$oauth_resource = new OAuthResourceServer();
		$oauth_resource->register();
		( new ReleaseApproval() )->register();
		( new McpController( $runner, $registry, array( $rest_controller, 'authorize' ), $oauth_resource ) )->register();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'wordpress-connector', new Command( $runner ) );
		}
	}
}
