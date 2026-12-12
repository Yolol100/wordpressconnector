<?php
/**
 * Locally authorized proof for an explicitly paired outbound read identity.
 *
 * @package WordPressConnector
 */

declare(strict_types=1);

namespace Webactueel\WordPressConnector\Security;

/**
 * Called only by an administrator, nonce-checked private controller.
 * Registers no route and stores or transmits no credential.
 */
final class OutboundReadEnrollment {
	private const DOMAIN = 'webactueel/wordpress-outbound-enrollment/v1';

	/**
	 * Sign the fixed app's one-time enrollment challenge.
	 *
	 * @param array  $claim One-time challenge from the trusted private browser flow.
	 * @param string $local_grant Local outbound-only authorization identifier.
	 * @param string $site_key Local signing secret bytes.
	 * @param string $server_key Independently pinned Cloudflare public key bytes.
	 * @return array|null Result proof or null when denied.
	 */
	public static function proof( array $claim, string $local_grant, string $site_key, string $server_key ): ?array {
		$keys = array( 'id', 'challenge', 'expires_at', 'origin', 'audience', 'server_public_key' );
		$now  = time();
		$site = OutboundLocalAuthorization::origin();
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ||
			! defined( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) || true !== constant( 'WPCONNECTOR_OUTBOUND_READ_ENABLED' ) ||
			! function_exists( 'sodium_bin2base64' ) || ! function_exists( 'sodium_crypto_sign_detached' ) ||
			64 !== strlen( $site_key ) || 32 !== strlen( $server_key ) ||
			count( $claim ) !== count( $keys ) || array_diff( $keys, array_keys( $claim ) ) ||
			! is_string( $claim['id'] ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $claim['id'] ) ||
			! is_string( $claim['challenge'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $claim['challenge'] ) ||
			! is_int( $claim['expires_at'] ) || $claim['expires_at'] <= $now || $claim['expires_at'] > $now + 300 ||
			'' === $site || $site !== $claim['origin'] || OutboundReadProtocol::AUDIENCE !== $claim['audience'] ||
			sodium_bin2base64( $server_key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) !== $claim['server_public_key'] ||
			! OutboundLocalAuthorization::active( $local_grant, $site_key, $server_key ) ) {
			return null;
		}
		$body = implode(
			"\n",
			array(
				self::DOMAIN,
				OutboundReadProtocol::AUDIENCE,
				$site,
				$claim['id'],
				$claim['challenge'],
				$claim['server_public_key'],
				(string) $claim['expires_at'],
			)
		);
		return array(
			'id'        => $claim['id'],
			'challenge' => $claim['challenge'],
			'signature' => sodium_bin2base64( sodium_crypto_sign_detached( $body, $site_key ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ),
		);
	}
}
