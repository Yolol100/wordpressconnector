<?php
/**
 * Registers and handles Connection Readiness connector actions.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Security\SitePairing;
use Webactueel\WordPressConnector\Security\Policy;
use Webactueel\WordPressConnector\Security\OAuthResourceServer;
use Webactueel\WordPressConnector\Security\NativeOAuthServer;

/**
 * Read-only administrative setup evidence.
 *
 * Detection is NOT OAuth authorization, a backup, or restoration proof.
 * Nothing in this adapter creates credentials, contacts hosts or writes state.
 */
final class ConnectionReadinessAdapter {
	private const BACKUP_PROVIDERS = array(
		'updraftplus/updraftplus.php'                     => 'UpdraftPlus',
		'wpvivid-backuprestore/wpvivid-backuprestore.php' => 'WPvivid',
		'duplicator/duplicator.php'                       => 'Duplicator',
		'backwpup/backwpup.php'                           => 'BackWPup',
	);

	/**
	 * Register the ConnectionReadiness adapter actions and handlers.
	 *
	 * @param Registry $registry Action registry.
	 */
	public function register( Registry $registry ): void {
		$registry->register(
			'connector.setup.inspect',
			array( $this, 'inspect' ),
			array(
				'privileged'  => true,
				'capability'  => 'manage_options',
				'description' => 'Read private setup readiness evidence for ChatGPT OAuth and full-site backup/recovery; detection does not prove authorization or restore.',
			)
		);
	}

	/**
	 * Process the inspect operation in the ConnectionReadiness adapter.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function inspect( array $payload = array(), array $context = array() ): array {
		// Registry supplies execution context; this read does not consume it.
		unset( $context );

		if ( array() !== $payload ) {
			throw new RuntimeException( 'Connection readiness does not accept parameters.' );
		}

		$endpoint         = rest_url( 'webactueel-wordpress-connector/v1/mcp' );
		$https            = is_ssl() && is_string( $endpoint )
			&& 'https' === strtolower( (string) wp_parse_url( $endpoint, PHP_URL_SCHEME ) );
		$paired           = SitePairing::pairedAdministratorId() > 0;
		$providers        = $this->active_backup_providers();
		$oauth_configured = class_exists( OAuthResourceServer::class, false ) && OAuthResourceServer::isConfigured();
		$native_oauth     = class_exists( NativeOAuthServer::class, false ) && NativeOAuthServer::is_enabled();

		return array(
			'read_only'                 => true,
			'wordpress'                 => array(
				'https_ready'                    => $https,
				'github_pairing_recorded'        => $paired,
				'github_oidc_execution_verified' => false,
			),
			'chatgpt'                   => array(
				'mcp_endpoint_https'           => $https,
				'oauth_21_ready'               => false,
				'oauth_authorization_verified' => false,
				'oauth_provider_configured'    => $oauth_configured,
				'state'                        => $oauth_configured ? 'configured_requires_independent_chatgpt_oauth_handshake' : 'requires_native_or_external_oauth_and_explicit_account_consent',
				'authorization_server_mode'    => $native_oauth ? 'wordpress_hosted_opt_in' : ( $oauth_configured ? 'external' : 'disabled' ),
			),
			'recovery'                  => array(
				'active_backup_plugins_detected' => $providers,
				'database_backup_verified'       => false,
				'site_files_backup_verified'     => false,
				'offsite_backup_verified'        => false,
				'staging_restore_verified'       => false,
				'state'                          => 'independent_host_backup_and_staging_restore_required',
			),
			'management'                => $this->management_readiness(),
			'high_risk_changes_cleared' => false,
		);
	}

	/**
	 * Capability and server-policy indicators are not proof that a write will succeed.
	 * The connected client's authentication, filesystem and hosting must be tested separately.
	 */
	private function management_readiness(): array {
		$capabilities = array();
		foreach ( array(
			'manage_options',
			'activate_plugins',
			'install_plugins',
			'update_plugins',
			'delete_plugins',
			'edit_plugins',
			'switch_themes',
			'install_themes',
			'update_themes',
			'delete_themes',
			'edit_themes',
			'edit_theme_options',
			'update_core',
			'list_users',
			'edit_users',
			'promote_users',
		) as $capability ) {
			$capabilities[ $capability ] = function_exists( 'current_user_can' )
				&& current_user_can( $capability );
		}

		return array(
			'capabilities'                         => $capabilities,
			'server_policy_gates'                  => array(
				'writes'            => Policy::flag( 'WPCONNECTOR_ALLOW_WRITES' ),
				'privileged'        => Policy::flag( 'WPCONNECTOR_ALLOW_PRIVILEGED' ),
				'sensitive'         => Policy::flag( 'WPCONNECTOR_ALLOW_SENSITIVE' ),
				'system_updates'    => Policy::flag( 'WPCONNECTOR_ALLOW_SYSTEM_UPDATES' ),
				'filesystem_writes' => Policy::flag( 'WPCONNECTOR_ALLOW_FILESYSTEM_WRITES' ),
			),
			'wordpress_file_modifications_allowed' => function_exists( 'wp_is_file_mod_allowed' )
				? (bool) wp_is_file_mod_allowed( 'plugin_update' ) : null,
			'connector_auto_update'                => $this->connector_auto_update_readiness(),
			'wordpress_file_editor_disabled'       => defined( 'DISALLOW_FILE_EDIT' ) && (bool) DISALLOW_FILE_EDIT,
			'permission_check_only'                => true,
			'site_write_verified'                  => false,
		);
	}

	/**
	 * Inspect only the native WordPress per-plugin preference and static flags.
	 * No cron execution, remote request or effective hosting-policy claim.
	 *
	 * @return array<string, bool|null>
	 */
	private function connector_auto_update_readiness(): array {
		$selected = null;
		if ( function_exists( 'get_site_option' ) ) {
			$plugins = get_site_option( 'auto_update_plugins', array() );
			if ( is_array( $plugins ) ) {
				$selected = false;
				foreach ( $plugins as $plugin ) {
					if ( ! is_string( $plugin ) || '' === $plugin ) {
						$selected = null;
						break;
					}
					if ( 'wordpressconnector/wordpressconnector.php' === $plugin ) {
						$selected = true;
					}
				}
			}
		}

		return array(
			'native_opt_in_recorded'              => $selected,
			'wp_cron_spawn_disabled'              => defined( 'DISABLE_WP_CRON' ) && (bool) DISABLE_WP_CRON,
			'automatic_updater_disabled_constant' => defined( 'AUTOMATIC_UPDATER_DISABLED' ) && (bool) AUTOMATIC_UPDATER_DISABLED,
			'effective_auto_update_verified'      => false,
			'background_execution_verified'       => false,
		);
	}

	/**
	 * Process the active backup providers operation in the ConnectionReadiness adapter.
	 *
	 * @return array Operation result.
	 */
	private function active_backup_providers(): array {
		$active = function_exists( 'get_option' )
			? get_option( 'active_plugins', array() ) : array();
		$active = is_array( $active ) ? $active : array();

		// Multisite network-wide activation uses plugin paths as option keys.
		$network = function_exists( 'get_site_option' )
			? get_site_option( 'active_sitewide_plugins', array() ) : array();
		if ( is_array( $network ) ) {
			$active = array_merge( $active, array_keys( $network ) );
		}

		$detected = array();
		foreach ( self::BACKUP_PROVIDERS as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				$detected[] = $name;
			}
		}
		// Neither an active plugin nor Core's upgrade-temp-backup is proof
		// of successful files+DB backup, an offsite copy, or staging restore.
		return $detected;
	}
}
