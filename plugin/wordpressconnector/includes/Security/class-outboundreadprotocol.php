<?php
/**
 * Disabled-by-default primitives for a site-originated read channel.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

final class OutboundReadProtocol {
	public const AUDIENCE = 'https://webactueel-central-mcp-staging.andrew-baeten.workers.dev';
	public const ACTION = 'site.identity.inspect';
	private const DOMAIN = 'webactueel/wordpress-outbound-read/v1';

	private static function encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	private static function exact( array $value, array $keys ): bool {
		return count( $value ) === count( $keys ) && ! array_diff( $keys, array_keys( $value ) );
	}

	private static function hex( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $value );
	}

	private static function scope_valid( array $scope ): bool {
		return self::exact( $scope, array( 'aud', 'site', 'grant' ) ) &&
			self::AUDIENCE === $scope['aud'] && self::hex( $scope['grant'] ) &&
			is_string( $scope['site'] ) && strlen( $scope['site'] ) <= 253 &&
			1 === preg_match( '/^https:\/\/(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $scope['site'] ) &&
			0 === preg_match( '/\.(?:local|internal|localhost|test|invalid)$/D', $scope['site'] );
	}

	private static function frame( string $kind, string $body ): string {
		return self::DOMAIN . "\n" . $kind . "\n" . $body;
	}

	/**
	 * Validate a job for a previously authenticated, locally active site grant.
	 * The caller still owns atomic lease consumption and the live grant check.
	 */
	public static function verify_job( array $scope, string $nonce, string $body, string $proof, string $key, int $now ): ?array {
		if ( ! self::scope_valid( $scope ) || ! self::hex( $nonce ) || strlen( $body ) > 1024 ||
			strlen( $key ) !== 32 || strlen( $proof ) !== 86 || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return null;
		}
		$signature = base64_decode( strtr( $proof, '-_', '+/' ), true );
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
	 * Construct a signed poll or bounded identity result, never an HTTP call.
	 */
	public static function sign_site_message( array $scope, string $kind, array $data, string $key, int $now ): ?array {
		if ( ! self::scope_valid( $scope ) || strlen( $key ) !== 64 || ! function_exists( 'sodium_crypto_sign_detached' ) ) {
			return null;
		}
		if ( 'poll' === $kind ) {
			$expected = array( 'nonce' );
		} elseif ( 'result' === $kind ) {
			$expected = array( 'nonce', 'job', 'lease', 'identity' );
		} else {
			return null;
		}
		if ( ! self::exact( $data, $expected ) || ! self::hex( $data['nonce'] ) ) {
			return null;
		}
		if ( 'result' === $kind && ( ! self::hex( $data['job'] ) || ! self::hex( $data['lease'] ) ||
			! self::identity_valid( $data['identity'] ) ) ) {
			return null;
		}
		$body = json_encode( $scope + $data + array( 'ts' => $now ), JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $body ) || strlen( $body ) > ( 'poll' === $kind ? 1024 : 12288 ) ) {
			return null;
		}
		return array( 'body' => $body, 'signature' => self::encode( sodium_crypto_sign_detached( self::frame( $kind, $body ), $key ) ) );
	}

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
