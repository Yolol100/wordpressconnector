<?php
/**
 * The public service trust profile shipped with the verified package.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

/**
 * Shared deployment configuration, independent of the connected website.
 * No endpoint or public signing pin comes from a request or site option.
 */
final class CentralService {
	/**
	 * Read and validate the immutable public package asset.
	 *
	 * @return array Public service profile.
	 */
	private static function profile(): array {
		static $profile = null;
		if ( null !== $profile ) {
			return $profile;
		}
		$file = dirname( __DIR__, 2 ) . '/central-service.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fixed local package asset, not a remote or user-selected URL.
		$raw  = is_readable( $file ) ? file_get_contents( $file ) : false;
		$data = is_string( $raw ) && strlen( $raw ) <= 2048 ? json_decode( $raw, true, 5 ) : null;
		if ( ! is_array( $data ) || 2 !== count( $data ) ||
			! is_array( $data['staging'] ?? null ) || ! is_array( $data['production'] ?? null ) ||
			3 !== count( $data['staging'] ) || 2 !== count( $data['production'] ) ||
			! self::valid_endpoint( $data['staging']['issuer'] ?? null, '' ) ||
			! self::valid_endpoint( $data['staging']['resource'] ?? null, '/mcp' ) ||
			! self::valid_endpoint( $data['production']['issuer'] ?? null, '' ) ||
			! self::valid_endpoint( $data['production']['resource'] ?? null, '/mcp' ) ||
			! is_string( $data['staging']['outbound_public_key'] ?? null ) ||
			1 !== preg_match( '/^[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]$/D', $data['staging']['outbound_public_key'] ) ) {
			throw new \RuntimeException( 'Central service configuration unavailable.' );
		}
		$origins = array(
			$data['staging']['issuer'],
			substr( $data['staging']['resource'], 0, -4 ),
			$data['production']['issuer'],
			substr( $data['production']['resource'], 0, -4 ),
		);
		if ( 4 !== count( array_unique( $origins ) ) ) {
			throw new \RuntimeException( 'Central service origins must be distinct.' );
		}
		$profile = $data;
		return $profile;
	}

	/**
	 * Require canonical public HTTPS DNS names and the exact expected path.
	 *
	 * @param mixed  $value Candidate endpoint.
	 * @param string $path Fixed path.
	 * @return bool Whether the endpoint has the required shape.
	 */
	private static function valid_endpoint( $value, string $path ): bool {
		if ( ! is_string( $value ) || strlen( $value ) > 260 ||
			1 !== preg_match( '#\Ahttps://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}' . preg_quote( $path, '#' ) . '\z#D', $value ) ) {
			return false;
		}
		$origin = '' === $path ? $value : substr( $value, 0, -strlen( $path ) );
		return 0 === preg_match( '/\.(?:local|internal|localhost|test|invalid)$/D', $origin );
	}

	/** Exact trusted staging authentication origin. */
	public static function staging_issuer(): string {
		return self::profile()['staging']['issuer'];
	}

	/** Exact trusted staging read-resource audience, without the MCP path. */
	public static function staging_audience(): string {
		return substr( self::profile()['staging']['resource'], 0, -4 );
	}

	/** Public application signing key from the same verified package. */
	public static function staging_public_key(): string {
		return self::profile()['staging']['outbound_public_key'];
	}
}
