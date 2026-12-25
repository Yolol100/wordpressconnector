<?php
/**
 * A signed, staging-only wake hint for the existing outbound queue.
 *
 * @package WordPressConnector
 */

declare( strict_types=1 );

namespace Webactueel\WordPressConnector\Security;

use Throwable;
use Webactueel\WordPressConnector\Runtime\ProcessedStore;

/** No native action, credential or permission is accepted by this endpoint. */
final class OutboundWake {
	private const ORIGIN = 'https://test.vroomrijscholen.nl';
	private const DOMAIN = 'webactueel/wordpress-outbound-wake/v1';

	/** True only for an explicitly opted-in installation at the exact staging origin. */
	public static function enabled(): bool {
		return defined( 'WPCONNECTOR_OUTBOUND_WAKE_ENABLED' ) && true === constant( 'WPCONNECTOR_OUTBOUND_WAKE_ENABLED' ) &&
			is_ssl() && OutboundReadClient::setup_available() && self::ORIGIN === OutboundLocalAuthorization::origin();
	}

	/**
	 * Verify the signed purpose, site, binding, audience and time window.
	 *
	 * @param string $body Exact JSON bytes.
	 * @param string $proof Detached signature.
	 * @param string $binding Current site binding.
	 * @param string $key Pinned central public key.
	 * @param int    $now Current server time.
	 * @return array|null
	 */
	public static function verify( string $body, string $proof, string $binding, string $key, int $now ): ?array {
		if ( strlen( $body ) > 1024 || 32 !== strlen( $key ) || ! preg_match( '/^[a-f0-9]{32}$/D', $binding ) ||
			! preg_match( '/^[a-zA-Z0-9_-]{86}$/D', $proof ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return null;
		}
		try {
			$signature = sodium_base642bin( $proof, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			if ( 64 !== strlen( $signature ) || sodium_bin2base64( $signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) !== $proof ||
				! sodium_crypto_sign_verify_detached( $signature, self::DOMAIN . "\n" . $body, $key ) ) {
				return null;
			}
			$packet = json_decode( $body, true, 8, JSON_THROW_ON_ERROR );
			if ( ! is_array( $packet ) || 7 !== count( $packet ) ||
				array_diff( array( 'aud', 'site', 'grant', 'nonce', 'purpose', 'job', 'ts' ), array_keys( $packet ) ) ||
				OutboundReadProtocol::audience() !== $packet['aud'] || self::ORIGIN !== $packet['site'] || $binding !== $packet['grant'] ||
				! is_string( $packet['nonce'] ) || ! preg_match( '/^[a-f0-9]{32}$/D', $packet['nonce'] ) ||
				! in_array( $packet['purpose'], array( 'identity', 'management', 'refresh' ), true ) ||
				( 'refresh' === $packet['purpose'] ? null !== $packet['job'] : ( ! is_string( $packet['job'] ) || ! preg_match( '/^[a-f0-9]{32}$/D', $packet['job'] ) ) ) ||
				! is_int( $packet['ts'] ) || $packet['ts'] < $now - 30 || $packet['ts'] > $now + 5 ) {
				return null;
			}
			return $packet;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Inspect the current signed request without invoking a provider.
	 *
	 * @param \WP_REST_Request $request The exact REST request.
	 * @return array|null
	 */
	private static function authorized( \WP_REST_Request $request ): ?array {
		if ( ! self::enabled() || 'POST' !== $request->get_method() || 'application/json' !== $request->get_header( 'content-type' ) ||
			'' !== (string) $request->get_header( 'authorization' ) || '' !== (string) $request->get_header( 'cookie' ) ) {
			return null;
		}
		list( $site_key, $server_key ) = OutboundReadClient::configured_keys();
		$binding                       = OutboundReadClient::scheduled_binding( $site_key, $server_key );
		$grant                         = OutboundLocalAuthorization::current( $site_key, $server_key );
		if ( '' === $grant || 64 !== strlen( $site_key ) ) {
			return null;
		}
		return self::verify( $request->get_body(), (string) $request->get_header( 'x-wp-wake-signature' ), $binding, $server_key, time() );
	}

	/**
	 * Register the bounded route; only a verified one-use wake reaches the callback.
	 *
	 * @param callable $dispatch Existing bounded outbound operation selector.
	 */
	public static function register( callable $dispatch ): void {
		if ( ! self::enabled() ) {
			return;
		}
		add_action(
			'rest_api_init',
			static function () use ( $dispatch ): void {
				register_rest_route(
					'webactueel-wordpress-connector/v1',
					'/outbound-wake',
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'permission_callback' => static function ( \WP_REST_Request $request ): bool {
							return null !== self::authorized( $request );
						},
						'callback'            => static function ( \WP_REST_Request $request ) use ( $dispatch ): \WP_REST_Response {
							$packet = self::authorized( $request );
							if ( null === $packet ) {
								return new \WP_REST_Response( null, 403 );
							}
							// Persist the accepted signal before any poll. The native
							// job lease and Runner keep their own independent guards.
							$id    = 'outbound-wake-' . $packet['nonce'];
							$hash  = hash( 'sha256', $request->get_body() );
							$store = new ProcessedStore();
							try {
								$store->begin( $id, $hash, 'outbound.wake' );
								$store->put( $id, $hash, 'outbound.wake', $hash );
								if ( self::authorized( $request ) !== $packet ) {
									return new \WP_REST_Response( null, 403 );
								}
								$accepted = $dispatch( $packet['purpose'], $packet['job'] );
								return new \WP_REST_Response( null, false === $accepted ? 503 : 204 );
							} catch ( Throwable $error ) {
								return new \WP_REST_Response( null, 403 );
							}
						},
					)
				);
			}
		);
	}
}
