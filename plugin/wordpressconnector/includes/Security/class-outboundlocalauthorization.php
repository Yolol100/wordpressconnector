<?php
/**
 * Local, explicitly approved authorization for the fixed outbound read.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

use Throwable;

/**
 * This separate authorization does not issue or modify any OAuth token.
 */
final class OutboundLocalAuthorization {
	public const OPTION = 'wpconnector_outbound_local_read';
	private const TTL   = 2592000;
	private const SCOPE = 'site.identity.inspect';

	/** Derive the exact local installation identity, never a caller-provided URL. */
	public static function origin(): string {
		$origin = NativeOAuthServer::issuer();
		return is_ssl() && ! is_multisite() && OutboundReadProtocol::valid_origin( $origin )
			&& home_url( '/' ) === $origin . '/' ? $origin : '';
	}

	/** Is this installation explicitly enabled for outbound reads? */
	private static function enabled(): bool {
		return defined( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' )
			&& true === constant( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' )
			&& '' !== self::origin();
	}

	/**
	 * Get a local key fingerprint without retaining private key bytes.
	 *
	 * @param string $site_key Site signing secret bytes.
	 * @param string $server_key Pinned app signing public bytes.
	 * @return string Empty if the key format or runtime is unavailable.
	 */
	private static function pin( string $site_key, string $server_key ): string {
		if ( 64 !== strlen( $site_key ) || 32 !== strlen( $server_key ) ||
			! function_exists( 'sodium_crypto_sign_publickey_from_secretkey' ) ) {
			return '';
		}
		try {
			$public = sodium_crypto_sign_publickey_from_secretkey( $site_key );
			return hash_equals( $public, $server_key ) ? '' : hash( 'sha256', $public . $server_key );
		} catch ( Throwable $error ) {
			return '';
		}
	}

	/**
	 * Read a fresh copy of the non-autoloaded grant.
	 *
	 * @return mixed The option value or false.
	 */
	private static function read() {
		wp_cache_delete( self::OPTION, 'options' );
		return get_option( self::OPTION, false );
	}

	/**
	 * Create consent. Caller must first verify an authenticated admin form nonce.
	 *
	 * @param string $site_key Site signing secret bytes.
	 * @param string $server_key Pinned app signing public bytes.
	 * @return bool Whether an exact new grant was saved.
	 */
	public static function approve( string $site_key, string $server_key ): bool {
		if ( ! self::enabled() || ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$pin = self::pin( $site_key, $server_key );
		$uid = get_current_user_id();
		if ( '' === $pin || $uid <= 0 || false !== self::read() ) {
			return false;
		}
		$grant = array(
			'id'          => bin2hex( random_bytes( 16 ) ),
			'site'        => self::origin(),
			'scope'       => self::SCOPE,
			'pin'         => $pin,
			'approved_by' => $uid,
			'expires_at'  => time() + self::TTL,
		);
		return add_option( self::OPTION, $grant, '', false ) && self::read() === $grant;
	}

	/**
	 * Read the current grant, checking local consent and current ownership.
	 *
	 * @param string $site_key Site signing secret bytes.
	 * @param string $server_key Pinned app signing public bytes.
	 * @return string Internal authorization ID or empty string.
	 */
	public static function current( string $site_key, string $server_key ): string {
		if ( ! self::enabled() ) {
			return '';
		}
		$g   = self::read();
		$pin = self::pin( $site_key, $server_key );
		if ( ! is_array( $g ) || self::origin() !== ( $g['site'] ?? '' ) || self::SCOPE !== ( $g['scope'] ?? '' ) ||
			'' === $pin || ! is_string( $g['pin'] ?? null ) || ! hash_equals( $pin, $g['pin'] ) ||
			! is_string( $g['id'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $g['id'] ) ||
			! is_int( $g['expires_at'] ?? null ) || $g['expires_at'] <= time() || $g['expires_at'] > time() + self::TTL ||
			! is_int( $g['approved_by'] ?? null ) || $g['approved_by'] <= 0 ||
			! get_userdata( $g['approved_by'] ) || ! user_can( $g['approved_by'], 'manage_options' ) ) {
			return '';
		}
		return $g['id'];
	}

	/**
	 * Check original authorization again during the same read.
	 *
	 * @param string $id Local grant ID.
	 * @param string $site_key Site signing secret bytes.
	 * @param string $server_key Pinned app signing public bytes.
	 * @return bool Whether the same grant is still valid.
	 */
	public static function active( string $id, string $site_key, string $server_key ): bool {
		$current = self::current( $site_key, $server_key );
		return '' !== $current && hash_equals( $current, $id );
	}

	/**
	 * Remove local authorization and verify readback.
	 *
	 * Caller must first verify an authenticated admin form nonce. Remote
	 * revocation remains separate; never describe this as remote success.
	 *
	 * @return bool Whether no local authorization remains.
	 */
	public static function revoke(): bool {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || '' === self::origin() ) {
			return false;
		}
		delete_option( self::OPTION );
		return false === self::read();
	}
}
