<?php
/**
 * Disabled-by-default primitives for a site-originated read channel.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

require_once __DIR__ . '/class-centralservice.php';

/**
 * Encodes and validates the fixed, site-originated read messages.
 */
final class OutboundReadProtocol {
	public const ACTION  = 'site.identity.inspect';
	private const DOMAIN = 'webactueel/wordpress-outbound-read/v1';

	/** The service identity is shared by all independently authorized sites. */
	public static function audience(): string {
		return CentralService::staging_audience();
	}

	/**
	 * Encode the Sodium signature in canonical URL-safe form.
	 *
	 * @param string $bytes Raw signature bytes.
	 * @return string
	 */
	private static function encode( string $bytes ): string {
		return sodium_bin2base64( $bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
	}

	/**
	 * Check for an exact set of object keys.
	 *
	 * @param array $value Incoming fields.
	 * @param array $keys  Required keys.
	 * @return bool
	 */
	private static function exact( array $value, array $keys ): bool {
		return count( $value ) === count( $keys ) && ! array_diff( $keys, array_keys( $value ) );
	}

	/**
	 * Check a fixed-length lowercase nonce or identifier.
	 *
	 * @param mixed $value Value to validate.
	 * @return bool
	 */
	private static function hex( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $value );
	}

	/**
	 * Validate the exact HTTPS root of a managed installation.
	 *
	 * @param mixed $origin Site origin.
	 * @return bool
	 */
	public static function valid_origin( $origin ): bool {
		return is_string( $origin ) && strlen( $origin ) <= 253 &&
			1 === preg_match( '/^https:\/\/(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $origin ) &&
			0 === preg_match( '/\.(?:local|internal|localhost|test|invalid)$/D', $origin );
	}

	/**
	 * Require the trusted app audience and canonical site grant data.
	 *
	 * @param array $scope Enrollment site and grant.
	 * @return bool
	 */
	private static function scope_valid( array $scope ): bool {
		return self::exact( $scope, array( 'aud', 'site', 'grant' ) ) &&
			self::audience() === $scope['aud'] && self::hex( $scope['grant'] ) &&
			self::valid_origin( $scope['site'] );
	}

	/**
	 * Bind signed bytes to a message purpose.
	 *
	 * @param string $kind Message purpose.
	 * @param string $body Exact JSON bytes.
	 * @return string
	 */
	private static function frame( string $kind, string $body ): string {
		return self::DOMAIN . "\n" . $kind . "\n" . $body;
	}

	/**
	 * Validate a job for a previously authenticated, locally active site grant.
	 * The caller still owns atomic lease consumption and the live grant check.
	 *
	 * @param array  $scope Enrollment site and grant.
	 * @param string $nonce Original poll nonce.
	 * @param string $body Exact job bytes.
	 * @param string $proof Detached proof.
	 * @param string $key Pinned public key bytes.
	 * @param int    $now Current UNIX seconds.
	 * @return array|null
	 */
	public static function verify_job( array $scope, string $nonce, string $body, string $proof, string $key, int $now ): ?array {
		if ( ! self::scope_valid( $scope ) || ! self::hex( $nonce ) || strlen( $body ) > 1024 ||
			strlen( $key ) !== 32 || 1 !== preg_match( '/^[a-zA-Z0-9_-]{86}$/D', $proof ) ||
			! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! function_exists( 'sodium_base642bin' ) || ! function_exists( 'sodium_bin2base64' ) ) {
			return null;
		}
		try {
			$signature = sodium_base642bin( $proof, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		} catch ( \SodiumException $e ) {
			return null;
		}
		if ( ! is_string( $signature ) || strlen( $signature ) !== 64 || self::encode( $signature ) !== $proof ||
			! sodium_crypto_sign_verify_detached( $signature, self::frame( 'job', $body ), $key ) ) {
			return null;
		}
		$job = json_decode( $body, true, 8 );
		if ( ! is_array( $job ) || ! self::exact( $job, array( 'aud', 'site', 'grant', 'nonce', 'job', 'lease', 'exp', 'action' ) ) ||
			$scope['aud'] !== $job['aud'] || $scope['site'] !== $job['site'] || $scope['grant'] !== $job['grant'] || $nonce !== $job['nonce'] ||
			! self::hex( $job['job'] ) || ! self::hex( $job['lease'] ) || self::ACTION !== $job['action'] ||
			! is_int( $job['exp'] ) || $job['exp'] <= $now || $job['exp'] > $now + 30 ) {
			return null;
		}
		return $job;
	}

	/**
	 * Validate a request-time wake for the existing signed queue, not a native action.
	 *
	 * @param array  $scope Exact active local binding.
	 * @param string $body Signed JSON.
	 * @param string $proof Detached central proof.
	 * @param string $key Pinned central public key.
	 * @param int    $now Current UNIX time.
	 * @return array|null
	 */
	public static function verify_wake( array $scope, string $body, string $proof, string $key, int $now ): ?array {
		if ( ! self::scope_valid( $scope ) || strlen( $body ) > 1024 || 32 !== strlen( $key ) ||
			1 !== preg_match( '/^[a-zA-Z0-9_-]{86}$/D', $proof ) ||
			! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! function_exists( 'sodium_base642bin' ) ||
			! function_exists( 'sodium_bin2base64' ) ) {
			return null;
		}
		try {
			$signature = sodium_base642bin( $proof, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		} catch ( \SodiumException $error ) {
			return null;
		}
		if ( 64 !== strlen( $signature ) || self::encode( $signature ) !== $proof ||
			! sodium_crypto_sign_verify_detached( $signature, self::frame( 'wake', $body ), $key ) ) {
			return null;
		}
		$wake = json_decode( $body, true, 8 );
		if ( ! is_array( $wake ) || ! self::exact( $wake, array( 'aud', 'site', 'grant', 'channel', 'job', 'exp' ) ) ||
			$scope['aud'] !== $wake['aud'] || $scope['site'] !== $wake['site'] || $scope['grant'] !== $wake['grant'] ||
			! in_array( $wake['channel'], array( 'identity', 'management', 'refresh' ), true ) ||
			( 'refresh' === $wake['channel'] ? null !== $wake['job'] : ! self::hex( $wake['job'] ) ) ||
			! is_int( $wake['exp'] ) || $wake['exp'] <= $now || $wake['exp'] > $now + 20 ) {
			return null;
		}
		return $wake;
	}

	/**
	 * Construct a signed poll or bounded identity result, never an HTTP call.
	 *
	 * @param array  $scope Enrollment site and grant.
	 * @param string $kind Exact message type.
	 * @param array  $data Message fields.
	 * @param string $key Secret signing key bytes.
	 * @param int    $now Current UNIX seconds.
	 * @return array|null
	 */
	public static function sign_site_message( array $scope, string $kind, array $data, string $key, int $now ): ?array {
		if ( ! self::scope_valid( $scope ) || strlen( $key ) !== 64 || ! function_exists( 'sodium_crypto_sign_detached' ) || ! function_exists( 'sodium_bin2base64' ) ) {
			return null;
		}
		if ( in_array( $kind, array( 'poll', 'revoke' ), true ) ) {
			$expected = 'poll' === $kind && array_key_exists( 'target', $data ) ? array( 'nonce', 'target' ) : array( 'nonce' );
		} elseif ( 'result' === $kind ) {
			$expected = array( 'nonce', 'job', 'lease', 'identity' );
		} else {
			return null;
		}
		if ( ! self::exact( $data, $expected ) || ! self::hex( $data['nonce'] ) || ( isset( $data['target'] ) && ! self::hex( $data['target'] ) ) || ( array_key_exists( 'target', $data ) && null === $data['target'] ) ) {
			return null;
		}
		if ( 'result' === $kind && ( ! self::hex( $data['job'] ) || ! self::hex( $data['lease'] ) ||
			! self::identity_valid( $data['identity'] ) ) ) {
			return null;
		}
		$body = wp_json_encode( $scope + $data + array( 'ts' => $now ), JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $body ) || strlen( $body ) > ( 'result' === $kind ? 12288 : 1024 ) ) {
			return null;
		}
		return array(
			'body'      => $body,
			'signature' => self::encode( sodium_crypto_sign_detached( self::frame( $kind, $body ), $key ) ),
		);
	}

	/**
	 * Validate the existing bounded identity projection.
	 *
	 * @param mixed $identity Returned identity.
	 * @return bool
	 */
	private static function identity_valid( $identity ): bool {
		if ( ! is_array( $identity ) || ! self::exact( $identity, array( 'fields', 'fingerprint' ) ) ||
			! is_string( $identity['fingerprint'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $identity['fingerprint'] ) ||
			! is_array( $identity['fields'] ) || ! self::exact( $identity['fields'], array( 'WPLANG', 'blogdescription', 'blogname', 'timezone_string' ) ) ) {
			return false;
		}
		foreach ( $identity['fields'] as $field ) {
			if ( ! is_string( $field ) || strlen( $field ) > 1024 ) {
				return false;
			}
		}
		return true;
	}
}
