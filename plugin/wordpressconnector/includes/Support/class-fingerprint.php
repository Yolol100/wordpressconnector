<?php
/**
 * Provides Fingerprint utilities shared by connector services.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Support;

require_once __DIR__ . '/trait-fingerprintmethods.php';

/**
 * Provides Fingerprint utilities shared by connector services.
 */
final class Fingerprint {
	use FingerprintMethods {
		site_token as siteToken;
		site_token_from_fingerprint as siteTokenFromFingerprint;
	}


	/**
	 * Create a stable SHA-256 fingerprint of normalized data.
	 *
	 * @param mixed $value Data to fingerprint.
	 *
	 * @return string Hexadecimal SHA-256 digest.
	 */
	public static function make( $value ): string {
		return hash( 'sha256', Json::encode( self::normalize( $value ), false ) );
	}

	/**
	 * Verify an independently observed adapter snapshot against the state
	 * already confirmed by Runner. Legacy calls without a state guard keep
	 * their existing behavior. An invalid or changed supplied guard fails closed.
	 *
	 * @param array $state Native before-image.
	 * @param array $context Trusted execution context.
	 * @throws \RuntimeException If the supplied guard no longer matches.
	 */
	public static function assert_prewrite_state( array $state, array $context ): void {
		if ( ! array_key_exists( 'expected_prewrite_fingerprint', $context ) ) {
			return;
		}
		$expected = $context['expected_prewrite_fingerprint'];
		if ( ! is_string( $expected ) || ! hash_equals( self::make( $state ), $expected ) ) {
			throw new \RuntimeException( 'Native target changed after the confirmed state check.' );
		}
	}

	/**
	 * Normalize associative arrays for deterministic fingerprinting.
	 *
	 * @param mixed $value Data to normalize recursively.
	 *
	 * @return mixed Normalized data with sorted associative array keys.
	 */
	private static function normalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value );
		}

		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::normalize( $item );
		}

		return $value;
	}
}
