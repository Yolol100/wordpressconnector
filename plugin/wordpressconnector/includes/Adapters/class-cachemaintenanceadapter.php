<?php
/**
 * Registers and handles Cache Maintenance connector actions.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Adapters;

use RuntimeException;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Support\Fingerprint;

require_once __DIR__ . '/trait-cachemaintenanceadaptermethods.php';

/**
 * Registers and handles Cache Maintenance connector actions.
 */
final class CacheMaintenanceAdapter {
	use CacheMaintenanceAdapterMethods {
		handle_asset_cleanup_loopback as handleAssetCleanupLoopback;
	}

	private const LAYERS                        = array( 'elementor', 'wp_rocket', 'asset_cleanup' );
	private const ASSET_CLEANUP_LOOPBACK_ACTION = 'wpconnector_asset_cleanup_flush';
	private const ASSET_CLEANUP_TOKEN_PREFIX    = 'wpconnector_ac_flush_';
	private const ASSET_CLEANUP_TOKEN_TTL       = 60;

	/**
	 * Register the CacheMaintenance adapter actions and handlers.
	 *
	 * @param Registry $registry Action registry.
	 */
	public function register( Registry $registry ): void {
		add_action( 'admin_post_' . self::ASSET_CLEANUP_LOOPBACK_ACTION, array( $this, 'handleAssetCleanupLoopback' ) );
		add_action( 'admin_post_nopriv_' . self::ASSET_CLEANUP_LOOPBACK_ACTION, array( $this, 'handleAssetCleanupLoopback' ) );

		$registry->register(
			'maintenance.cache_capabilities',
			array( $this, 'capabilities' ),
			array(
				'privileged'             => true,
				'public_repository_safe' => true,
				'capability'             => 'manage_options',
				'description'            => 'Inspect availability and versions for the bounded Elementor, WP Rocket and Asset CleanUp cache maintenance layers.',
			)
		);

		$registry->register(
			'maintenance.cache_flush',
			array( $this, 'flush' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'capability'  => 'manage_options',
				'description' => 'Flush one bounded cache layer: Elementor files/data, WP Rocket full-domain page cache, or Asset CleanUp CSS/JS cache metadata.',
			)
		);
		$registry->register(
			'maintenance.cleanup',
			array( $this, 'cleanup' ),
			array( 'mutation' => true, 'privileged' => true, 'capability' => 'manage_options', 'description' => 'Remove expired transients and flush the WordPress object cache; revision pruning remains separately gated.' )
		);

	}


	/**
	 * Remove expired transient records and optionally flush the object cache.
	 *
	 * @param array $payload Cleanup selection.
	 * @param array $context Execution context.
	 * @return array Cleanup outcome.
	 * @throws \\RuntimeException If the cleanup request is invalid.
	 */
	public function cleanup( array $payload, array $context ): array {
		$allowed = array( 'expired_transients', 'flush_object_cache' );
		if ( array_diff( array_keys( $payload ), $allowed ) ) {
			throw new RuntimeException( 'maintenance.cleanup contains unsupported fields.' );
		}
		$expired = array_key_exists( 'expired_transients', $payload ) ? $payload['expired_transients'] : true;
		$flush = array_key_exists( 'flush_object_cache', $payload ) ? $payload['flush_object_cache'] : false;
		if ( ! is_bool( $expired ) || ! is_bool( $flush ) || ( ! $expired && ! $flush ) ) {
			throw new RuntimeException( 'maintenance.cleanup requires at least one explicit boolean cleanup action.' );
		}
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_delete_expired_transients' => $expired, 'would_flush_object_cache' => $flush, 'revision_pruning' => 'not_performed_without_recoverable_revision_snapshot' );
		}
		$deleted = 0;
		if ( $expired ) {
			if ( ! function_exists( 'delete_expired_transients' ) ) {
				require_once ABSPATH . 'wp-includes/option.php';
			}
			delete_expired_transients( true );
			$deleted = true;
		}
		$flushed = false;
		if ( $flush ) {
			$flushed = function_exists( 'wp_cache_flush' ) && wp_cache_flush();
			if ( ! $flushed ) {
				throw new RuntimeException( 'WordPress object cache flush was unavailable or failed.' );
			}
		}
		return array(
			'expired_transients_cleanup_requested' => $expired,
			'expired_transients_cleanup_completed' => $deleted,
			'object_cache_flushed' => $flushed,
			'revision_pruning' => 'not_performed_without_recoverable_revision_snapshot',
		);
	}

	/**
	 * Process the capabilities operation in the CacheMaintenance adapter.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 */
	public function capabilities( array $payload = array(), array $context = array() ): array {
		// This read is independent of request input; retain the common registry callback signature.
		unset( $payload, $context );

		$layers = array();
		foreach ( self::LAYERS as $layer ) {
			$layers[ $layer ] = $this->layer_state( $layer );
		}

		return array(
			'layers'      => $layers,
			'fingerprint' => Fingerprint::make( $layers ),
		);
	}

	/**
	 * Process the flush operation in the CacheMaintenance adapter.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function flush( array $payload, array $context ): array {
		$layer = isset( $payload['layer'] ) ? sanitize_key( (string) $payload['layer'] ) : '';
		if ( ! in_array( $layer, self::LAYERS, true ) ) {
			throw new RuntimeException( 'maintenance.cache_flush requires layer: elementor, wp_rocket or asset_cleanup.' );
		}

		// Regeneration is an explicit Elementor-only operation. Never interpret
		// strings or numbers as confirmation for this optional flag.
		$regenerate = array_key_exists( 'regenerate', $payload ) ? $payload['regenerate'] : false;
		if ( ! is_bool( $regenerate ) || ( $regenerate && 'elementor' !== $layer ) ) {
			throw new RuntimeException( 'Cache regeneration must be a boolean and is supported only for Elementor.' );
		}

		$before = $this->layer_state( $layer );
		if ( empty( $before['available'] ) ) {
			throw new RuntimeException( 'Requested cache layer is not available: ' . esc_html( $layer ) . '.' );
		}

		if ( $regenerate ) {
			$plugin        = class_exists( 'Elementor\\Plugin' ) ? \Elementor\Plugin::$instance : null;
			$files_manager = is_object( $plugin ) && isset( $plugin->files_manager ) ? $plugin->files_manager : null;
			if ( ! is_object( $files_manager ) || ! method_exists( $files_manager, 'generate_css' ) ) {
				throw new RuntimeException( 'Elementor CSS regeneration API is unavailable.' );
			}
		}

		$result = array(
			'layer'                 => $layer,
			'provider'              => $before['provider'],
			'version'               => $before['version'],
			'available'             => true,
			'rollback_supported'    => false,
			'rebuild_mode'          => $regenerate ? 'generate_css_after_clear' : $this->rebuild_mode( $layer ),
			'verification_scope'    => 'provider_completion_only',
			'regenerate_requested'  => $regenerate,
			'regenerate_invoked'    => false,
			'regeneration_verified' => null,
			'_current_fingerprint'  => Fingerprint::make( $before ),
		);

		if ( 'asset_cleanup' === $layer ) {
			$result['json_cache_files_before'] = $this->count_asset_cleanup_json_files();
		}

		if ( ! empty( $context['dry_run'] ) ) {
			$result['would_flush']       = true;
			$result['readback_verified'] = null;
			return $result;
		}

		if ( 'elementor' === $layer ) {
			$result['readback_verified'] = $this->flush_elementor();
			if ( $regenerate && true === $result['readback_verified'] ) {
				// Elementor's own API regenerates files. Its return value is not
				// proof that a particular public CSS URL is now reachable.
				// A provider event confirms the generator reached its completion
				// boundary. It does not prove that frontend CSS URLs return HTTP 200.
				$regenerated = false;
				$callback    = static function () use ( &$regenerated ): void {
					$regenerated = true;
				};
				add_action( 'elementor/core/files/after_generate_css', $callback, PHP_INT_MAX, 0 );
				try {
					\Elementor\Plugin::$instance->files_manager->generate_css();
				} finally {
					remove_action( 'elementor/core/files/after_generate_css', $callback, PHP_INT_MAX );
				}
				$result['regenerate_invoked']    = true;
				$result['regeneration_verified'] = $regenerated;
				if ( ! $regenerated ) {
					throw new RuntimeException( 'Elementor CSS regeneration completion was not verified.' );
				}
			}
		} elseif ( 'wp_rocket' === $layer ) {
			$result['readback_verified'] = $this->flush_wp_rocket();
		} else {
			$result['readback_verified']      = $this->flush_asset_cleanup();
			$result['json_cache_files_after'] = $this->count_asset_cleanup_json_files();
		}

		if ( true !== $result['readback_verified'] ) {
			throw new RuntimeException( 'Cache flush verification failed for layer: ' . esc_html( $layer ) . '.' );
		}

		return $result;
	}

	/**
	 * Process the layer state operation in the CacheMaintenance adapter.
	 *
	 * @param string $layer Input for the operation.
	 *
	 * @return array Operation result.
	 */
	private function layer_state( string $layer ): array {
		if ( 'elementor' === $layer ) {
			$plugin        = class_exists( 'Elementor\\Plugin' ) ? \Elementor\Plugin::$instance : null;
			$files_manager = is_object( $plugin ) && isset( $plugin->files_manager ) ? $plugin->files_manager : null;
			return array(
				'provider'  => 'Elementor',
				'available' => is_object( $files_manager ) && method_exists( $files_manager, 'clear_cache' ),
				'version'   => defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : '',
			);
		}

		if ( 'wp_rocket' === $layer ) {
			return array(
				'provider'  => 'WP Rocket',
				'available' => function_exists( 'rocket_clean_domain' ),
				'version'   => defined( 'WP_ROCKET_VERSION' ) ? (string) WP_ROCKET_VERSION : '',
			);
		}

		$class = $this->ensure_asset_cleanup_class();
		return array(
			'provider'  => 'Asset CleanUp',
			'available' => '' !== $class && (
				is_callable( array( $class, 'clearCache' ) )
				|| is_callable( array( $class, 'clearAllCache' ) )
			),
			'version'   => defined( 'WPACU_PLUGIN_VERSION' ) ? (string) WPACU_PLUGIN_VERSION : '',
		);
	}

	/**
	 * Process the flush elementor operation in the CacheMaintenance adapter.
	 *
	 * @return bool Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function flush_elementor(): bool {
		$plugin        = class_exists( 'Elementor\\Plugin' ) ? \Elementor\Plugin::$instance : null;
		$files_manager = is_object( $plugin ) && isset( $plugin->files_manager ) ? $plugin->files_manager : null;
		if ( ! is_object( $files_manager ) || ! method_exists( $files_manager, 'clear_cache' ) ) {
			throw new RuntimeException( 'Elementor cache API is unavailable.' );
		}

		$verified = false;
		$callback = static function () use ( &$verified ): void {
			$verified = true;
		};

		add_action( 'elementor/core/files/clear_cache', $callback, PHP_INT_MAX, 0 );
		try {
			$files_manager->clear_cache();
		} finally {
			remove_action( 'elementor/core/files/clear_cache', $callback, PHP_INT_MAX );
		}

		return $verified;
	}

	/**
	 * Process the flush wp rocket operation in the CacheMaintenance adapter.
	 *
	 * @return bool Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function flush_wp_rocket(): bool {
		if ( ! function_exists( 'rocket_clean_domain' ) ) {
			throw new RuntimeException( 'WP Rocket cache API is unavailable.' );
		}

		$verified = false;
		$callback = static function () use ( &$verified ): void {
			$verified = true;
		};

		add_action( 'rocket_after_clean_domain', $callback, PHP_INT_MAX, 0 );
		try {
			$result = rocket_clean_domain();
		} finally {
			remove_action( 'rocket_after_clean_domain', $callback, PHP_INT_MAX );
		}

		if ( true === $result || $verified ) {
			return true;
		}

		if ( ! function_exists( 'rocket_clean_cache_dir' ) ) {
			return false;
		}

		$fallback_verified = false;
		$fallback_callback = static function () use ( &$fallback_verified ): void {
			$fallback_verified = true;
		};

		add_action( 'after_rocket_clean_cache_dir', $fallback_callback, PHP_INT_MAX, 0 );
		try {
			rocket_clean_cache_dir();
		} finally {
			remove_action( 'after_rocket_clean_cache_dir', $fallback_callback, PHP_INT_MAX );
		}

		return $fallback_verified;
	}

	/**
	 * Process the flush asset cleanup operation in the CacheMaintenance adapter.
	 *
	 * @return bool Operation result.
	 */
	private function flush_asset_cleanup(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return $this->flush_asset_cleanup_via_loopback();
		}

		return $this->flush_asset_cleanup_direct();
	}

	/**
	 * Process the flush asset cleanup via loopback operation in the CacheMaintenance adapter.
	 *
	 * @return bool Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function flush_asset_cleanup_via_loopback(): bool {
		$token     = bin2hex( random_bytes( 32 ) );
		$key       = substr( hash( 'sha256', $token ), 0, 32 );
		$transient = self::ASSET_CLEANUP_TOKEN_PREFIX . $key;
		$digest    = hash( 'sha256', $token );

		if ( ! set_transient( $transient, $digest, self::ASSET_CLEANUP_TOKEN_TTL ) ) {
			throw new RuntimeException( 'Could not create the one-time Asset CleanUp loopback authorization.' );
		}

		try {
			$response = wp_remote_post(
				admin_url( 'admin-post.php' ),
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'blocking'    => true,
					'sslverify'   => true,
					'headers'     => array(
						'Accept'                    => 'application/json',
						'Cache-Control'             => 'no-store',
						'User-Agent'                => 'Webactueel-WordPressConnector/asset-cleanup-loopback',
						'X-WPConnector-Cache-Key'   => $key,
						'X-WPConnector-Cache-Token' => $token,
					),
					'body'        => array(
						'action' => self::ASSET_CLEANUP_LOOPBACK_ACTION,
					),
				)
			);
		} finally {
			delete_transient( $transient );
		}

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Asset CleanUp loopback request failed.' );
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			throw new RuntimeException( 'Asset CleanUp loopback returned an unsuccessful status.' );
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $decoded )
			&& true === ( $decoded['success'] ?? false )
			&& true === ( $decoded['data']['verified'] ?? false );
	}

	/**
	 * Process the loopback hex header operation in the CacheMaintenance adapter.
	 *
	 * @param string $header_name Input for the operation.
	 * @param int    $length Input for the operation.
	 *
	 * @return string Operation result.
	 */
	private function loopback_hex_header( string $header_name, int $length ): string {
		return strtolower( $this->validated_server_text( $header_name, '/\A[a-f0-9]{' . $length . '}\z/i' ) );
	}

	/**
	 * Validate exact protocol bytes without normalizing malformed input.
	 *
	 * @param string $header_name Trusted server variable name.
	 * @param string $pattern     Exact validation expression.
	 * @return string Validated text or an empty string.
	 */
	private function validated_server_text( string $header_name, string $pattern ): string {
		if ( ! isset( $_SERVER[ $header_name ] ) || ! is_string( $_SERVER[ $header_name ] ) ) {
			return '';
		}
		$validated = filter_var(
			wp_unslash( $_SERVER[ $header_name ] ),
			FILTER_VALIDATE_REGEXP,
			array( 'options' => array( 'regexp' => $pattern ) )
		);
		if ( false === $validated || $_SERVER[ $header_name ] !== $validated ) {
			return '';
		}
		return $validated;
	}

	/**
	 * Process the flush asset cleanup direct operation in the CacheMaintenance adapter.
	 *
	 * @return bool Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function flush_asset_cleanup_direct(): bool {
		$class  = $this->ensure_asset_cleanup_class();
		$method = '';

		if ( '' !== $class && is_callable( array( $class, 'clearCache' ) ) ) {
			$method = 'clearCache';
		} elseif ( '' !== $class && is_callable( array( $class, 'clearAllCache' ) ) ) {
			$method = 'clearAllCache';
		}

		if ( '' === $method ) {
			throw new RuntimeException( 'Asset CleanUp cache API is unavailable.' );
		}

		if ( ! defined( 'WPACU_PLUGIN_ID' ) ) {
			throw new RuntimeException( 'Asset CleanUp cache verification marker is unavailable.' );
		}

		/*
		 * Asset CleanUp owns two completion signals after clearCache():
		 * - the wpacu_clear_cache_after action;
		 * - the <plugin-id>_last_clear_cache transient.
		 *
		 * Either signal proves the provider reached its completion boundary.
		 * Do not plant connector-owned sentinel transients: Asset CleanUp is
		 * not required to purge arbitrary transient names, which caused false
		 * negatives even when the provider flush completed successfully.
		 */
		$transient        = (string) WPACU_PLUGIN_ID . '_last_clear_cache';
		$before           = get_transient( $transient );
		$started_at       = time();
		$verified_by_hook = false;
		$callback         = static function () use ( &$verified_by_hook ): void {
			$verified_by_hook = true;
		};

		add_action( 'wpacu_clear_cache_after', $callback, PHP_INT_MAX, 0 );
		try {
			call_user_func( array( $class, $method ) );
		} finally {
			remove_action( 'wpacu_clear_cache_after', $callback, PHP_INT_MAX );
		}

		$after              = get_transient( $transient );
		$before_value       = is_numeric( $before ) ? (int) $before : 0;
		$after_value        = is_numeric( $after ) ? (int) $after : 0;
		$timestamp_verified = $after_value >= ( $started_at - 1 )
			&& $after_value >= $before_value;

		return $verified_by_hook || $timestamp_verified;
	}

	/**
	 * Ensure asset cleanup class for the CacheMaintenance adapter.
	 *
	 * @return string Operation result.
	 */
	private function ensure_asset_cleanup_class(): string {
		$class = 'WpAssetCleanUp\\OptimiseAssets\\OptimizeCommon';
		if ( class_exists( $class ) ) {
			return $class;
		}

		$classes_path = defined( 'WPACU_PLUGIN_CLASSES_PATH' )
			? (string) WPACU_PLUGIN_CLASSES_PATH
			: ( defined( 'WPACU_PLUGIN_DIR' )
				? rtrim( (string) WPACU_PLUGIN_DIR, '/\\' ) . DIRECTORY_SEPARATOR . 'classes'
				: '' );

		$base = '' !== $classes_path ? realpath( $classes_path ) : false;
		if ( false === $base || ! is_dir( $base ) ) {
			return '';
		}

		static $autoload_registered = false;

		if ( ! $autoload_registered ) {
			$prefix = 'WpAssetCleanUp\\';

			spl_autoload_register(
				static function ( string $class_name ) use ( $base, $prefix ): void {
					if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
						return;
					}

					$relative = substr( $class_name, strlen( $prefix ) );
					if ( false === $relative || '' === $relative ) {
						return;
					}

					$relative  = str_replace( '\\', DIRECTORY_SEPARATOR, $relative ) . '.php';
					$candidate = $base . DIRECTORY_SEPARATOR . $relative;
					$real      = realpath( $candidate );

					if (
						false === $real
						|| 0 !== strpos( $real, rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR )
						|| ! is_file( $real )
					) {
						return;
					}

					include_once $real;
				}
			);

			$autoload_registered = true;
		}

		return class_exists( $class ) ? $class : '';
	}

	/**
	 * Process the count asset cleanup json files operation in the CacheMaintenance adapter.
	 *
	 * @return int Operation result.
	 */
	private function count_asset_cleanup_json_files(): int {
		$directory = defined( 'WP_CONTENT_DIR' )
			? rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/cache/asset-cleanup'
			: '';

		if ( '' === $directory || ! is_dir( $directory ) ) {
			return 0;
		}

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS )
			);
		} catch ( \UnexpectedValueException $error ) {
			return 0;
		}

		$count = 0;
		foreach ( $iterator as $item ) {
			if ( $item->isFile() && 'json' === strtolower( (string) $item->getExtension() ) ) {
				++$count;
				if ( $count >= 10000 ) {
					break;
				}
			}
		}

		return $count;
	}

	/**
	 * Process the rebuild mode operation in the CacheMaintenance adapter.
	 *
	 * @param string $layer Input for the operation.
	 *
	 * @return string Operation result.
	 */
	private function rebuild_mode( string $layer ): string {
		if ( 'elementor' === $layer ) {
			return 'regenerate_on_next_page_request';
		}
		if ( 'wp_rocket' === $layer ) {
			return 'wp_rocket_preload_if_enabled';
		}
		return 'regenerate_optimized_assets_on_next_eligible_request';
	}
}
